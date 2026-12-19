<?php

namespace App\Refresh;

use App\Contracts\ProfileSource;
use App\Contracts\RefreshHandler;
use App\Data\RefreshContext;
use App\Enums\RefreshOutcome;
use App\Models\Profile;
use App\Persistence\AttemptRecorder;
use App\Scheduling\CompleteRefresh;
use Illuminate\Support\Sleep;

/**
 * THE BROKEN HANDLER, kept on purpose to reproduce the incident
 * (REFRESH_HANDLER=legacy). Do not use it for real work.
 *
 * Its bugs, as the brief describes them:
 *  - reads `likes` from the top level only and defaults a missing value to 0
 *  - marks every response as a successful refresh, whatever its status or body
 *  - overwrites stored data and revision unconditionally (no ordering check)
 *  - retries 429 and 5xx inside the job by sleeping, which blocks the worker
 *  - relies on the HTTP client's default 30s timeout
 *
 * It records every upstream call through the shared AttemptRecorder only so
 * that before and after can be measured the same way.
 */
final readonly class LegacyRefreshHandler implements RefreshHandler
{
    public const int MAX_RETRIES = 5;

    private const array RETRYABLE = [429, 500, 502, 503, 504];

    public function __construct(
        private ProfileSource $source,
        private AttemptRecorder $attempts,
        private CompleteRefresh $complete,
    ) {}

    public function refresh(Profile $profile, RefreshContext $context): void
    {
        $attemptNo = 0;

        while (true) {
            $attemptNo++;
            $response = $this->source->fetch($profile->username);

            if (! in_array($response->status, self::RETRYABLE, true) || $attemptNo > self::MAX_RETRIES) {
                break;
            }

            $this->attempts->record(
                $context,
                $attemptNo,
                $response->status === 429 ? RefreshOutcome::RateLimited : RefreshOutcome::ServerError,
                $response->status,
                $response->durationMs,
            );

            // Retry on a randomized delay... by sleeping on the worker.
            Sleep::for(random_int(1, 5))->seconds();
        }

        $data = json_decode($response->body, true);
        $data = is_array($data) ? $data : [];

        $profile->forceFill([
            'likes' => $data['likes'] ?? 0,
            'revision' => $data['revision'] ?? null,
            'name' => $data['name'] ?? null,
            'about' => $data['about'] ?? null,
            'avatar_url' => $data['avatar'] ?? null,
            'header_url' => $data['header'] ?? null,
            'posts_count' => $data['postsCount'] ?? null,
            'photos_count' => $data['photosCount'] ?? null,
            'videos_count' => $data['videosCount'] ?? null,
            'is_verified' => $data['isVerified'] ?? null,
            'joined_at' => $data['joinDate'] ?? null,
            'last_attempt_at' => now(),
            'last_success_at' => now(),
        ])->save();

        $this->attempts->record(
            $context,
            $attemptNo,
            RefreshOutcome::Success,
            $response->status,
            $response->durationMs,
            revision: $profile->revision,
            likes: $profile->likes,
        );

        // Scheduled like any success: claim closed, next refresh by tier (72h for likes 0).
        $this->complete->success($profile);
    }
}
