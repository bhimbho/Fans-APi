<?php

namespace App\Workload;

use App\Data\QueueSnapshot;
use App\Models\QueueSample;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;

/**
 * Reads the Laravel Redis queue directly: queues:{name} (ready list),
 * queues:{name}:delayed and queues:{name}:reserved (sorted sets).
 */
final readonly class QueueSampler
{
    /** Released jobs rejoin the list at the tail, so the head isn't always the oldest: scan this many. */
    private const int SCAN = 1000;

    public function __construct(private RedisFactory $redis) {}

    public function sample(string $queue): QueueSnapshot
    {
        $redis = $this->connection();
        $key = "queues:{$queue}";
        $now = now();

        $ready = (array) $redis->lrange($key, 0, self::SCAN - 1);
        $due = (array) $redis->zrangebyscore("{$key}:delayed", '-inf', (string) $now->getTimestamp(), ['limit' => [0, self::SCAN]]);

        [$oldest, $oldestByAccount] = $this->oldestAges([...$ready, ...$due], $now->getPreciseTimestamp(3) / 1000);

        return new QueueSnapshot(
            waiting: (int) $redis->llen($key),
            delayedDue: (int) $redis->zcount("{$key}:delayed", '-inf', (string) $now->getTimestamp()),
            delayedTotal: (int) $redis->zcard("{$key}:delayed"),
            reserved: (int) $redis->zcard("{$key}:reserved"),
            oldestWaitingAgeMs: $oldest,
            oldestWaitingAgeMsByAccount: $oldestByAccount,
        );
    }

    public function record(string $runId, string $queue): QueueSnapshot
    {
        $snapshot = $this->sample($queue);

        QueueSample::query()->create([
            'run_id' => $runId,
            'sampled_at' => now(),
            'waiting' => $snapshot->waiting,
            'delayed_due' => $snapshot->delayedDue,
            'delayed_total' => $snapshot->delayedTotal,
            'reserved' => $snapshot->reserved,
            'oldest_waiting_age_ms' => $snapshot->oldestWaitingAgeMs,
            'oldest_waiting_age_ms_by_account' => $snapshot->oldestWaitingAgeMsByAccount,
        ]);

        return $snapshot;
    }

    /**
     * @param  list<string>  $payloads
     * @return array{0: ?int, 1: array<int, int>} oldest age overall, oldest age per account id
     */
    private function oldestAges(array $payloads, float $nowSeconds): array
    {
        $oldest = null;
        $byAccount = [];

        foreach ($payloads as $payload) {
            $decoded = json_decode($payload, true);
            $pushedAt = $decoded['pushedAt'] ?? null;

            if (! is_numeric($pushedAt)) {
                continue;
            }

            $pushedAt = (float) $pushedAt;
            $oldest = $oldest === null ? $pushedAt : min($oldest, $pushedAt);

            $accountId = $this->accountId($decoded['data']['command'] ?? null);
            if ($accountId !== null) {
                $byAccount[$accountId] = min($byAccount[$accountId] ?? $pushedAt, $pushedAt);
            }
        }

        $age = fn (float $pushedAt) => max(0, (int) round(($nowSeconds - $pushedAt) * 1000));
        ksort($byAccount);

        return [$oldest === null ? null : $age($oldest), array_map($age, $byAccount)];
    }

    /** Reads RefreshProfileJob::$accountId from the serialized command without unserializing it. */
    private function accountId(mixed $command): ?int
    {
        return is_string($command) && preg_match('/"accountId";i:(\d+);/', $command, $m) ? (int) $m[1] : null;
    }

    private function connection(): Connection
    {
        return $this->redis->connection();
    }
}
