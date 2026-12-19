<?php

return [

    /*
    | legacy: the broken handler, kept to reproduce the incident.
    | fixed:  the corrected handler (step 4).
    */
    'handler' => env('REFRESH_HANDLER', 'legacy'),

    'http' => [
        // null keeps Laravel's defaults (30s timeout, 10s connect), as the legacy setup did.
        'timeout' => env('REFRESH_HTTP_TIMEOUT') !== null ? (float) env('REFRESH_HTTP_TIMEOUT') : null,
        'connect_timeout' => env('REFRESH_HTTP_CONNECT_TIMEOUT') !== null ? (float) env('REFRESH_HTTP_CONNECT_TIMEOUT') : null,
    ],

];
