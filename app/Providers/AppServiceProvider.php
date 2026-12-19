<?php

namespace App\Providers;

use App\Contracts\RequestSigner;
use App\FakeUpstream\Fixtures;
use App\Sources\OnlyFans\DynamicRulesSigner;
use App\Sources\OnlyFans\SigningRules;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(Fixtures::class, fn () => new Fixtures(config('fake_upstream.fixtures_path')));

        // Resolved lazily: the rules file is only needed when a live request is signed.
        $this->app->singleton(RequestSigner::class, fn () => new DynamicRulesSigner(
            SigningRules::fromJsonFile(config('onlyfans.rules_path')),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
