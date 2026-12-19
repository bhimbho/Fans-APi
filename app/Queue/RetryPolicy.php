<?php

namespace App\Queue;

use App\Data\RetryDecision;
use App\Enums\FailureKind;
use App\Exceptions\Upstream\RateLimited;
use App\Exceptions\Upstream\UpstreamException;
use Closure;

/**
 * Every retry rule in one pure class.
 *
 * | Failure          | Decision                                                      |
 * |------------------|---------------------------------------------------------------|
 * | rate_limited     | cool the whole account for random(b·2^(n-1), b·2^n), capped   |
 * |                  | (or Retry-After if sent); release after the cooldown + 0–2s   |
 * | server_error,    | release after full jitter: random(0, min(cap, base·2^n)), ≥1s |
 * | timeout          |                                                               |
 * | unauthorized     | pause the account; release after the pause + 0–30s            |
 * | malformed,       | fail now: retrying cannot fix it                              |
 * | permanent        |                                                               |
 *
 * n is the number of upstream calls this job has made. After the limit, fail.
 */
final readonly class RetryPolicy
{
    /** @var Closure(int, int): int */
    private Closure $random;

    /** @param  (Closure(int, int): int)|null  $random  Injectable for tests. */
    public function __construct(
        private int $maxUpstreamAttempts = 5,
        private int $baseSeconds = 2,
        private int $capSeconds = 60,
        private int $rateLimitBaseSeconds = 5,
        private int $pauseSeconds = 600,
        ?Closure $random = null,
    ) {
        $this->random = $random ?? random_int(...);
    }

    public function decide(UpstreamException $e, int $upstreamAttempts): RetryDecision
    {
        $kind = $e->kind();

        if (! $kind->isRetryable()) {
            return RetryDecision::fail("{$kind->value} is not retryable");
        }

        $decision = match ($kind) {
            FailureKind::RateLimited => $this->rateLimited($e, $upstreamAttempts),
            FailureKind::Unauthorized => RetryDecision::pauseAccount(
                $this->pauseSeconds,
                $this->pauseSeconds + $this->random(0, 30),
                'account unauthorized: paused',
            ),
            default => RetryDecision::release(
                max(1, $this->random(0, $this->exponential($this->baseSeconds, $upstreamAttempts))),
                "{$kind->value}: backoff with full jitter",
            ),
        };

        // Out of attempts: this job stops, but the account protection still
        // applies, because the account's other profiles would hit the same limit.
        if ($upstreamAttempts >= $this->maxUpstreamAttempts) {
            return $decision->butFail("gave up after {$upstreamAttempts} upstream attempts");
        }

        return $decision;
    }

    private function rateLimited(UpstreamException $e, int $attempt): RetryDecision
    {
        $retryAfter = $e instanceof RateLimited ? $e->retryAfterSeconds : null;

        $cooldown = $retryAfter ?? $this->random(
            min($this->capSeconds, $this->exponential($this->rateLimitBaseSeconds, $attempt - 1)),
            $this->exponential($this->rateLimitBaseSeconds, $attempt),
        );

        return RetryDecision::release(
            $cooldown + $this->random(0, 2),
            $retryAfter !== null ? 'rate limited: Retry-After honoured' : 'rate limited: randomized account cooldown',
            accountCooldownSeconds: $cooldown,
        );
    }

    /** min(cap, base · 2^n), without overflowing for large n. */
    private function exponential(int $base, int $n): int
    {
        return $n >= 31 ? $this->capSeconds : (int) min($this->capSeconds, $base * (2 ** $n));
    }

    private function random(int $min, int $max): int
    {
        return ($this->random)($min, max($min, $max));
    }
}
