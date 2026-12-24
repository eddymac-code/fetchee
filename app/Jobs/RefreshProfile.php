<?php

namespace App\Jobs;

use App\Models\Profile;
use App\Services\Payload;
use App\Services\Upstream;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class RefreshProfile implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    // No $tries: retryUntil() takes precedence. Upstream failures are capped by max_failures.
    public int $timeout = 75;
    public int $maxExceptions = 3;

    public function __construct(
        public string $username,
        public string $runId,
        public string $accountKey,
    ) {}

    public static function start(string $username, ?string $accountKey = null, ?string $queue = null): static
    {
        $runId = (string) Str::uuid();
        $queue ??= config('profiles.normal_queue');

        DB::table('refresh_runs')->insert([
            'id' => $runId,
            'username' => $username,
            'attempts' => 0,
            'failures' => 0,
            'queued_at' => now(),
            'last_enqueued_at' => now(),
            'queue_name' => $queue,
        ]);

        return (new static($username, $runId, $accountKey ?? $username))
            ->onConnection(config('profiles.queue_connection'))
            ->onQueue($queue);
    }

    public function retryUntil(): DateTimeInterface
    {
        $queuedAt = $this->run()->value('queued_at');

        return $queuedAt
            ? CarbonImmutable::parse($queuedAt)->addMinutes(config('profiles.retry_window_minutes'))
            : now()->addMinutes(config('profiles.retry_window_minutes'));
    }

    /** Serialize requests sharing the same upstream credential/rate-limit scope. */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('upstream-account:'.$this->accountKey))
                ->releaseAfter(2)
                ->expireAfter(config('profiles.overlap_lock_seconds')),
        ];
    }

    public function handle(Upstream $upstream): void
    {
        $run = $this->run();

        // Protect against at-least-once delivery after the database commit.
        if (! $run->exists() || $run->value('finished_at') !== null) {
            return;
        }

        $cooldownKey = $this->cooldownKey();
        $wait = (int) Cache::get($cooldownKey, 0) - now()->timestamp;
        if ($wait > 0) {
            $delay = $wait + random_int(0, 2);
            $this->log('cooldown_release', ['delay' => $delay]);
            $this->postpone($delay);
            return;
        }

        $run->update(['last_started_at' => now()]);

        $profile = Profile::firstOrCreate(['username' => $this->username]);
        $profile->update(['last_attempt_at' => now()]);

        $attemptNumber = ((int) $run->value('attempts')) + 1;
        $run->increment('attempts');
        $attemptId = DB::table('refresh_attempts')->insertGetId([
            'refresh_run_id' => $this->runId,
            'attempt_number' => $attemptNumber,
            'started_at' => now(),
        ]);
        $startedAt = microtime(true);

        try {
            [$response, $body] = $upstream->fetch($this->username);
        } catch (ConnectionException) {
            $this->recordAttempt($attemptId, 'retrying', null, 'connection_or_timeout', null, $startedAt);
            $this->retry($profile, 'connection_or_timeout', null, $attemptId);
            return;
        }

        $status = $response->status();

        if ($status === 429) {
            $delay = $this->retryAfterSeconds($response->header('Retry-After')) ?? $this->backoffDelay();
            Cache::put($cooldownKey, now()->timestamp + $delay, $delay);
            $this->recordAttempt($attemptId, 'retrying', $status, 'http_429', $delay, $startedAt);
            $this->retry($profile, 'http_429', $delay, $attemptId);
            return;
        }

        if ($response->serverError() || in_array($status, [408, 425], true)) {
            $this->recordAttempt($attemptId, 'retrying', $status, 'http_'.$status, null, $startedAt);
            $this->retry($profile, 'http_'.$status, null, $attemptId);
            return;
        }

        if (! $response->successful()) {
            $error = 'http_'.$status;
            $this->recordAttempt($attemptId, 'failed', $status, $error, null, $startedAt);
            $this->giveUp($profile, $error);
            return;
        }

        try {
            [$likes, $revision, $data] = Payload::parse($body);
        } catch (InvalidArgumentException $exception) {
            $this->recordAttempt($attemptId, 'failed', $status, $exception->getMessage(), null, $startedAt);
            $this->giveUp($profile, $exception->getMessage());
            return;
        }

        $this->accept($profile, $likes, $revision, $data, $attemptId, $status, $startedAt);
    }

    private function accept(
        Profile $profile,
        int $likes,
        int $revision,
        array $data,
        int $attemptId,
        int $httpStatus,
        float $startedAt,
    ): void {
        DB::transaction(function () use ($profile, $likes, $revision, $data, $attemptId, $httpStatus, $startedAt): void {
            // The revision predicate and UPDATE are one SQL operation. A late
            // response cannot overwrite a revision already accepted by another worker.
            $written = Profile::query()
                ->whereKey($profile->id)
                ->where(fn ($query) => $query->whereNull('revision')->orWhere('revision', '<', $revision))
                ->update([
                    'likes' => $likes,
                    'revision' => $revision,
                    'data' => json_encode($data, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);

            $fresh = Profile::findOrFail($profile->id);
            $outcome = $written > 0
                ? 'updated'
                : (((int) $fresh->revision === $revision) ? 'unchanged' : 'stale');

            if ($outcome !== 'stale') {
                $interval = $fresh->likes > 100_000 ? 24 : 72;
                $fresh->update([
                    'last_success_at' => now(),
                    'last_error' => null,
                    'last_error_at' => null,
                    'next_refresh_at' => now()->addHours($interval),
                    'pending_until' => null,
                ]);
            } else {
                // A stale response is not accepted as a successful refresh, but
                // avoid immediately hammering an upstream that returned an old snapshot.
                $interval = $fresh->likes > 100_000 ? 24 : 72;
                $fresh->update([
                    'pending_until' => null,
                    'next_refresh_at' => now()->addHours($interval),
                ]);
            }

            $this->recordAttempt($attemptId, $outcome, $httpStatus, null, null, $startedAt);
            $this->finish($outcome);
        });

        $this->log('completed', ['revision' => $revision, 'likes' => $likes]);
    }

    private function retry(Profile $profile, string $error, ?int $delay = null, ?int $attemptId = null): void
    {
        $run = $this->run();
        $run->increment('failures');
        $failures = (int) $run->value('failures');

        if ($failures >= config('profiles.max_failures') || now()->greaterThan($this->retryUntil())) {
            if ($attemptId !== null) {
                DB::table('refresh_attempts')->where('id', $attemptId)->update([
                    'outcome' => 'failed',
                    'error_code' => $error,
                ]);
            }
            $this->giveUp($profile, $error);
            return;
        }

        $delay ??= $this->backoffDelay();
        $profile->update(['last_error' => $error, 'last_error_at' => now()]);
        $run->update(['last_enqueued_at' => now()]);
        $this->log('retry', ['error' => $error, 'delay' => $delay, 'failures' => $failures]);
        $error === 'http_429' ? $this->postpone($delay) : $this->release($delay);
    }

    private function giveUp(Profile $profile, string $error): void
    {
        DB::transaction(function () use ($profile, $error): void {
            Profile::whereKey($profile->id)->update([
                'last_error' => $error,
                'last_error_at' => now(),
                'pending_until' => null,
                'next_refresh_at' => now()->addHour(),
            ]);
            $this->finish('failed', $error);
        });

        $this->log('failed_permanently', ['error' => $error]);
        $this->fail($error);
    }

    public function failed(?Throwable $exception): void
    {
        $run = $this->run();
        if (! $run->exists() || $run->value('finished_at') !== null) {
            return;
        }

        DB::table('refresh_attempts')->where('refresh_run_id', $this->runId)
            ->whereNull('finished_at')->update([
                'finished_at' => now(),
                'outcome' => 'failed',
                'error_code' => 'job_failed',
            ]);

        Profile::where('username', $this->username)->update([
            'pending_until' => null,
            'last_error' => 'job_failed',
            'last_error_at' => now(),
            'next_refresh_at' => now()->addHour(),
        ]);
        $this->finish('failed', 'job_failed');
        $this->log('failed_callback', ['exception' => $exception?->getMessage()]);
    }

    private function recordAttempt(
        int $attemptId,
        string $outcome,
        ?int $httpStatus,
        ?string $error,
        ?int $retryDelay,
        float $startedAt,
    ): void {
        DB::table('refresh_attempts')->where('id', $attemptId)->update([
            'finished_at' => now(),
            'outcome' => $outcome,
            'http_status' => $httpStatus,
            'error_code' => $error,
            'retry_delay' => $retryDelay,
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);
    }

    private function backoffDelay(): int
    {
        $base = max(1, (int) config('profiles.backoff_base_seconds'));
        $max = max($base, (int) config('profiles.backoff_max_seconds'));
        $failures = (int) $this->run()->value('failures') + 1;
        $ceiling = min($max, $base * (2 ** min($failures, 10)));

        // Equal-ish jitter in [ceiling/2, ceiling] avoids synchronized retries.
        return random_int(max(1, intdiv($ceiling, 2)), $ceiling);
    }

    private function retryAfterSeconds(?string $header): ?int
    {
        if ($header === null || trim($header) === '') {
            return null;
        }

        $header = trim($header);
        if (ctype_digit($header)) {
            return max(1, (int) $header);
        }

        try {
            return max(1, CarbonImmutable::parse($header)->getTimestamp() - now()->timestamp);
        } catch (Throwable) {
            return null;
        }
    }

    private function cooldownKey(): string
    {
        return 'profile-refresh:cooldown:'.hash('sha256', $this->accountKey);
    }

    private function postpone(int $delay): void
    {
        $throttled = config('profiles.throttled_queue');

        if ($this->queue === $throttled) {
            $this->release($delay);
            return;
        }

        $this->run()->update(['queue_name' => $throttled, 'last_enqueued_at' => now()]);
        dispatch((new static($this->username, $this->runId, $this->accountKey))
            ->onConnection($this->connection)->onQueue($throttled)->delay($delay));
    }

    protected function run()
    {
        return DB::table('refresh_runs')->where('id', $this->runId);
    }

    protected function finish(string $outcome, ?string $error = null): void
    {
        $this->run()->whereNull('finished_at')->update([
            'outcome' => $outcome,
            'finished_at' => now(),
        ]);
        $this->log($outcome, ['error' => $error]);
    }

    protected function log(string $event, array $extra = []): void
    {
        Log::info('refresh.'.$event, $extra + [
            'account' => $this->accountKey,
            'profile' => $this->username,
            'run' => $this->runId,
            'job' => $this->job?->uuid(),
            'queue_attempt' => $this->attempts(),
        ]);
    }
}
