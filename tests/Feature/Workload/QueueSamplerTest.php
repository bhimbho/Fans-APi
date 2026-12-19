<?php

namespace Tests\Feature\Workload;

use App\Jobs\RefreshProfileJob;
use App\Models\QueueSample;
use App\Workload\QueueSampler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesTestRedis;
use Tests\TestCase;

class QueueSamplerTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestRedis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfMinute());
    }

    private function payload(string $uuid, int $pushedSecondsAgo, int $accountId = 1): string
    {
        return json_encode([
            'uuid' => $uuid,
            'pushedAt' => (string) (now()->subSeconds($pushedSecondsAgo)->getPreciseTimestamp(3) / 1000),
            'data' => ['command' => serialize(new RefreshProfileJob(profileId: 99, accountId: $accountId))],
        ]);
    }

    private function sampler(): QueueSampler
    {
        return $this->app->make(QueueSampler::class);
    }

    #[Test]
    public function an_empty_queue_has_no_oldest_job(): void
    {
        $sample = $this->sampler()->sample('refresh');

        $this->assertSame(0, $sample->waiting);
        $this->assertSame(0, $sample->delayedDue);
        $this->assertSame(0, $sample->reserved);
        $this->assertNull($sample->oldestWaitingAgeMs);
        $this->assertTrue($sample->isDrained());
    }

    #[Test]
    public function the_oldest_waiting_job_is_measured_from_its_first_dispatch(): void
    {
        Redis::rpush('queues:refresh', $this->payload('a', 30), $this->payload('b', 5));

        $sample = $this->sampler()->sample('refresh');

        $this->assertSame(2, $sample->waiting);
        $this->assertSame(30_000, $sample->oldestWaitingAgeMs);
        $this->assertFalse($sample->isDrained());
    }

    #[Test]
    public function released_jobs_that_are_due_again_count_as_waiting(): void
    {
        Redis::rpush('queues:refresh', $this->payload('a', 30));
        Redis::zadd('queues:refresh:delayed', now()->subSecond()->getTimestamp(), $this->payload('due', 90));
        Redis::zadd('queues:refresh:delayed', now()->addMinute()->getTimestamp(), $this->payload('later', 300));

        $sample = $this->sampler()->sample('refresh');

        $this->assertSame(1, $sample->delayedDue);
        $this->assertSame(2, $sample->delayedTotal);
        $this->assertSame(90_000, $sample->oldestWaitingAgeMs, 'a job still inside its delay is not waiting');
    }

    #[Test]
    public function running_jobs_are_counted_separately(): void
    {
        Redis::zadd('queues:refresh:reserved', now()->addMinute()->getTimestamp(), $this->payload('running', 10));

        $sample = $this->sampler()->sample('refresh');

        $this->assertSame(1, $sample->reserved);
        $this->assertNull($sample->oldestWaitingAgeMs);
        $this->assertFalse($sample->isDrained());
    }

    #[Test]
    public function a_sample_can_be_stored_for_a_run(): void
    {
        Redis::rpush('queues:refresh', $this->payload('a', 12));

        $this->sampler()->record('run-1', 'refresh');

        $row = QueueSample::query()->sole();
        $this->assertSame('run-1', $row->run_id);
        $this->assertSame(1, $row->waiting);
        $this->assertSame(12_000, $row->oldest_waiting_age_ms);
    }

    #[Test]
    public function the_oldest_waiting_job_is_also_measured_per_account(): void
    {
        // Account 1 is held back by its cooldown; account 2 must not wait behind it.
        Redis::rpush('queues:refresh', $this->payload('busy-old', 40, accountId: 1), $this->payload('healthy', 2, accountId: 2));
        Redis::zadd('queues:refresh:delayed', now()->subSecond()->getTimestamp(), $this->payload('busy-due', 25, accountId: 1));

        $sample = $this->sampler()->sample('refresh');

        $this->assertSame(40_000, $sample->oldestWaitingAgeMs);
        $this->assertSame([1 => 40_000, 2 => 2_000], $sample->oldestWaitingAgeMsByAccount);
    }

    #[Test]
    public function the_per_account_ages_are_stored_with_the_sample(): void
    {
        Redis::rpush('queues:refresh', $this->payload('a', 7, accountId: 3));

        $this->sampler()->record('run-1', 'refresh');

        $this->assertSame([3 => 7_000], QueueSample::query()->sole()->oldest_waiting_age_ms_by_account);
    }
}
