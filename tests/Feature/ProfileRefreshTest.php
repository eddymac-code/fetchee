<?php

namespace Tests\Feature;

use App\Jobs\BrokenRefresh;
use App\Jobs\RefreshProfile;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProfileRefreshTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        config([
            'profiles.source' => 'fake',
            'profiles.upstream_url' => 'https://fake.upstream',
            'profiles.queue_connection' => 'redis',
        ]);

        Http::preventStrayRequests();

        Profile::create([
            'username' => 'madison420ivy',
            'likes' => 120000,
            'revision' => 10,
            'data' => $this->fixture('old-profile.json'),
            'last_success_at' => now()->subDay(),
            'next_refresh_at' => now()->subMinute(),
        ]);
    }

    private function fixture(string $filename): array
    {
        return json_decode(
            file_get_contents(base_path('tests/Fixtures/'.$filename)),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }

    private function respond(array ...$responses): void
    {
        $sequence = Http::sequence();
        foreach ($responses as [$body, $status]) {
            $sequence->push($body, $status);
        }

        Http::fake(['https://fake.upstream/profiles/*' => $sequence]);
    }

    private function refresh(string $class = RefreshProfile::class): RefreshProfile
    {
        $job = $class::start('madison420ivy', 'test-account')->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    }

    private function profile(): Profile
    {
        return Profile::firstWhere('username', 'madison420ivy');
    }

    public function test_reproduction_broken_handler_erases_likes_and_claims_success(): void
    {
        $this->respond([$this->fixture('new-profile.json'), 200]);

        $this->refresh(BrokenRefresh::class);

        $this->assertSame(0, (int) $this->profile()->likes);
        $this->assertNotNull($this->profile()->last_success_at);
    }

    #[DataProvider('brokenResponses')]
    public function test_broken_handler_marks_http_errors_as_successful(mixed $body, int $status): void
    {
        $this->respond([$body, $status]);

        $this->refresh(BrokenRefresh::class);

        $this->assertSame(0, (int) $this->profile()->likes);
        $this->assertNotNull($this->profile()->last_success_at);
    }

    public static function brokenResponses(): array
    {
        return [
            '429 rate limited' => ['', 429],
            '500 empty body' => ['', 500],
        ];
    }

    public function test_accepts_both_response_formats_and_preserves_complete_payload(): void
    {
        $this->respond([$this->fixture('old-profile.json'), 200], [$this->fixture('new-profile.json'), 200]);

        $this->refresh(); // revision 10: unchanged but valid
        $this->refresh(); // revision 11: update

        $profile = $this->profile();
        $this->assertSame(121000, (int) $profile->likes);
        $this->assertSame(11, (int) $profile->revision);
        $this->assertSame('Madison', $profile->data['profile']['display_name']);
        $this->assertNotNull($profile->last_success_at);
    }

    public static function invalidResponses(): array
    {
        return [
            '429' => ['', 429],
            '500' => ['', 500],
            '404' => ['', 404],
            'empty 200' => ['', 200],
            'malformed JSON' => ['not-json', 200],
            'missing likes' => [['revision' => 11], 200],
            'missing nested likes' => [[
                'profile' => ['username' => 'madison420ivy'], 'revision' => 11,
            ], 200],
            'negative likes' => [['likes' => -1, 'revision' => 11], 200],
            'decimal likes' => [['likes' => 1.5, 'revision' => 11], 200],
            'nonnumeric likes' => [['likes' => 'many', 'revision' => 11], 200],
            'missing revision' => [['likes' => 121000], 200],
            'string revision' => [['likes' => 121000, 'revision' => '11'], 200],
        ];
    }

    #[DataProvider('invalidResponses')]
    public function test_invalid_or_failed_response_preserves_last_valid_profile(mixed $body, int $status): void
    {
        $lastSuccess = $this->profile()->last_success_at;
        $this->respond([$body, $status]);

        $this->refresh();

        $profile = $this->profile()->fresh();
        $this->assertSame(120000, (int) $profile->likes);
        $this->assertSame(10, (int) $profile->revision);
        $this->assertEquals($lastSuccess, $profile->last_success_at);
        $this->assertNotNull($profile->last_attempt_at);
        $this->assertNotNull($profile->last_error);
    }

    public function test_explicit_numeric_zero_is_valid(): void
    {
        $this->respond([['likes' => 0, 'revision' => 11], 200]);

        $this->refresh();

        $this->assertSame(0, (int) $this->profile()->likes);
        $this->assertSame(11, (int) $this->profile()->revision);
        $this->assertNull($this->profile()->last_error);
    }

    public function test_replay_after_database_write_does_not_repeat_completed_run(): void
    {
        $this->respond([$this->fixture('new-profile.json'), 200], [$this->fixture('new-profile.json'), 200]);

        $job = $this->refresh();
        $lastSuccess = $this->profile()->last_success_at;
        app()->call([$job, 'handle']); // simulate redelivery after commit, before ack

        $this->assertSame(1, Profile::count());
        $this->assertSame(121000, (int) $this->profile()->likes);
        $this->assertSame(11, (int) $this->profile()->revision);
        $this->assertEquals($lastSuccess, $this->profile()->last_success_at);
        $this->assertSame(1, (int) DB::table('refresh_runs')->where('id', $job->runId)->value('attempts'));
        Http::assertSentCount(1);
    }

    public function test_older_response_arriving_last_cannot_overwrite_newer_revision(): void
    {
        $this->respond([$this->fixture('new-profile.json'), 200], [$this->fixture('old-profile.json'), 200]);

        $this->refresh();
        $lastSuccess = $this->profile()->last_success_at;
        $this->refresh();

        $this->assertSame(121000, (int) $this->profile()->likes);
        $this->assertSame(11, (int) $this->profile()->revision);
        $this->assertEquals($lastSuccess, $this->profile()->last_success_at);
    }

    public function test_retries_are_limited_and_attempt_history_is_recorded(): void
    {
        config(['profiles.max_failures' => 1]);
        $this->respond(['', 500]);

        $job = $this->refresh();

        $job->assertFailed();
        $this->assertSame('failed', DB::table('refresh_runs')->where('id', $job->runId)->value('outcome'));
        $this->assertSame('failed', DB::table('refresh_attempts')->where('refresh_run_id', $job->runId)->value('outcome'));
        $this->assertSame(120000, (int) $this->profile()->likes);
    }

    public function test_rate_limit_sets_cooldown_and_subsequent_delivery_skips_upstream(): void
    {
        $this->respond(['', 429]);

        $job = RefreshProfile::start('madison420ivy', 'test-account', config('profiles.throttled_queue'))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);
        $job->assertReleased();

        // Same run is redelivered during cooldown; it releases without another HTTP call.
        app()->call([$job, 'handle']);
        Http::assertSentCount(1);
    }

    public function test_429_honors_numeric_retry_after_header(): void
    {
        $sequence = Http::sequence()->push('', 429, ['Retry-After' => '7']);
        Http::fake(['https://fake.upstream/profiles/*' => $sequence]);

        $job = RefreshProfile::start('madison420ivy', 'test-account', config('profiles.throttled_queue'))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $job->assertReleased(7);
    }

    public function test_429_honors_http_date_retry_after_header(): void
    {
        $retryAt = now()->addSeconds(12)->toRfc7231String();
        $sequence = Http::sequence()->push('', 429, ['Retry-After' => $retryAt]);
        Http::fake(['https://fake.upstream/profiles/*' => $sequence]);

        $job = RefreshProfile::start('madison420ivy', 'test-account', config('profiles.throttled_queue'))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $job->assertReleased(12);
    }

    public function test_fansapi_response_is_mapped_and_stored(): void
    {
        config(['profiles.source' => 'fansapi', 'profiles.fansapi_url' => 'https://app.fansapi.com']);
        Http::fake(['app.fansapi.com/*' => Http::response([
            'data' => ['username' => 'madison420ivy', 'favoritedCount' => 130000],
        ])]);

        $this->refresh();

        $this->assertSame(130000, (int) $this->profile()->likes);
        $this->assertSame('observed_at', $this->profile()->data['revision_source']);
    }

    public function test_pending_work_is_not_scheduled_twice(): void
    {
        Queue::fake();

        $this->artisan('profiles:schedule');
        $this->artisan('profiles:schedule');

        Queue::assertPushedTimes(RefreshProfile::class, 1);
        $this->assertSame(1, DB::table('refresh_runs')->where('username', 'madison420ivy')->count());
    }

    public function test_rate_limited_job_moves_from_normal_to_throttled_queue(): void
    {
        $this->respond(['', 429]);

        $normalQueue = config('profiles.normal_queue');
        $throttledQueue = config('profiles.throttled_queue');

        // Start the job on the normal queue.
        $job = RefreshProfile::start(
            'madison420ivy',
            'test-account',
            $normalQueue
        )->withFakeQueueInteractions();

        // Execute the job and process the 429 response.
        app()->call([$job, 'handle']);

        // A replacement job should be dispatched to the throttled queue.
        Queue::assertPushedOn(
            $throttledQueue,
            RefreshProfile::class,
            fn (RefreshProfile $queuedJob) =>
                $queuedJob->runId === $job->runId
                && $queuedJob->username === 'madison420ivy'
        );

        // Only one replacement job should have been dispatched.
        Queue::assertPushedTimes(RefreshProfile::class, 1);

        // The refresh run should now identify the throttled queue.
        $this->assertSame(
            $throttledQueue,
            DB::table('refresh_runs')
                ->where('id', $job->runId)
                ->value('queue_name')
        );

        // The upstream request was actually made.
        Http::assertSentCount(1);
    }

    #[DataProvider('refreshIntervals')]
    public function test_refresh_interval_uses_strictly_greater_than_100000(int $likes, int $hours): void
    {
        $this->freezeSecond();
        $this->respond([['likes' => $likes, 'revision' => 11], 200]);

        $this->refresh();

        $this->assertTrue($this->profile()->next_refresh_at->equalTo(now()->addHours($hours)));
    }

    public static function refreshIntervals(): array
    {
        return [[100000, 72], [100001, 24], [0, 72]];
    }

    public function test_horizon_has_separate_normal_and_throttled_worker_pools(): void
    {
        $defaults = config('horizon.defaults');
        $local = config('horizon.environments.local');

        $this->assertSame(
            ['profiles.normal'],
            $defaults['normal-profiles']['queue']
        );

        $this->assertSame(
            ['profiles.throttled'],
            $defaults['throttled-profiles']['queue']
        );

        $this->assertSame(
            2,
            $local['normal-profiles']['maxProcesses']
        );

        $this->assertSame(
            1,
            $local['throttled-profiles']['maxProcesses']
        );
    }
}
