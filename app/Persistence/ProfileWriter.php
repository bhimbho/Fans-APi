<?php

namespace App\Persistence;

use App\Data\ProfileData;
use App\Data\WriteResult;
use App\Models\Profile;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * Applies validated profile data with one conditional UPDATE:
 *
 *   UPDATE profiles SET ... WHERE id = ? AND (revision IS NULL OR revision < ?)
 *
 * The database enforces ordering, so a late response with an older revision,
 * a replayed job or two concurrent workers can never overwrite newer data,
 * whatever the timing.
 *
 * Allow-listed extras are merged into the stored JSON in the same statement
 * (extra = COALESCE(extra, '{}') || new), so an extra the response did not
 * provide, or provided with the wrong type, keeps its stored value.
 */
final class ProfileWriter
{
    public function apply(Profile $profile, ProfileData $data): WriteResult
    {
        $now = now();

        $updated = Profile::query()
            ->whereKey($profile->getKey())
            ->where(fn ($query) => $query->whereNull('revision')->orWhere('revision', '<', $data->revision))
            ->update($data->columns() + $this->mergedExtra($data) + [
                'last_attempt_at' => $now,
                'last_success_at' => $now,
                'consecutive_failures' => 0,
            ]);

        if ($updated === 1) {
            return new WriteResult(WriteResult::APPLIED, $data->revision);
        }

        // Nothing changed: the stored revision is the same or newer.
        $stored = (int) Profile::query()->whereKey($profile->getKey())->value('revision');

        return new WriteResult(
            $stored === $data->revision ? WriteResult::DUPLICATE : WriteResult::STALE_REVISION,
            $stored,
        );
    }

    /** @return array<string, Expression> */
    private function mergedExtra(ProfileData $data): array
    {
        if ($data->extra() === []) {
            return [];
        }

        // The JSON is built from typed, allow-listed values and quoted by the driver.
        $json = DB::connection()->getPdo()->quote(json_encode($data->extra(), JSON_THROW_ON_ERROR));

        return ['extra' => DB::raw("COALESCE(extra, '{}'::jsonb) || {$json}::jsonb")];
    }
}
