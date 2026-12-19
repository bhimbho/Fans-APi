<?php

namespace App\Data;

use App\Enums\RefreshOutcome;

/** What a conditional profile write did. */
final readonly class WriteResult
{
    public const string APPLIED = 'applied';

    public const string DUPLICATE = 'duplicate';

    public const string STALE_REVISION = 'stale_revision';

    public function __construct(
        public string $outcome,
        public int $storedRevision,
    ) {}

    public function refreshOutcome(): RefreshOutcome
    {
        return match ($this->outcome) {
            self::APPLIED => RefreshOutcome::Success,
            self::DUPLICATE => RefreshOutcome::Duplicate,
            self::STALE_REVISION => RefreshOutcome::StaleRevision,
        };
    }
}
