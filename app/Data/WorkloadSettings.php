<?php

namespace App\Data;

/**
 * One repeatable workload: a busy account whose upstream rate-limits for a
 * window, and a healthy account that always gets valid responses. Every
 * profile starts at the brief's last valid state; a verified refresh stores
 * the new-format values.
 */
final readonly class WorkloadSettings
{
    public const int LAST_VALID_LIKES = 120000;

    public const int LAST_VALID_REVISION = 10;

    public const int EXPECTED_LIKES = 121000;

    public const int EXPECTED_REVISION = 11;

    public function __construct(
        public string $mode,
        public int $busyProfiles = 30,
        public int $healthyProfiles = 15,
        public int $rateLimitSeconds = 10,
        public int $busyConcurrency = 2,
        public int $healthyConcurrency = 2,
        // Fairness case: every busy-account response takes this long (0 = fast).
        public int $busyDelayMs = 0,
    ) {}

    /** @return array<string, int|string> */
    public function toArray(): array
    {
        return [
            'mode' => $this->mode,
            'busy_profiles' => $this->busyProfiles,
            'healthy_profiles' => $this->healthyProfiles,
            'rate_limit_seconds' => $this->rateLimitSeconds,
            'busy_concurrency' => $this->busyConcurrency,
            'healthy_concurrency' => $this->healthyConcurrency,
            'busy_delay_ms' => $this->busyDelayMs,
        ];
    }
}
