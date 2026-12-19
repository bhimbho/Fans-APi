<?php

namespace App\Recovery;

use App\Data\RepairResult;
use App\Enums\RefreshOutcome;
use App\Models\Profile;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;

/**
 * Undoes the incident's damage so the fixed handler can heal it.
 *
 * The legacy handler stored likes 0 at the *current* revision (11) and called
 * it success. The fixed writer only applies a newer revision, so re-fetching
 * revision 11 is a duplicate and the zero would stay until upstream publishes
 * 12; legacy also pushed next_refresh_at 24–72h out. So for each damaged
 * profile this:
 *
 *  1. restores the last valid likes and revision from refresh_attempts
 *     (a success with likes > 0 recorded before the damage), or, with no such
 *     history, clears the revision so any fetched revision applies;
 *  2. makes the profile due now.
 *
 * Damaged = stored likes are 0 or null, and a legacy "success" that stored
 * likes 0 since $since is still what's stored (same revision). Genuine zeros
 * validated by the fixed handler, and profiles changed since, are not touched.
 * Each update is conditional on that stored state, so it can't clobber a
 * refresh that lands in between.
 */
final class RepairCorruptedProfiles
{
    public function __invoke(CarbonInterface $since, bool $apply): RepairResult
    {
        $damaged = $restored = $reset = 0;

        Profile::query()
            ->where(fn ($q) => $q->where('likes', 0)->orWhereNull('likes'))
            ->whereHas('attempts', fn ($q) => $this->damaging($q, $since))
            ->select(['id', 'username', 'likes', 'revision'])
            ->lazyById(500)
            ->each(function (Profile $profile) use ($since, $apply, &$damaged, &$restored, &$reset) {
                $damage = $this->damaging($profile->attempts(), $since)->oldest('created_at')->oldest('id')->first();
                $latestDamage = $this->damaging($profile->attempts(), $since)->latest('created_at')->latest('id')->first();

                if ($latestDamage->revision !== $profile->revision) {
                    return; // something newer was stored after the damage
                }

                $damaged++;
                $good = $profile->attempts()
                    ->where('outcome', RefreshOutcome::Success)
                    ->where('likes', '>', 0)
                    ->whereNotNull('revision')
                    ->where('created_at', '<', $damage->created_at)
                    ->latest('created_at')->latest('id')
                    ->first();

                $good === null ? $reset++ : $restored++;

                if (! $apply) {
                    return;
                }

                $changes = ['next_refresh_at' => null] + ($good === null
                    ? ['revision' => null]
                    : ['likes' => $good->likes, 'revision' => $good->revision]);

                $updated = Profile::query()
                    ->whereKey($profile->id)
                    ->where(fn ($q) => $q->where('likes', 0)->orWhereNull('likes'))
                    ->where(fn ($q) => $profile->revision === null
                        ? $q->whereNull('revision')
                        : $q->where('revision', $profile->revision))
                    ->update($changes);

                Log::channel('refresh')->info('refresh.repair', [
                    'profile_id' => $profile->id,
                    'username' => $profile->username,
                    'from' => ['likes' => $profile->likes, 'revision' => $profile->revision],
                    'to' => $changes,
                    'restored_from_attempt' => $good?->id,
                    'applied' => $updated === 1,
                ]);
            });

        return new RepairResult($apply, $damaged, $restored, $reset);
    }

    /** Legacy "successes" that stored likes 0 (missing field, or wiped by an error). */
    private function damaging(Builder|HasMany $query, CarbonInterface $since): Builder|HasMany
    {
        return $query
            ->where('handler', 'legacy')
            ->where('outcome', RefreshOutcome::Success)
            ->where(fn ($q) => $q->where('likes', 0)->orWhereNull('likes'))
            ->where('created_at', '>=', $since);
    }
}
