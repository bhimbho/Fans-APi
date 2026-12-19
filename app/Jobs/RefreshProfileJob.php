<?php

namespace App\Jobs;

use App\Contracts\RefreshHandler;
use App\Data\RefreshContext;
use App\Data\RetryDecision;
use App\Exceptions\Upstream\UpstreamException;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Queue\AccountThrottle;
use App\Queue\Middleware\AccountConcurrencyLimit;
use App\Queue\Middleware\AccountGate;
use App\Queue\Middleware\WithLogContext;
use App\Queue\RetryPolicy;
use App\Scheduling\CompleteRefresh;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Refreshes one profile. The handler does the work; this class decides what
 * happens to the job afterwards.
 *
 * Retry limits: tries = 0 (unlimited releases), because releases by the
 * account guards are waiting, not failing. The real limits are
 * retryUntil (15 minutes) and RetryPolicy's cap on upstream calls.
 */
class RefreshProfileJob implements ShouldBeUnique, ShouldQueue
{
    public const string QUEUE = 'refresh';

    use Queueable;

    public int $tries = 0;

    /** Must not exceed the Horizon supervisor timeout (TimeoutChainTest). */
    public int $timeout = 20;

    /** Matches the scheduler's stale-claim window. */
    public int $uniqueFor = 3600;

    public function __construct(
        public readonly int $profileId,
        public readonly int $accountId,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function uniqueId(): string
    {
        return (string) $this->profileId;
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes((int) config('refresh.retry_until_minutes'));
    }

    /** @return list<object> */
    public function middleware(): array
    {
        // The legacy "before" setup had no isolation at all.
        if (config('refresh.handler') === 'legacy') {
            return [];
        }

        return [
            new WithLogContext,
            (new WithoutOverlapping("profile:{$this->profileId}"))
                ->expireAfter((int) config('refresh.overlap.expire_after'))
                ->releaseAfter((int) config('refresh.overlap.release_after')),
            app(AccountGate::class),
            app(AccountConcurrencyLimit::class),
        ];
    }

    public function handle(RefreshHandler $handler, RetryPolicy $policy, AccountThrottle $throttle): void
    {
        $profile = Profile::query()->find($this->profileId);

        if ($profile === null) {
            return;
        }

        Context::add('username', $profile->username);
        $context = RefreshContext::forProfile(
            $profile,
            jobUuid: $this->job?->uuid(),
            attempt: $this->attempts(),
            handler: (string) config('refresh.handler'),
        );

        try {
            $handler->refresh($profile, $context);
        } catch (UpstreamException $e) {
            $this->decide($e, $policy, $throttle, $this->upstreamAttempts($context));
        }
    }

    /** The final failure: clears the claim and backs off (CompleteRefresh). */
    public function failed(?Throwable $e): void
    {
        $profile = Profile::query()->find($this->profileId);

        if ($profile === null) {
            return;
        }

        $reason = $e instanceof UpstreamException
            ? $e->reason()
            : class_basename($e ?? 'Unknown').': '.($e?->getMessage() ?? '');

        app(CompleteRefresh::class)->failure($profile, $reason);
        Log::channel('refresh')->warning('refresh.failed', [
            'profile_id' => $this->profileId,
            'account_id' => $this->accountId,
            'reason' => $reason,
        ]);
    }

    private function decide(UpstreamException $e, RetryPolicy $policy, AccountThrottle $throttle, int $upstreamAttempts): void
    {
        $decision = $policy->decide($e, $upstreamAttempts);

        $throttle->coolDown($this->accountId, $decision->accountCooldownSeconds);

        if ($decision->action === RetryDecision::PAUSE_ACCOUNT) {
            $throttle->pause($this->accountId, $decision->accountPauseSeconds, $e->reason());
        }

        Log::channel('refresh')->info('refresh.retry', $decision->toLogContext() + [
            'failure' => $e->kind()->value,
            'upstream_attempts' => $upstreamAttempts,
        ]);

        if ($decision->action === RetryDecision::FAIL) {
            $this->fail($e);

            return;
        }

        $this->release($decision->delaySeconds);
    }

    /** Upstream calls made by this job so far, across releases (one row each). */
    private function upstreamAttempts(RefreshContext $context): int
    {
        if ($context->jobUuid === null) {
            return 1;
        }

        return RefreshAttempt::query()->where('job_uuid', $context->jobUuid)->count();
    }
}
