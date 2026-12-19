<?php

namespace Tests\Feature\Queue;

use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Queue\AccountThrottle;
use App\Queue\Middleware\AccountConcurrencyLimit;
use App\Queue\Middleware\AccountGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesTestRedis;
use Tests\TestCase;

class AccountIsolationMiddlewareTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestRedis;

    private Account $account;

    private RefreshProfileJob $job;

    private bool $ran = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->account = Account::factory()->create(['max_concurrency' => 1]);
        $this->job = (new RefreshProfileJob(10, $this->account->id))->withFakeQueueInteractions();
    }

    private function next(): \Closure
    {
        return function () {
            $this->ran = true;
        };
    }

    private function throttle(): AccountThrottle
    {
        return $this->app->make(AccountThrottle::class);
    }

    #[Test]
    public function the_gate_lets_jobs_through_when_the_account_is_clear(): void
    {
        $this->app->make(AccountGate::class)->handle($this->job, $this->next());

        $this->assertTrue($this->ran);
        $this->job->assertNotReleased();
    }

    #[Test]
    public function the_gate_holds_jobs_back_for_the_rest_of_the_cooldown_without_calling_upstream(): void
    {
        $this->throttle()->coolDown($this->account->id, 20);

        $this->app->make(AccountGate::class)->handle($this->job, $this->next());

        $this->assertFalse($this->ran);
        $this->assertTrue($this->job->job->isReleased());
        $this->assertGreaterThanOrEqual(19, $this->job->job->releaseDelay);
        $this->assertLessThanOrEqual(22, $this->job->job->releaseDelay);
        $this->assertSame(1, $this->throttle()->deferrals($this->account->id));
    }

    #[Test]
    public function the_gate_holds_jobs_back_while_the_account_is_paused(): void
    {
        $this->throttle()->pause($this->account->id, 300, 'unauthorized: HTTP 401');

        $this->app->make(AccountGate::class)->handle($this->job, $this->next());

        $this->assertFalse($this->ran);
        $this->assertGreaterThanOrEqual(299, $this->job->job->releaseDelay);
    }

    #[Test]
    public function another_accounts_cooldown_does_not_hold_this_one_back(): void
    {
        $this->throttle()->coolDown($this->account->id + 1, 20);

        $this->app->make(AccountGate::class)->handle($this->job, $this->next());

        $this->assertTrue($this->ran);
    }

    #[Test]
    public function the_concurrency_limit_runs_the_job_while_a_slot_is_free(): void
    {
        $this->app->make(AccountConcurrencyLimit::class)->handle($this->job, $this->next());

        $this->assertTrue($this->ran);
        $this->job->assertNotReleased();
    }

    #[Test]
    public function the_concurrency_limit_defers_a_job_when_the_account_uses_all_its_slots(): void
    {
        // Hold the account's only slot, as a running job would, and try a second job inside it.
        Redis::funnel("account:{$this->account->id}:funnel")->limit(1)->releaseAfter(60)->block(0)->then(function () {
            $this->app->make(AccountConcurrencyLimit::class)->handle($this->job, $this->next());
        });

        $this->assertFalse($this->ran);
        $this->assertTrue($this->job->job->isReleased());
        $this->assertGreaterThanOrEqual(1, $this->job->job->releaseDelay);
        $this->assertLessThanOrEqual(3, $this->job->job->releaseDelay);
        $this->assertSame(1, $this->throttle()->deferrals($this->account->id));
    }

    #[Test]
    public function a_job_waits_briefly_for_a_slot_before_it_is_deferred(): void
    {
        // Jobs take ~30ms, so a slot usually frees within one poll. Releasing at
        // once costs the job 1–3s in the delayed set instead.
        config(['refresh.concurrency.wait_seconds' => 2]); // the limiter counts whole seconds: 2 means 1–2s
        $started = hrtime(true);

        Redis::funnel("account:{$this->account->id}:funnel")->limit(1)->releaseAfter(60)->block(0)->then(function () {
            $this->app->make(AccountConcurrencyLimit::class)->handle($this->job, $this->next());
        });

        $waitedMs = (hrtime(true) - $started) / 1e6;
        $this->assertGreaterThanOrEqual(900, $waitedMs, 'polled for the slot before giving up');
        $this->assertLessThan(3000, $waitedMs);
        $this->assertTrue($this->job->job->isReleased());
    }

    #[Test]
    public function a_busy_account_does_not_use_another_accounts_slots(): void
    {
        $other = Account::factory()->create(['max_concurrency' => 1]);
        $otherJob = (new RefreshProfileJob(11, $other->id))->withFakeQueueInteractions();

        Redis::funnel("account:{$this->account->id}:funnel")->limit(1)->releaseAfter(60)->block(0)->then(function () use ($otherJob) {
            $this->app->make(AccountConcurrencyLimit::class)->handle($otherJob, $this->next());
        });

        $this->assertTrue($this->ran);
        $otherJob->assertNotReleased();
    }

    #[Test]
    public function the_slot_is_freed_when_the_job_finishes(): void
    {
        $this->app->make(AccountConcurrencyLimit::class)->handle($this->job, $this->next());
        $this->ran = false;

        $second = (new RefreshProfileJob(12, $this->account->id))->withFakeQueueInteractions();
        $this->app->make(AccountConcurrencyLimit::class)->handle($second, $this->next());

        $this->assertTrue($this->ran);
    }
}
