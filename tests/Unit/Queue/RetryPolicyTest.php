<?php

namespace Tests\Unit\Queue;

use App\Data\RetryDecision;
use App\Exceptions\Upstream\AccountUnauthorized;
use App\Exceptions\Upstream\MalformedResponse;
use App\Exceptions\Upstream\PermanentFailure;
use App\Exceptions\Upstream\RateLimited;
use App\Exceptions\Upstream\ServerError;
use App\Exceptions\Upstream\UpstreamTimeout;
use App\Queue\RetryPolicy;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class RetryPolicyTest extends TestCase
{
    /** The policy with its randomness pinned to the top (or bottom) of each range. */
    private function policy(string $pick = 'max'): RetryPolicy
    {
        return new RetryPolicy(
            maxUpstreamAttempts: 5,
            baseSeconds: 2,
            capSeconds: 60,
            rateLimitBaseSeconds: 5,
            pauseSeconds: 600,
            random: fn (int $min, int $max): int => $pick === 'max' ? $max : $min,
        );
    }

    #[Test]
    public function a_rate_limit_cools_the_whole_account_and_releases_after_the_cooldown(): void
    {
        $decision = $this->policy()->decide(new RateLimited('HTTP 429'), upstreamAttempts: 1);

        $this->assertSame(RetryDecision::RELEASE, $decision->action);
        $this->assertSame(10, $decision->accountCooldownSeconds); // random(5, 10)
        $this->assertSame(12, $decision->delaySeconds);           // cooldown + random(0, 2)
    }

    #[Test]
    public function rate_limit_cooldowns_grow_with_each_attempt_and_are_capped(): void
    {
        $cooldowns = array_map(
            fn (int $n) => $this->policy()->decide(new RateLimited('HTTP 429'), $n)->accountCooldownSeconds,
            [1, 2, 3, 4],
        );

        $this->assertSame([10, 20, 40, 60], $cooldowns);
    }

    #[Test]
    public function the_rate_limit_cooldown_is_randomized_between_half_and_full(): void
    {
        $this->assertSame(5, $this->policy('min')->decide(new RateLimited('HTTP 429'), 1)->accountCooldownSeconds);
        $this->assertSame(10, $this->policy('max')->decide(new RateLimited('HTTP 429'), 1)->accountCooldownSeconds);
    }

    #[Test]
    public function a_retry_after_header_is_honoured_when_present(): void
    {
        $decision = $this->policy()->decide(new RateLimited('HTTP 429', 429, retryAfterSeconds: 30), 1);

        $this->assertSame(30, $decision->accountCooldownSeconds);
        $this->assertSame(32, $decision->delaySeconds);
    }

    #[Test]
    public function server_errors_and_timeouts_use_full_jitter_exponential_backoff(): void
    {
        $max = array_map(fn (int $n) => $this->policy('max')->decide(new ServerError('HTTP 500'), $n)->delaySeconds, [1, 2, 3, 4]);
        $timeout = $this->policy('max')->decide(new UpstreamTimeout('timed out'), 2);
        $min = $this->policy('min')->decide(new ServerError('HTTP 500'), 3);

        $this->assertSame([4, 8, 16, 32], $max);       // random(0, min(60, 2 * 2^n))
        $this->assertSame(8, $timeout->delaySeconds);
        $this->assertSame(1, $min->delaySeconds, 'never release with no delay at all');
        $this->assertSame(0, $min->accountCooldownSeconds, 'a 500 does not cool the account');
    }

    #[Test]
    public function server_error_backoff_is_capped(): void
    {
        $policy = new RetryPolicy(maxUpstreamAttempts: 50, baseSeconds: 2, capSeconds: 60, random: fn (int $min, int $max): int => $max);

        $this->assertSame(60, $policy->decide(new ServerError('HTTP 500'), 5)->delaySeconds);  // 2 * 2^5 = 64, capped
        $this->assertSame(60, $policy->decide(new ServerError('HTTP 500'), 40)->delaySeconds); // no overflow
    }

    #[Test]
    public function an_unauthorized_response_pauses_the_account(): void
    {
        $decision = $this->policy()->decide(new AccountUnauthorized('HTTP 401', 401), 1);

        $this->assertSame(RetryDecision::PAUSE_ACCOUNT, $decision->action);
        $this->assertSame(600, $decision->accountPauseSeconds);
        $this->assertSame(630, $decision->delaySeconds); // pause + random(0, 30)
    }

    #[Test]
    public function malformed_and_permanent_failures_are_not_retried(): void
    {
        $this->assertSame(RetryDecision::FAIL, $this->policy()->decide(new MalformedResponse('missing likes', 200), 1)->action);
        $this->assertSame(RetryDecision::FAIL, $this->policy()->decide(new PermanentFailure('HTTP 404', 404), 1)->action);
    }

    #[Test]
    public function it_gives_up_after_the_upstream_attempt_limit(): void
    {
        $fourth = $this->policy()->decide(new ServerError('HTTP 500'), 4);
        $fifth = $this->policy()->decide(new ServerError('HTTP 500'), 5);

        $this->assertSame(RetryDecision::RELEASE, $fourth->action);
        $this->assertSame(RetryDecision::FAIL, $fifth->action);
        $this->assertStringContainsString('5 upstream attempts', $fifth->reason);
    }

    #[Test]
    public function every_decision_explains_itself(): void
    {
        $this->assertNotSame('', $this->policy()->decide(new RateLimited('HTTP 429'), 1)->reason);
        $this->assertNotSame('', $this->policy()->decide(new MalformedResponse('missing likes', 200), 1)->reason);
    }

    #[Test]
    public function a_rate_limit_on_the_last_attempt_still_cools_the_account(): void
    {
        $decision = $this->policy()->decide(new RateLimited('HTTP 429', retryAfterSeconds: 45), upstreamAttempts: 5);

        $this->assertSame(RetryDecision::FAIL, $decision->action, 'this job is out of attempts');
        $this->assertSame(45, $decision->accountCooldownSeconds, 'but the account is still rate limited for its other profiles');
    }

    #[Test]
    public function an_unauthorized_response_on_the_last_attempt_still_pauses_the_account(): void
    {
        $decision = $this->policy()->decide(new AccountUnauthorized('HTTP 401', 401), upstreamAttempts: 5);

        $this->assertSame(RetryDecision::FAIL, $decision->action);
        $this->assertSame(600, $decision->accountPauseSeconds);
    }
}
