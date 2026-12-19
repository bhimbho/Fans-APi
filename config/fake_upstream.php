<?php

use App\FakeUpstream\FakeUpstreamRoutes;

return [

    /*
    | The fake upstream route only exists in local and testing, unless
    | FAKE_UPSTREAM_ENABLED overrides it.
    */
    'enabled' => (bool) env(
        'FAKE_UPSTREAM_ENABLED',
        FakeUpstreamRoutes::enabledFor((string) env('APP_ENV', 'production')),
    ),

    // Where the app's HTTP client reaches the fake upstream (the `upstream` container).
    'base_url' => env('FAKE_UPSTREAM_URL', 'http://upstream'),

    'fixtures_path' => env('FAKE_UPSTREAM_FIXTURES', base_path('tests/Fixtures/upstream')),

];
