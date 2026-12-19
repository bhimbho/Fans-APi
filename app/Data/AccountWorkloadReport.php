<?php

namespace App\Data;

/**
 * One account's results for a workload run.
 *
 * "Claimed" successes are attempts the handler recorded as success. "Verified"
 * successes are profiles whose stored data really is the expected new state
 * (121000 likes at revision 11). The legacy handler claims success for
 * responses it zeroed, so the two numbers differ there.
 */
final readonly class AccountWorkloadReport
{
    /** @param  array<string, int>  $outcomes  attempt count per outcome */
    public function __construct(
        public string $account,
        public int $profiles,
        public int $claimedSuccesses,
        public int $verifiedSuccesses,
        public int $upstreamAttempts,
        public ?float $attemptsPerVerifiedSuccess,
        public int $zeroedProfiles,
        public int $deferrals,
        public array $outcomes,
        public ?int $peakMemoryKb,
        public ?float $firstVerifiedSuccessSeconds,
        public ?float $lastVerifiedSuccessSeconds,
        public ?int $maxOldestWaitingAgeMs = null,
    ) {}
}
