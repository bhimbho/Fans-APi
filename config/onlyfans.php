<?php

return [

    'base_url' => env('ONLYFANS_BASE_URL', 'https://onlyfans.com'),

    /*
    | Signing rules rotate, so they live in a JSON file outside the repo.
    | See README for where to get a current copy.
    */
    'rules_path' => env('ONLYFANS_RULES_PATH', storage_path('app/onlyfans-rules.json')),

    'user_agent' => env('ONLYFANS_USER_AGENT', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36'),

];
