<?php

namespace App\Queue\Middleware;

use App\Jobs\RefreshProfileJob;
use App\Queue\AccountThrottle;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Holds a job back, without calling upstream, while its account is paused or
 * cooling down after a 429. The job is released until the cooldown ends (plus
 * jitter), not polled every second, so a busy account doesn't churn the queue.
 */
final readonly class AccountGate
{
    public function __construct(private AccountThrottle $throttle) {}

    public function handle(RefreshProfileJob $job, Closure $next): mixed
    {
        $paused = $this->throttle->pausedRemaining($job->accountId);
        $cooldown = $this->throttle->cooldownRemaining($job->accountId);
        $remaining = max($paused, $cooldown);

        if ($remaining === 0) {
            return $next($job);
        }

        $delay = $remaining + random_int(0, 2);
        $this->throttle->recordDeferral($job->accountId);
        Log::channel('refresh')->info('refresh.deferred', [
            'reason' => $paused >= $cooldown ? 'account_paused' : 'account_cooldown',
            'delay_seconds' => $delay,
        ]);
        $job->release($delay);

        return null;
    }
}
