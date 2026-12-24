<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;

Artisan::command('profiles:report', function () {
    $runs = DB::table('refresh_runs')->orderBy('queued_at')->get();

    foreach ($runs->groupBy('username') as $username => $profileRuns) {
        $successful = $profileRuns->whereIn('outcome', ['updated', 'unchanged'])->count();
        $totalAttempts = (int) $profileRuns->sum('attempts');
        $waitingTimes = $profileRuns
            ->filter(fn ($run) => $run->finished_at === null
                && ($run->last_started_at === null || ($run->last_enqueued_at && $run->last_enqueued_at > $run->last_started_at)))
            ->pluck('last_enqueued_at')
            ->filter();
        $oldest = $waitingTimes->min();
        $oldestAge = $oldest ? max(0, now()->timestamp - \Carbon\Carbon::parse($oldest)->timestamp) : 0;

        $this->line(sprintf(
            '%s: jobs=%d successes=%d failures=%d upstream_attempts=%d attempts_per_success=%s oldest_waiting_age_s=%d',
            $username,
            $profileRuns->count(),
            $successful,
            $profileRuns->where('outcome', 'failed')->count(),
            $totalAttempts,
            $successful ? number_format($totalAttempts / $successful, 2) : 'n/a',
            $oldestAge,
        ));
    }

    $this->table(
        ['username', 'likes', 'revision', 'last_attempt_at', 'last_success_at', 'last_error'],
        DB::table('profiles')->orderBy('username')->get([
            'username', 'likes', 'revision', 'last_attempt_at', 'last_success_at', 'last_error',
        ])->map(fn ($profile) => (array) $profile)->all(),
    );

    $this->table(
        ['queue', 'outstanding_size'],
        collect([config('profiles.normal_queue'), config('profiles.throttled_queue')])
            ->map(fn ($queue) => [$queue, Queue::connection('redis')->size($queue)])->all(),
    );
})->purpose('Report refresh outcomes, stored profile state and queue backlog');

Schedule::command('profiles:schedule')->everyMinute()->withoutOverlapping();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
