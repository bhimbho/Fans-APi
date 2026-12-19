<?php

namespace Tests\Feature\Queue;

use App\Jobs\RefreshProfileJob;
use App\Scheduling\DispatchDueProfiles;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The timeouts must nest, or a job still running could be handed to a second
 * worker:
 *
 *   HTTP timeout < job timeout <= Horizon supervisor timeout < Redis retry_after
 *
 * These tests fail if someone changes one value without the others.
 */
class TimeoutChainTest extends TestCase
{
    private function supervisor(): array
    {
        return config('horizon.defaults.refresh-supervisor');
    }

    #[Test]
    public function the_http_request_gives_up_before_the_job_times_out(): void
    {
        $job = new RefreshProfileJob(1, 1);

        $this->assertSame(5.0, (float) config('refresh.http.timeout'));
        $this->assertSame(2.0, (float) config('refresh.http.connect_timeout'));
        $this->assertLessThan($job->timeout, config('refresh.http.timeout'));
    }

    #[Test]
    public function the_job_times_out_no_later_than_its_horizon_supervisor(): void
    {
        $job = new RefreshProfileJob(1, 1);

        $this->assertContains($job->queue, $this->supervisor()['queue'], 'this supervisor runs the job');
        $this->assertSame($job->timeout, $this->supervisor()['timeout']);
        $this->assertSame(0, $this->supervisor()['tries'], "the job's own retry limits apply");
    }

    #[Test]
    public function redis_hands_a_job_to_another_worker_only_after_the_supervisor_would_have_killed_it(): void
    {
        $this->assertSame(60, config('queue.connections.redis.retry_after'));
        $this->assertLessThan(config('queue.connections.redis.retry_after'), $this->supervisor()['timeout']);
    }

    #[Test]
    public function the_profile_lock_outlives_a_running_job_but_not_a_dead_one(): void
    {
        $job = new RefreshProfileJob(1, 1);
        $expires = (int) config('refresh.overlap.expire_after');

        $this->assertGreaterThanOrEqual($job->timeout, $expires);
        $this->assertLessThanOrEqual(config('queue.connections.redis.retry_after'), $expires);
    }

    #[Test]
    public function an_account_concurrency_slot_outlives_a_running_job(): void
    {
        $this->assertGreaterThanOrEqual((new RefreshProfileJob(1, 1))->timeout, config('refresh.concurrency.slot_seconds'));
    }

    #[Test]
    public function a_live_job_always_finishes_before_its_claim_counts_as_lost(): void
    {
        $this->assertLessThan(DispatchDueProfiles::STALE_CLAIM_MINUTES, config('refresh.retry_until_minutes'));
    }

    #[Test]
    public function the_refresh_workers_also_serve_the_workload_queue_after_real_work(): void
    {
        $this->assertSame(['refresh', 'refresh-workload'], $this->supervisor()['queue']);
    }

    #[Test]
    public function an_idle_worker_looks_again_sooner_than_a_deferred_job_comes_back(): void
    {
        // Deferred jobs come back within 1s. A worker that found the queue empty
        // and sleeps the default 3s would leave them sitting there.
        $this->assertLessThanOrEqual(0.5, $this->supervisor()['sleep'] ?? 3);
    }
}
