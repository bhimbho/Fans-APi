<?php

namespace App\Providers;

use App\FakeUpstream\Fixtures;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(Fixtures::class, fn () => new Fixtures(config('fake_upstream.fixtures_path')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
