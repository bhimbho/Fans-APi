<?php

namespace App\Queue\Middleware;

use App\Jobs\RefreshProfileJob;
use Closure;
use Illuminate\Support\Facades\Context;

/**
 * Puts the job's identifiers in Laravel Context, which is added to every log
 * record. Laravel resets Context at the start of each job, so one job's IDs
 * never leak into the next job a long-running worker runs (unlike
 * Log::withContext). Never put credentials here.
 */
final class WithLogContext
{
    public function handle(RefreshProfileJob $job, Closure $next): mixed
    {
        Context::add([
            'account_id' => $job->accountId,
            'profile_id' => $job->profileId,
            'job_uuid' => $job->job?->uuid(),
            'attempt' => $job->attempts(),
            'handler' => (string) config('refresh.handler'),
        ]);

        return $next($job);
    }
}
