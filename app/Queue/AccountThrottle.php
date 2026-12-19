<?php

namespace App\Queue;

use App\Models\Account;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;

/**
 * Per-account back-pressure, shared by every worker:
 *  - cooldown: short, in Redis, set after a 429 so the account's other jobs
 *    wait instead of hitting upstream again
 *  - pause: longer, on the account row (visible in the database and used by
 *    the scheduler), set after 401/403
 *  - deferral counter: how many times a job was held back, for the report
 */
final readonly class AccountThrottle
{
    public function __construct(private RedisFactory $redis) {}

    /** Starts or extends a cooldown. A shorter one never cuts a longer one short. */
    public function coolDown(int $accountId, int $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        $key = $this->cooldownKey($accountId);
        $remainingMs = (int) $this->connection()->pttl($key);

        if ($remainingMs < $seconds * 1000) {
            $this->connection()->set($key, '1', 'EX', $seconds);
        }
    }

    public function cooldownRemaining(int $accountId): int
    {
        $remainingMs = (int) $this->connection()->pttl($this->cooldownKey($accountId));

        return $remainingMs > 0 ? (int) ceil($remainingMs / 1000) : 0;
    }

    public function clearCooldown(int $accountId): void
    {
        $this->connection()->del($this->cooldownKey($accountId));
    }

    public function pause(int $accountId, int $seconds, string $reason): void
    {
        Account::query()->whereKey($accountId)->update([
            'paused_until' => now()->addSeconds($seconds),
            'pause_reason' => mb_strimwidth($reason, 0, 255, '…'),
        ]);
    }

    public function pausedRemaining(int $accountId): int
    {
        $until = Account::query()->whereKey($accountId)->value('paused_until');

        if ($until === null) {
            return 0;
        }

        return max(0, (int) ceil(now()->diffInSeconds($until, absolute: false)));
    }

    public function recordDeferral(int $accountId): void
    {
        $this->connection()->incr($this->deferralKey($accountId));
    }

    public function deferrals(int $accountId): int
    {
        return (int) $this->connection()->get($this->deferralKey($accountId));
    }

    public function resetDeferrals(int $accountId): void
    {
        $this->connection()->del($this->deferralKey($accountId));
    }

    private function connection(): Connection
    {
        return $this->redis->connection();
    }

    private function cooldownKey(int $accountId): string
    {
        return "account:{$accountId}:cooldown";
    }

    private function deferralKey(int $accountId): string
    {
        return "metrics:deferrals:{$accountId}";
    }
}
