<?php

namespace App\Jobs;

use App\Contracts\RefreshHandler;
use App\Data\RefreshContext;
use App\Models\Profile;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Refreshes one profile. Deliberately thin: the logic lives in the handler.
 * Retries, backoff and account isolation are added in step 5.
 */
class RefreshProfileJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Matches the scheduler's stale-claim window. */
    public int $uniqueFor = 3600;

    public function __construct(public readonly int $profileId)
    {
        $this->onQueue('refresh');
    }

    public function uniqueId(): string
    {
        return (string) $this->profileId;
    }

    public function handle(RefreshHandler $handler): void
    {
        $profile = Profile::query()->find($this->profileId);

        if ($profile === null) {
            return;
        }

        $handler->refresh($profile, RefreshContext::forProfile(
            $profile,
            jobUuid: $this->job?->uuid(),
            attempt: $this->attempts(),
            handler: (string) config('refresh.handler'),
        ));
    }
}
