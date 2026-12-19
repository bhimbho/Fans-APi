<?php

namespace App\Scheduling;

use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Finds due profiles and dispatches one refresh each. Each profile is claimed
 * with an atomic UPDATE first, and only a successful claim dispatches, so work
 * that is already pending is never scheduled again. A claim older than an hour
 * is treated as lost (the worker died) and can be claimed again.
 */
final class DispatchDueProfiles
{
    public const int STALE_CLAIM_MINUTES = 60;

    /**
     * @param  string  $queue  Where the jobs go; the workload uses its own queue.
     * @param  (Closure(Builder<Profile>): mixed)|null  $scope  Limits which profiles are considered.
     */
    public function __invoke(int $chunkSize = 500, string $queue = RefreshProfileJob::QUEUE, ?Closure $scope = null): int
    {
        $now = now();
        $dispatched = 0;
        $query = Profile::query();

        if ($scope !== null) {
            $scope($query);
        }

        $this->due($query, $now)
            ->whereNotIn('account_id', Account::query()->select('id')->where('paused_until', '>', $now))
            ->select(['id', 'account_id'])
            ->lazyById($chunkSize)
            ->each(function (Profile $profile) use ($now, $queue, &$dispatched) {
                $claimed = $this->claimable(Profile::query()->whereKey($profile->id), $now)
                    ->update(['refresh_pending_since' => $now]);

                if ($claimed === 1) {
                    RefreshProfileJob::dispatch($profile->id, $profile->account_id)->onQueue($queue);
                    $dispatched++;
                }
            });

        return $dispatched;
    }

    /** @param  Builder<Profile>  $query */
    private function due(Builder $query, $now): Builder
    {
        return $this->claimable($query, $now)
            ->where(fn ($q) => $q->whereNull('next_refresh_at')->orWhere('next_refresh_at', '<=', $now));
    }

    /** @param  Builder<Profile>  $query */
    private function claimable(Builder $query, $now): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('refresh_pending_since')
            ->orWhere('refresh_pending_since', '<', $now->copy()->subMinutes(self::STALE_CLAIM_MINUTES)));
    }
}
