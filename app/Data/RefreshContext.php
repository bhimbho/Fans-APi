<?php

namespace App\Data;

use App\Models\Profile;

/**
 * Identifies one refresh attempt for logs and attempt rows. Holds IDs only,
 * never credentials.
 */
final readonly class RefreshContext
{
    public function __construct(
        public int $accountId,
        public int $profileId,
        public string $username,
        public ?string $jobUuid,
        public int $attempt,
        public string $handler,
    ) {}

    public static function forProfile(Profile $profile, ?string $jobUuid, int $attempt, string $handler): self
    {
        return new self(
            accountId: $profile->account_id,
            profileId: $profile->id,
            username: $profile->username,
            jobUuid: $jobUuid,
            attempt: $attempt,
            handler: $handler,
        );
    }

    /** @return array<string, int|string|null> */
    public function toArray(): array
    {
        return [
            'account_id' => $this->accountId,
            'profile_id' => $this->profileId,
            'username' => $this->username,
            'job_uuid' => $this->jobUuid,
            'attempt' => $this->attempt,
            'handler' => $this->handler,
        ];
    }
}
