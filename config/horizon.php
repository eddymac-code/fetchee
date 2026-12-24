<?php

use Illuminate\Support\Str;

return [
    'name' => env('HORIZON_NAME'),
    'domain' => env('HORIZON_DOMAIN'),
    'path' => env('HORIZON_PATH', 'horizon'),
    'use' => 'default',
    'prefix' => env('HORIZON_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'),
    'middleware' => ['web'],

    'waits' => [
        'redis:profiles.normal' => 30,
        'redis:profiles.throttled' => 60,
    ],

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    'silenced' => [],
    'silenced_tags' => [],

    'metrics' => [
        'trim_snapshots' => ['job' => 24, 'queue' => 24],
    ],

    'fast_termination' => false,
    'memory_limit' => 64,

    /*
     * Separate fixed worker pools provide isolation. Rate-limited accounts
     * cannot consume the workers reserved for healthy accounts.
     */
    'defaults' => [
        'normal-profiles' => [
            'connection' => 'redis',
            'queue' => ['profiles.normal'],
            'balance' => 'simple',
            'maxProcesses' => 2,
            'memory' => 128,
            'tries' => 20,
            'timeout' => 80,
            'maxJobs' => 500,
            'nice' => 0,
        ],
        'throttled-profiles' => [
            'connection' => 'redis',
            'queue' => ['profiles.throttled'],
            'balance' => 'simple',
            'maxProcesses' => 1,
            'memory' => 128,
            'tries' => 20,
            'timeout' => 80,
            'maxJobs' => 200,
            'nice' => 5,
        ],
    ],

    'environments' => [
        'production' => [
            'normal-profiles' => ['maxProcesses' => 2],
            'throttled-profiles' => ['maxProcesses' => 1],
        ],
        'local' => [
            'normal-profiles' => ['maxProcesses' => 2],
            'throttled-profiles' => ['maxProcesses' => 1],
        ],
    ],

    'watch' => [
        'app', 'bootstrap', 'config/**/*.php', 'database/**/*.php',
        'public/**/*.php', 'resources/**/*.php', 'routes',
        'composer.lock', 'composer.json', '.env',
    ],
];
