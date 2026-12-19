<?php

namespace App\Scheduling;

use App\Enums\RefreshTier;
use App\Models\Profile;
use Illuminate\Support\Facades\DB;

/**
 * Ends a refresh: clears the pending claim and decides when the profile is
 * next due. See PLAN.md, "The pending-claim lifecycle".
 */
final class CompleteRefresh
{
    /** After success, duplicate or stale_revision: next refresh by tier. */
    public function success(Profile $profile): void
    {
        $likes = Profile::query()->whereKey($profile->getKey())->value('likes');

        Profile::query()->whereKey($profile->getKey())->update([
            'refresh_pending_since' => null,
            'next_refresh_at' => now()->addHours(RefreshTier::forLikes($likes)->hours()),
        ]);
    }

    /**
     * After a final failure: back off 1h, 2h, 4h... capped at the tier, so a
     * failing profile is not redispatched every minute. Profile data is never
     * touched.
     */
    public function failure(Profile $profile, string $reason): void
    {
        DB::transaction(function () use ($profile, $reason) {
            $current = Profile::query()->whereKey($profile->getKey())->lockForUpdate()->firstOrFail(['likes', 'consecutive_failures']);
            $failures = $current->consecutive_failures + 1;
            $hours = min(2 ** ($failures - 1), RefreshTier::forLikes($current->likes)->hours());

            Profile::query()->whereKey($profile->getKey())->update([
                'refresh_pending_since' => null,
                'consecutive_failures' => $failures,
                'last_failure_at' => now(),
                'last_failure_reason' => mb_strimwidth($reason, 0, 255, '…'),
                'next_refresh_at' => now()->addHours($hours),
            ]);
        });
    }
}
