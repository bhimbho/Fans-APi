<?php

namespace App\Queue\Middleware;

use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Queue\AccountThrottle;
use Closure;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Facades\Log;

/**
 * Caps how many workers one account can occupy (accounts.max_concurrency),
 * with a Redis funnel shared by all workers. One busy account can then never
 * take every worker; the others keep moving. A job that finds no free slot
 * polls for one for up to wait_seconds (jobs take ~30ms, so one usually frees
 * within a poll), then is released for 1–3s. The wait is bounded and short:
 * it holds a worker, which is what the limit exists to protect.
 */
final readonly class AccountConcurrencyLimit
{
    private const int POLL_MS = 100;

    public function __construct(
        private RedisFactory $redis,
        private AccountThrottle $throttle,
    ) {}

    public function handle(RefreshProfileJob $job, Closure $next): mixed
    {
        $limit = (int) (Account::query()->whereKey($job->accountId)->value('max_concurrency') ?? 2);
        $result = null;

        $this->redis->connection()
            ->funnel("account:{$job->accountId}:funnel")
            ->limit(max(1, $limit))
            ->releaseAfter((int) config('refresh.concurrency.slot_seconds'))
            ->block((int) config('refresh.concurrency.wait_seconds', 0))
            ->sleep(self::POLL_MS)
            ->then(
                function () use ($job, $next, &$result) {
                    $result = $next($job);
                },
                function () use ($job, $limit) {
                    $delay = random_int(1, 3);
                    $this->throttle->recordDeferral($job->accountId);
                    Log::channel('refresh')->info('refresh.deferred', [
                        'reason' => 'account_concurrency',
                        'limit' => $limit,
                        'delay_seconds' => $delay,
                    ]);
                    $job->release($delay);
                },
            );

        return $result;
    }
}
