<?php

namespace Tests\Feature\Queue;

use App\Enums\RefreshOutcome;
use App\Exceptions\Upstream\MalformedResponse;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Queue\AccountThrottle;
use App\Queue\Middleware\AccountConcurrencyLimit;
use App\Queue\Middleware\AccountGate;
use App\Queue\Middleware\WithLogContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesTestRedis;
use Tests\TestCase;

class RefreshProfileJobRetryTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestRedis;

    private Profile $profile;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->travelTo(now()->startOfMinute());
        $this->profile = Profile::factory()->lastValid()->create(['refresh_pending_since' => now()]);
    }

    private function job(int $attempts = 1): RefreshProfileJob
    {
        $job = new RefreshProfileJob($this->profile->id, $this->profile->account_id);
        $job->setJob($this->fakeQueueJob('job-uuid-1', $attempts));

        return $job;
    }

    private function handle(RefreshProfileJob $job): RefreshProfileJob
    {
        $this->app->call([$job, 'handle']);

        return $job;
    }

    private function throttle(): AccountThrottle
    {
        return $this->app->make(AccountThrottle::class);
    }

    #[Test]
    public function success_neither_releases_nor_fails_the_job(): void
    {
        $this->fakeUpstream('madison420ivy', ['new_format']);

        $job = $this->handle($this->job());

        $job->assertNotReleased();
        $this->assertFalse($job->job->hasFailed());
        $this->assertSame(121000, $this->profile->fresh()->likes);
    }

    #[Test]
    public function a_rate_limit_cools_the_account_and_releases_the_job_until_after_the_cooldown(): void
    {
        $this->fakeUpstream('madison420ivy', [[429, '']]);

        $job = $this->handle($this->job());

        $cooldown = $this->throttle()->cooldownRemaining($this->profile->account_id);
        $this->assertGreaterThanOrEqual(5, $cooldown);
        $this->assertTrue($job->job->isReleased());
        $this->assertGreaterThanOrEqual($cooldown, $job->job->releaseDelay);
        $this->assertFalse($job->job->hasFailed());
        $this->assertSame(RefreshOutcome::RateLimited, RefreshAttempt::sole()->outcome);
        Sleep::assertNeverSlept();
    }

    #[Test]
    public function a_server_error_releases_with_backoff_and_does_not_cool_the_account(): void
    {
        $this->fakeUpstream('madison420ivy', [[500, '']]);

        $job = $this->handle($this->job());

        $this->assertTrue($job->job->isReleased());
        $this->assertGreaterThanOrEqual(1, $job->job->releaseDelay);
        $this->assertSame(0, $this->throttle()->cooldownRemaining($this->profile->account_id));
    }

    #[Test]
    public function an_unauthorized_response_pauses_the_account_and_releases_past_the_pause(): void
    {
        $this->fakeUpstream('madison420ivy', [[401, '']]);

        $job = $this->handle($this->job());

        $this->assertSame(600, $this->throttle()->pausedRemaining($this->profile->account_id));
        $this->assertGreaterThanOrEqual(600, $job->job->releaseDelay);
        $this->assertStringStartsWith('unauthorized', $this->profile->account->fresh()->pause_reason);
    }

    #[Test]
    public function a_malformed_response_fails_the_job_without_retrying(): void
    {
        $this->fakeUpstream('madison420ivy', ['missing_likes']);

        $job = $this->handle($this->job());

        $job->assertNotReleased();
        $this->assertTrue($job->job->hasFailed());
        $this->assertInstanceOf(MalformedResponse::class, $job->job->failedWith);
    }

    #[Test]
    public function it_fails_after_five_upstream_attempts_by_this_job(): void
    {
        foreach (range(1, 4) as $n) {
            RefreshAttempt::query()->create([
                'profile_id' => $this->profile->id, 'account_id' => $this->profile->account_id,
                'job_uuid' => 'job-uuid-1', 'job_attempt' => $n, 'attempt_no' => 1, 'handler' => 'fixed',
                'outcome' => RefreshOutcome::ServerError, 'http_status' => 500, 'duration_ms' => 3,
            ]);
        }
        $this->fakeUpstream('madison420ivy', [[500, '']]);

        $job = $this->handle($this->job(attempts: 9));

        $job->assertNotReleased();
        $this->assertTrue($job->job->hasFailed());
    }

    #[Test]
    public function deferrals_do_not_count_towards_the_upstream_attempt_limit(): void
    {
        // Job attempt 40: many releases, but only one upstream call so far.
        $this->fakeUpstream('madison420ivy', [[500, '']]);

        $job = $this->handle($this->job(attempts: 40));

        $this->assertTrue($job->job->isReleased());
        $this->assertFalse($job->job->hasFailed());
    }

    #[Test]
    public function the_failed_hook_clears_the_claim_and_backs_off(): void
    {
        $this->job()->failed(new MalformedResponse('missing likes', 200));

        $profile = $this->profile->fresh();
        $this->assertNull($profile->refresh_pending_since);
        $this->assertSame(1, $profile->consecutive_failures);
        $this->assertEquals(now()->addHour(), $profile->next_refresh_at);
        $this->assertSame('malformed: missing likes', $profile->last_failure_reason);
        $this->assertSame(120000, $profile->likes);
    }

    #[Test]
    public function the_failed_hook_also_handles_the_queue_giving_up(): void
    {
        $this->job()->failed(new MaxAttemptsExceededException('RefreshProfileJob has been attempted too many times.'));

        $profile = $this->profile->fresh();
        $this->assertNull($profile->refresh_pending_since);
        $this->assertStringStartsWith('MaxAttemptsExceededException', $profile->last_failure_reason);
    }

    #[Test]
    public function the_retry_limit_is_on_upstream_attempts_and_time_not_on_releases(): void
    {
        $job = new RefreshProfileJob(1, 1);

        $this->assertSame(0, $job->tries);
        $this->assertSame(20, $job->timeout);
        $this->assertEquals(now()->addMinutes(15), $job->retryUntil());
    }

    #[Test]
    public function the_fixed_mode_middleware_runs_in_this_order(): void
    {
        config(['refresh.handler' => 'fixed']);

        $this->assertSame(
            [WithLogContext::class, WithoutOverlapping::class, AccountGate::class, AccountConcurrencyLimit::class],
            array_map(fn ($m) => $m::class, (new RefreshProfileJob(1, 1))->middleware()),
        );
    }

    #[Test]
    public function the_profile_overlap_lock_expires_between_the_job_timeout_and_retry_after(): void
    {
        $overlap = collect((new RefreshProfileJob(7, 1))->middleware())->first(fn ($m) => $m instanceof WithoutOverlapping);

        $this->assertSame('profile:7', $overlap->key);
        $this->assertSame(30, $overlap->expiresAfter);
        $this->assertSame(5, $overlap->releaseAfter);
    }

    #[Test]
    public function legacy_mode_has_no_isolation_middleware_so_the_before_run_is_faithful(): void
    {
        config(['refresh.handler' => 'legacy']);

        $this->assertSame([], (new RefreshProfileJob(1, 1))->middleware());
    }

    #[Test]
    public function a_job_that_gives_up_on_a_rate_limit_still_cools_its_account(): void
    {
        foreach (range(1, 4) as $n) {
            RefreshAttempt::query()->create([
                'profile_id' => $this->profile->id, 'account_id' => $this->profile->account_id,
                'job_uuid' => 'job-uuid-1', 'job_attempt' => $n, 'attempt_no' => 1, 'handler' => 'fixed',
                'outcome' => RefreshOutcome::RateLimited, 'http_status' => 429, 'duration_ms' => 3,
            ]);
        }
        $this->fakeUpstream('madison420ivy', [[429, '']]);

        $job = $this->handle($this->job(attempts: 9));

        $this->assertTrue($job->job->hasFailed());
        $this->assertGreaterThan(0, $this->throttle()->cooldownRemaining($this->profile->account_id));
    }

    #[Test]
    public function a_job_that_gives_up_on_unauthorized_still_pauses_its_account(): void
    {
        foreach (range(1, 4) as $n) {
            RefreshAttempt::query()->create([
                'profile_id' => $this->profile->id, 'account_id' => $this->profile->account_id,
                'job_uuid' => 'job-uuid-1', 'job_attempt' => $n, 'attempt_no' => 1, 'handler' => 'fixed',
                'outcome' => RefreshOutcome::ServerError, 'http_status' => 500, 'duration_ms' => 3,
            ]);
        }
        $this->fakeUpstream('madison420ivy', [[401, '']]);

        $job = $this->handle($this->job(attempts: 9));

        $this->assertTrue($job->job->hasFailed());
        $this->assertGreaterThan(0, $this->throttle()->pausedRemaining($this->profile->account_id));
    }
}
