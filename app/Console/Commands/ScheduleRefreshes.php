<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfile;
use App\Models\Profile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class ScheduleRefreshes extends Command
{
    protected $signature = 'profiles:schedule {username? : Add this profile before checking due profiles}';

    protected $description = 'Dispatch profiles whose last successful refresh is due.';

    public function handle(): int
    {
        if ($name = $this->argument('username')) {
            Profile::firstOrCreate(['username' => $name]);
        }

        $leaseUntil = now()->addMinutes(config('profiles.pending_lease_minutes'));
        $due = fn () => Profile::query()
            ->where(fn ($query) => $query->whereNull('next_refresh_at')->orWhere('next_refresh_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('pending_until')->orWhere('pending_until', '<', now()));

        $dispatched = 0;
        $due()->select('id', 'username')->chunkById(250, function ($profiles) use ($due, $leaseUntil, &$dispatched): void {
            foreach ($profiles as $profile) {
                // Atomic lease claim prevents overlapping scheduler invocations.
                $claimed = $due()->whereKey($profile->id)->update(['pending_until' => $leaseUntil]);
                if ($claimed !== 1) {
                    continue;
                }

                unset($job);

                try {
                    $cooldownKey = 'profile-refresh:cooldown:'.hash('sha256', $profile->username);
                    $cooldownUntil = (int) Cache::get($cooldownKey, 0);
                    $queue = $cooldownUntil > now()->timestamp
                        ? config('profiles.throttled_queue')
                        : config('profiles.normal_queue');

                    $job = RefreshProfile::start(
                        $profile->username,
                        $profile->username, // Replace with the actual shared credential/rate-limit scope when known.
                        $queue,
                    );
                    dispatch($job);
                    $dispatched++;
                } catch (Throwable $exception) {
                    Profile::whereKey($profile->id)->update(['pending_until' => null]);
                    if (isset($job)) {
                        DB::table('refresh_runs')->where('id', $job->runId)->update([
                            'outcome' => 'dispatch_failed',
                            'finished_at' => now(),
                        ]);
                        unset($job);
                    }
                    report($exception);
                }
            }
        });

        $this->info("Dispatched {$dispatched} due profile refreshes.");

        return self::SUCCESS;
    }
}
