<?php

namespace App\Providers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Keep runtime behaviour in config files; do not mutate Horizon config here.
    }

    public function boot(): void
    {
        if (config('profiles.source') !== 'fake' || $this->app->runningUnitTests()) {
            return;
        }

        Http::fake([
            rtrim(config('profiles.upstream_url'), '/').'/profiles/*' => function ($request) {
                $username = basename(parse_url($request->url(), PHP_URL_PATH) ?: '');
                $limited = $username === 'limited'
                    && now()->timestamp < (int) Cache::get('fake_limited_until', 0);

                return $limited
                    ? Http::response('', 429)
                    : Http::response([
                        'username' => $username,
                        'profile' => [
                            'username' => $username,
                            'display_name' => ucfirst($username),
                            'likes' => 121000,
                        ],
                        'revision' => 11,
                    ], 200);
            },
        ]);
    }
}
