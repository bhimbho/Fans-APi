<?php

$float = fn (string $key, float $default): float => (float) env($key, $default);

return [

    /*
    | fixed:  the corrected handler (default).
    | legacy: the broken handler, kept to reproduce the incident. In legacy
    |         mode the HTTP client keeps Laravel's defaults (30s timeout, 10s
    |         connect) and the job has no isolation middleware, as before.
    */
    'handler' => env('REFRESH_HANDLER', 'fixed'),

    /*
    | Timeouts must nest (tests/Feature/Queue/TimeoutChainTest.php):
    |   HTTP timeout (5s) < job timeout (20s) <= Horizon supervisor timeout (20s)
    |   < Redis retry_after (60s)
    */
    'http' => [
        'timeout' => $float('REFRESH_HTTP_TIMEOUT', 5),
        'connect_timeout' => $float('REFRESH_HTTP_CONNECT_TIMEOUT', 2),
    ],

    // Where profiles come from: fake (the local fake upstream) or onlyfans (the real API).
    'source' => env('REFRESH_SOURCE', 'fake'),

    // Give up on a job this long after it was first dispatched.
    'retry_until_minutes' => (int) env('REFRESH_RETRY_UNTIL_MINUTES', 15),

    // WithoutOverlapping per profile: outlives a running job (>= 20s), but has
    // expired by the time Redis hands a dead worker's job to another (<= 60s).
    'overlap' => [
        'expire_after' => 30,
        'release_after' => 5,
    ],

    // Redis funnel per account: a slot is held at most this long if a worker dies.
    'concurrency' => [
        'slot_seconds' => 60,
        // Poll for a free slot before releasing the job for 1–3s. Laravel's
        // limiter counts whole seconds, so 2 means a wait of 1–2s.
        'wait_seconds' => (int) env('REFRESH_CONCURRENCY_WAIT_SECONDS', 2),
    ],

    'retry' => [
        'max_upstream_attempts' => (int) env('REFRESH_MAX_UPSTREAM_ATTEMPTS', 5),
        'base_seconds' => (int) env('REFRESH_BACKOFF_BASE_SECONDS', 2),
        'cap_seconds' => (int) env('REFRESH_BACKOFF_CAP_SECONDS', 60),
        'rate_limit_base_seconds' => (int) env('REFRESH_RATE_LIMIT_BASE_SECONDS', 5),
        'account_pause_seconds' => (int) env('REFRESH_ACCOUNT_PAUSE_SECONDS', 600),
    ],

    // Crash demo only: sleep this long after the profile write, before the job
    // is acknowledged, so `kill -9` on the worker lands "after the DB write".
    // Keep it below the job timeout (20s). 0 disables it.
    'debug' => [
        'pause_after_write_seconds' => (int) env('REFRESH_PAUSE_AFTER_WRITE_SECONDS', 0),
    ],

];
