<?php

namespace App\Data;

/**
 * The refresh queue at one moment.
 *
 * "Waiting" means ready to run now: in the queue list, or released with a
 * delay that has already passed. The oldest waiting age is measured from the
 * job's first dispatch (Horizon's pushedAt), which a release keeps.
 */
final readonly class QueueSnapshot
{
    public function __construct(
        public int $waiting,
        public int $delayedDue,
        public int $delayedTotal,
        public int $reserved,
        public ?int $oldestWaitingAgeMs,
        /** @var array<int, int> account id => age of that account's oldest waiting job */
        public array $oldestWaitingAgeMsByAccount = [],
    ) {}

    public function isDrained(): bool
    {
        return $this->waiting === 0 && $this->delayedTotal === 0 && $this->reserved === 0;
    }
}
