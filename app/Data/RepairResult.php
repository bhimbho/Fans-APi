<?php

namespace App\Data;

/**
 * damaged = restored + resetForRefetch + revalidate.
 *
 *  - restored:        error response recorded as success; last valid values put back
 *  - resetForRefetch: error response recorded as success; no history, revision cleared
 *  - revalidate:      a 200 with likes 0 (may be real); data untouched, re-fetch allowed
 *  - claimsCleared:   abandoned pending claims (no job holds the profile's lock) cleared
 */
final readonly class RepairResult
{
    public function __construct(
        public bool $applied,
        public int $damaged,
        public int $restored,
        public int $resetForRefetch,
        public int $revalidate,
        public int $claimsCleared,
    ) {}
}
