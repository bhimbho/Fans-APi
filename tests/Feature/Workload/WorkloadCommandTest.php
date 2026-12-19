<?php

namespace Tests\Feature\Workload;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Models\WorkloadRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesTestRedis;
use Tests\TestCase;

class WorkloadCommandTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestRedis;

    #[Test]
    public function workload_run_seeds_and_dispatches_the_busy_account_first(): void
    {
        Queue::fake();

        $this->artisan('workload:run', ['--mode' => 'fixed', '--busy' => 3, '--healthy' => 2, '--no-wait' => true])
            ->expectsOutputToContain('Dispatched 5')
            ->assertSuccessful();

        $order = Queue::pushed(RefreshProfileJob::class)->map(
            fn (RefreshProfileJob $job) => Profile::query()->find($job->profileId)->username,
        )->values()->all();
        $this->assertSame(['workload-busy-1', 'workload-busy-2', 'workload-busy-3', 'workload-healthy-1', 'workload-healthy-2'], $order);
        $this->assertSame('fixed', WorkloadRun::query()->sole()->mode);
    }

    #[Test]
    public function workload_run_refuses_a_mode_that_does_not_match_the_workers(): void
    {
        Queue::fake();
        config(['refresh.handler' => 'fixed']);

        $this->artisan('workload:run', ['--mode' => 'legacy', '--no-wait' => true])
            ->expectsOutputToContain('REFRESH_HANDLER=legacy')
            ->assertFailed();

        Queue::assertNothingPushed();
    }

    #[Test]
    public function workload_report_prints_the_latest_run(): void
    {
        Queue::fake();
        $this->artisan('workload:run', ['--mode' => 'fixed', '--busy' => 1, '--healthy' => 1, '--no-wait' => true]);

        $this->artisan('workload:report')
            ->expectsOutputToContain('workload-healthy')
            ->expectsOutputToContain('verified')
            ->assertSuccessful();
    }

    #[Test]
    public function workload_jobs_use_their_own_queue_and_leave_ordinary_work_alone(): void
    {
        Queue::fake();
        $ordinary = Profile::factory()->create(['username' => 'real-creator', 'next_refresh_at' => null]);
        Redis::rpush('queues:refresh', '{"uuid":"ordinary-job"}');
        Redis::zadd('queues:refresh:delayed', now()->addMinute()->getTimestamp(), '{"uuid":"ordinary-delayed"}');

        $this->artisan('workload:run', ['--mode' => 'fixed', '--busy' => 1, '--healthy' => 1, '--no-wait' => true])
            ->assertSuccessful();

        Queue::assertPushedOn('refresh-workload', RefreshProfileJob::class);
        Queue::assertNotPushed(RefreshProfileJob::class, fn (RefreshProfileJob $job) => $job->profileId === $ordinary->id);
        $this->assertNull($ordinary->fresh()->refresh_pending_since);
        $this->assertSame(1, Redis::llen('queues:refresh'), 'ordinary waiting jobs are not deleted');
        $this->assertSame(1, Redis::zcard('queues:refresh:delayed'), 'ordinary delayed jobs are not deleted');
    }

    #[Test]
    public function workload_run_refuses_to_run_in_production(): void
    {
        Queue::fake();
        $this->app['env'] = 'production';

        $this->artisan('workload:run', ['--mode' => 'fixed', '--no-wait' => true])
            ->expectsOutputToContain('production')
            ->assertFailed();

        Queue::assertNothingPushed();
        $this->assertSame(0, WorkloadRun::query()->count());
    }
}
