<?php

namespace App\Jobs;

use App\Models\Profile;
use App\Services\Upstream;
use Illuminate\Support\Facades\DB;

/** Deliberately broken incident reproduction. Never use in normal scheduling. */
class BrokenRefresh extends RefreshProfile
{
    public function middleware(): array
    {
        return [];
    }

    public function handle(Upstream $upstream): void
    {
        if ($this->run()->value('finished_at') !== null) {
            return;
        }

        $this->run()->increment('attempts');
        [$response] = $upstream->fetch($this->username);

        // Reproduces the incident: top-level-only read, missing => zero,
        // and every HTTP response is incorrectly marked as a success.
        $profile = Profile::firstOrCreate(['username' => $this->username]);
        $profile->update([
            'likes' => data_get($response->json(), 'likes', 0),
            'last_attempt_at' => now(),
            'last_success_at' => now(),
        ]);

        $this->finish('updated');
    }
}
