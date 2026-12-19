<?php

namespace App\FakeUpstream;

use App\Http\Controllers\FakeUpstreamController;
use Illuminate\Support\Facades\Route;

final class FakeUpstreamRoutes
{
    private const array ENVIRONMENTS = ['local', 'testing'];

    public static function enabledFor(string $environment): bool
    {
        return in_array($environment, self::ENVIRONMENTS, true);
    }

    /**
     * Registered outside the web middleware group: no session, cookies or
     * CSRF, like a plain JSON API.
     */
    public static function register(): void
    {
        if (! config('fake_upstream.enabled')) {
            return;
        }

        Route::get('/fake-upstream/users/{username}', FakeUpstreamController::class)
            ->where('username', '[A-Za-z0-9_.\-]+')
            ->name('fake-upstream.user');
    }
}
