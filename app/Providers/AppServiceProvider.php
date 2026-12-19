<?php

namespace App\Providers;

use App\Contracts\ProfileSource;
use App\Contracts\RefreshHandler;
use App\Contracts\RequestSigner;
use App\FakeUpstream\Fixtures;
use App\Parsing\ProfileResponseParser;
use App\Refresh\LegacyRefreshHandler;
use App\Refresh\RefreshProfile;
use App\Sources\FakeUpstreamSource;
use App\Sources\OnlyFans\DynamicRulesSigner;
use App\Sources\OnlyFans\SigningRules;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(Fixtures::class, fn () => new Fixtures(config('fake_upstream.fixtures_path')));

        $this->app->bind(ProfileSource::class, fn ($app) => new FakeUpstreamSource(
            $app->make(HttpFactory::class),
            config('fake_upstream.base_url'),
            config('refresh.http.timeout'),
            config('refresh.http.connect_timeout'),
        ));

        $this->app->singleton(ProfileResponseParser::class, fn () => ProfileResponseParser::default());

        $this->app->bind(RefreshHandler::class, fn ($app) => match (config('refresh.handler')) {
            'fixed' => $app->make(RefreshProfile::class),
            'legacy' => $app->make(LegacyRefreshHandler::class),
            default => throw new InvalidArgumentException('Unknown REFRESH_HANDLER ['.config('refresh.handler').'].'),
        });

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
