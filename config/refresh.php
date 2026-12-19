<?php

return [

    /*
    | fixed:  the corrected handler (default).
    | legacy: the broken handler, kept to reproduce the incident.
    */
    'handler' => env('REFRESH_HANDLER', 'fixed'),

    'http' => [
        // null keeps Laravel's defaults (30s timeout, 10s connect), as the legacy setup did.
        'timeout' => env('REFRESH_HTTP_TIMEOUT') !== null ? (float) env('REFRESH_HTTP_TIMEOUT') : null,
        'connect_timeout' => env('REFRESH_HTTP_CONNECT_TIMEOUT') !== null ? (float) env('REFRESH_HTTP_CONNECT_TIMEOUT') : null,
    ],

];
