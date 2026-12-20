<?php

namespace App\Recovery;

use App\Data\RepairResult;
use App\Enums\RefreshOutcome;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use Carbon\CarbonInterface;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;

/**
 * Lets the fixed handler heal what the legacy handler damaged, without
 * inventing data.
 *
 * Why it's needed: legacy stored likes 0 at the *current* revision (11) and
 * called it success. The fixed writer only applies a newer revision, so a
 * correct re-fetch of revision 11 is a duplicate; legacy also scheduled the
 * profile 72h out.
 *
 * A legacy "success" that stored likes 0 is only evidence of damage when the
 * response it came from carried no data:
 *
 *  - Error response (status not 2xx: a 429 or 500 recorded as success). Certain
 *    damage: the latest demonstrably valid likes and revision before it are
 *    restored from refresh_attempts, or with no history the revision is cleared.
 *    Demonstrably valid means validated by the fixed handler (any likes,
 *    including 0), or a legacy 2xx success with likes above 0. A legacy zero is
 *    never evidence, because it is exactly what the bug produced.
 *  - HTTP 200 with likes 0. Ambiguous: an explicit 0 is valid, and from the
 *    database alone it can't be told apart from the new-format bug. The data is
 *    not touched; the revision watermark is lowered by one, so the same
 *    revision can be fetched once more and validated by the fixed parser.
 *    Older revisions are still refused. Upstream decides, not history.
 *
 * Every damaged profile is made due now, and a pending claim with no job behind
 * it (no unique-job lock) is cleared, so the next dispatch really re-fetches it.
 * A claim held by a live job is left: that job re-fetches and clears it.
 *
 * Profiles are only touched while the damaged state is still what's stored
 * (same likes and revision), so a refresh landing in between is never undone.
 * Genuine zeros validated by the fixed handler are never candidates.
 */
final class RepairCorruptedProfiles
{
    public function __construct(private Cache $cache) {}

    public function __invoke(CarbonInterface $since, bool $apply): RepairResult
    {
        $counts = ['damaged' => 0, 'restored' => 0, 'reset' => 0, 'revalidate' => 0, 'claims' => 0];

        Profile::query()
            ->where(fn ($q) => $q->where('likes', 0)->orWhereNull('likes'))
            ->whereHas('attempts', fn ($q) => $this->damaging($q, $since))
            ->select(['id', 'account_id', 'username', 'likes', 'revision', 'refresh_pending_since'])
            ->lazyById(500)
            ->each(function (Profile $profile) use ($since, $apply, &$counts) {
                $latest = $this->damaging($profile->attempts(), $since)->latest('created_at')->latest('id')->first();

                if ($latest->revision !== $profile->revision) {
                    return; // something newer was stored after the damage
                }

                $counts['damaged']++;
                [$kind, $changes, $good] = $this->plan($profile, $latest, $since);
                $counts[$kind]++;

                $clearClaim = $profile->refresh_pending_since !== null && $this->claimIsAbandoned($profile);
                if ($clearClaim) {
                    $counts['claims']++;
                    $changes['refresh_pending_since'] = null;
                }

                if (! $apply) {
                    return;
                }

                $updated = Profile::query()
                    ->whereKey($profile->id)
                    ->where(fn ($q) => $profile->likes === null ? $q->whereNull('likes') : $q->where('likes', $profile->likes))
                    ->where(fn ($q) => $profile->revision === null ? $q->whereNull('revision') : $q->where('revision', $profile->revision))
                    ->update($changes);

                Log::channel('refresh')->info('refresh.repair', [
                    'profile_id' => $profile->id,
                    'username' => $profile->username,
                    'evidence' => $kind,
                    'damaging_attempt' => $latest->id,
                    'damaging_http_status' => $latest->http_status,
                    'from' => ['likes' => $profile->likes, 'revision' => $profile->revision],
                    'to' => $changes,
                    'restored_from_attempt' => $good?->id,
                    'applied' => $updated === 1,
                ]);
            });

        return new RepairResult(
            $apply, $counts['damaged'], $counts['restored'], $counts['reset'], $counts['revalidate'], $counts['claims'],
        );
    }

    /** @return array{0: string, 1: array<string, mixed>, 2: ?RefreshAttempt} */
    private function plan(Profile $profile, RefreshAttempt $damage, CarbonInterface $since): array
    {
        $due = ['next_refresh_at' => null];
        $fromErrorResponse = $damage->http_status === null || $damage->http_status < 200 || $damage->http_status >= 300;

        if (! $fromErrorResponse) {
            // Ambiguous zero: allow exactly one more fetch of the same revision.
            return ['revalidate', $due + ($profile->revision === null ? [] : ['revision' => max(0, $profile->revision - 1)]), null];
        }

        $good = $profile->attempts()
            ->where('outcome', RefreshOutcome::Success)
            ->whereNotNull('likes')
            ->whereNotNull('revision')
            ->whereBetween('http_status', [200, 299])
            ->where(fn ($q) => $q->where('handler', '!=', 'legacy')->orWhere('likes', '>', 0))
            ->where(fn ($q) => $q->where('created_at', '<', $damage->created_at)
                ->orWhere(fn ($q) => $q->where('created_at', $damage->created_at)->where('id', '<', $damage->id)))
            ->latest('created_at')->latest('id')
            ->first();

        return $good === null
            ? ['reset', $due + ['revision' => null], null]
            : ['restored', $due + ['likes' => $good->likes, 'revision' => $good->revision], $good];
    }

    /** A queued or running job holds the profile's unique lock until it finishes; no lock, no job. */
    private function claimIsAbandoned(Profile $profile): bool
    {
        $lock = $this->cache->lock(UniqueLock::getKey(new RefreshProfileJob($profile->id, $profile->account_id)), 10);

        if (! $lock->get()) {
            return false;
        }
        $lock->release();

        return true;
    }

    /** Legacy "successes" that stored likes 0 (missing field, or an error response). */
    private function damaging(Builder|HasMany $query, CarbonInterface $since): Builder|HasMany
    {
        return $query
            ->where('handler', 'legacy')
            ->where('outcome', RefreshOutcome::Success)
            ->where(fn ($q) => $q->where('likes', 0)->orWhereNull('likes'))
            ->where('created_at', '>=', $since);
    }
}
