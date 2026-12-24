<?php

return [
    /*
    | The assessment uses a deterministic local upstream. A future real provider
    | must be explicitly configured; this is not an undocumented OnlyFans API.
    */
    'source' => env('PROFILE_SOURCE', 'fake'),
    'upstream_url' => env('PROFILE_UPSTREAM_URL', 'https://fake.upstream'),
    'fansapi_url' => env('FANSAPI_URL', 'https://app.fansapi.com'),
    'fansapi_key' => env('FANSAPI_KEY'),
    'http_timeout' => (int) env('PROFILE_HTTP_TIMEOUT', 10),
    'connect_timeout' => (int) env('PROFILE_CONNECT_TIMEOUT', 3),
    'max_failures' => (int) env('PROFILE_MAX_FAILURES', 5),
    'retry_window_minutes' => (int) env('PROFILE_RETRY_WINDOW_MINUTES', 10),
    'backoff_base_seconds' => (int) env('PROFILE_BACKOFF_BASE_SECONDS', 2),
    'backoff_max_seconds' => (int) env('PROFILE_BACKOFF_MAX_SECONDS', 60),
    'pending_lease_minutes' => (int) env('PROFILE_PENDING_LEASE_MINUTES', 20),
    'overlap_lock_seconds' => (int) env('PROFILE_OVERLAP_LOCK_SECONDS', 90),
    'queue_connection' => env('PROFILE_QUEUE_CONNECTION', 'redis'),
    'normal_queue' => env('PROFILE_NORMAL_QUEUE', 'profiles.normal'),
    'throttled_queue' => env('PROFILE_THROTTLED_QUEUE', 'profiles.throttled'),
];
