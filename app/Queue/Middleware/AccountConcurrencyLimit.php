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
 * take every worker; the others keep moving.
 *
 * A job that finds no free slot is released at once, never held waiting: a
 * worker waiting on a busy account's slot is a worker no other account can
 * use (head-of-line blocking; evidence/fairness-*.txt). It is released for
 * 1s, the Redis queue's smallest delay; availability is truncated to whole
 * seconds, so it is back within 0–1s.
 */
final readonly class AccountConcurrencyLimit
{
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
            ->block(0)
            ->then(
                function () use ($job, $next, &$result) {
                    $result = $next($job);
                },
                function () use ($job, $limit) {
                    $delay = 1; // the queue truncates to whole seconds, so this is 0–1s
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
