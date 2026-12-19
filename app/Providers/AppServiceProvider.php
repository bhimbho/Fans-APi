<?php

namespace App\Providers;

use App\Contracts\ProfileSource;
use App\Contracts\RefreshHandler;
use App\Contracts\RequestSigner;
use App\FakeUpstream\Fixtures;
use App\Parsing\ProfileResponseParser;
use App\Queue\RetryPolicy;
use App\Refresh\LegacyRefreshHandler;
use App\Refresh\RefreshProfile;
use App\Sources\FakeUpstreamSource;
use App\Sources\OnlyFans\DynamicRulesSigner;
use App\Sources\OnlyFans\OnlyFansSource;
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

        $this->app->bind(ProfileSource::class, fn ($app) => match (config('refresh.source')) {
            // Legacy mode keeps the HTTP client's defaults (30s / 10s), as the broken setup did.
            'fake' => new FakeUpstreamSource(
                $app->make(HttpFactory::class),
                config('fake_upstream.base_url'),
                config('refresh.handler') === 'legacy' ? null : (float) config('refresh.http.timeout'),
                config('refresh.handler') === 'legacy' ? null : (float) config('refresh.http.connect_timeout'),
            ),
            'onlyfans' => $app->make(OnlyFansSource::class),
            default => throw new InvalidArgumentException('Unknown REFRESH_SOURCE ['.config('refresh.source').'].'),
        });

        $this->app->bind(OnlyFansSource::class, fn ($app) => new OnlyFansSource(
            http: $app->make(HttpFactory::class),
            signer: $app->make(RequestSigner::class),
            baseUrl: config('onlyfans.base_url'),
            userAgent: config('onlyfans.user_agent'),
            timeout: (float) config('refresh.http.timeout'),
            connectTimeout: (float) config('refresh.http.connect_timeout'),
            cookie: config('onlyfans.cookie'),
            xBc: config('onlyfans.x_bc'),
        ));

        $this->app->bind(RetryPolicy::class, fn () => new RetryPolicy(
            maxUpstreamAttempts: (int) config('refresh.retry.max_upstream_attempts'),
            baseSeconds: (int) config('refresh.retry.base_seconds'),
            capSeconds: (int) config('refresh.retry.cap_seconds'),
            rateLimitBaseSeconds: (int) config('refresh.retry.rate_limit_base_seconds'),
            pauseSeconds: (int) config('refresh.retry.account_pause_seconds'),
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
