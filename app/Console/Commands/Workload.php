<?php

namespace App\Console\Commands;

use App\Jobs\BrokenRefresh;
use App\Jobs\RefreshProfile;
use App\Models\Profile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class Workload extends Command
{
    protected $signature = 'profiles:workload
        {--broken : Run the deliberately broken incident handler}
        {--limited-jobs=20 : Jobs for the rate-limited account}
        {--healthy-jobs=5 : Jobs for the healthy account}
        {--rate-limit-seconds=20 : How long the fake upstream rate-limits the limited account}';

    protected $description = 'Dispatch a repeatable two-account queue workload (local fake provider only).';

    public function handle(): int
    {
        abort_unless(app()->environment('local') && config('profiles.source') === 'fake', 1,
            'This workload is restricted to APP_ENV=local and PROFILE_SOURCE=fake.');

        $limitedCount = max(1, (int) $this->option('limited-jobs'));
        $healthyCount = max(1, (int) $this->option('healthy-jobs'));
        $rateLimitSeconds = max(1, (int) $this->option('rate-limit-seconds'));

        $oldRunIds = DB::table('refresh_runs')
            ->whereIn('username', ['limited', 'healthy'])
            ->pluck('id');
        DB::table('refresh_runs')->whereIn('id', $oldRunIds)->delete();

        Cache::forget('profile-refresh:cooldown:'.hash('sha256', 'limited'));
        Cache::put('fake_limited_until', now()->timestamp + $rateLimitSeconds, $rateLimitSeconds + 60);

        foreach (['limited', 'healthy'] as $username) {
            Profile::updateOrCreate(
                ['username' => $username],
                [
                    'likes' => 120000,
                    'revision' => 10,
                    'data' => ['username' => $username, 'likes' => 120000, 'revision' => 10],
                    'last_attempt_at' => null,
                    'last_success_at' => null,
                    'last_error' => null,
                    'last_error_at' => null,
                    'next_refresh_at' => null,
                    'pending_until' => now()->addHour(), // keeps the scheduler out of the measurement
                ],
            );
        }

        $jobClass = $this->option('broken') ? BrokenRefresh::class : RefreshProfile::class;

        for ($i = 0; $i < $limitedCount; $i++) {
            dispatch($jobClass::start('limited', 'limited', config('profiles.throttled_queue')));
        }

        for ($i = 0; $i < $healthyCount; $i++) {
            dispatch($jobClass::start('healthy', 'healthy', config('profiles.normal_queue')));
        }

        $this->info(sprintf(
            'Dispatched %d limited jobs and %d healthy jobs using %s handler. Rate limit: %ds.',
            $limitedCount,
            $healthyCount,
            $this->option('broken') ? 'BROKEN' : 'corrected',
            $rateLimitSeconds,
        ));
        $this->line('Normal and throttled work use separate Horizon worker pools.');

        return self::SUCCESS;
    }
}
