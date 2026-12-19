<?php

namespace App\Data;

use App\Models\WorkloadRun;

final readonly class WorkloadReport
{
    /** @param  array<string, AccountWorkloadReport>  $accounts  keyed by account name */
    public function __construct(
        public WorkloadRun $run,
        public array $accounts,
        public int $samples,
        public int $maxWaiting,
        public ?int $maxOldestWaitingAgeMs,
        public int $duplicateProfiles,
        public int $profilesAtLastValidState,
    ) {}

    public function toText(): string
    {
        $lines = [
            "Workload run {$this->run->id} (mode: {$this->run->mode})",
            'started '.$this->run->started_at?->toDateTimeString('millisecond')
                .($this->run->finished_at ? ', finished '.$this->run->finished_at->toDateTimeString('millisecond') : ', not finished'),
            'settings: '.json_encode($this->run->settings),
            '',
        ];

        foreach ($this->accounts as $name => $a) {
            $lines[] = $name;
            $lines[] = sprintf('  profiles                         %d', $a->profiles);
            $lines[] = sprintf('  successes claimed by handler     %d', $a->claimedSuccesses);
            $lines[] = sprintf('  successes verified in database   %d', $a->verifiedSuccesses);
            $lines[] = sprintf('  profiles zeroed (likes = 0)      %d', $a->zeroedProfiles);
            $lines[] = sprintf('  upstream attempts                %d', $a->upstreamAttempts);
            $lines[] = sprintf('  attempts per verified success    %s', $this->number($a->attemptsPerVerifiedSuccess, 2));
            $lines[] = sprintf('  deferrals (no upstream call)     %d', $a->deferrals);
            $lines[] = sprintf('  first / last verified success    %s s / %s s', $this->number($a->firstVerifiedSuccessSeconds, 1), $this->number($a->lastVerifiedSuccessSeconds, 1));
            $lines[] = sprintf('  max oldest waiting job age       %s', $this->seconds($a->maxOldestWaitingAgeMs));
            $lines[] = sprintf('  peak worker memory               %s', $a->peakMemoryKb === null ? '-' : round($a->peakMemoryKb / 1024, 1).' MB');
            $lines[] = '  outcomes                         '.($a->outcomes === [] ? '-' : implode(', ', array_map(
                fn (string $k, int $v) => "{$k}={$v}", array_keys($a->outcomes), $a->outcomes,
            )));
            $lines[] = '';
        }

        $lines[] = 'queue';
        $lines[] = sprintf('  samples                          %d', $this->samples);
        $lines[] = sprintf('  max waiting jobs                 %d', $this->maxWaiting);
        $lines[] = sprintf('  max oldest waiting job age       %s (any account)', $this->seconds($this->maxOldestWaitingAgeMs));
        $lines[] = '';
        $lines[] = 'data';
        $lines[] = sprintf('  duplicate profiles               %d', $this->duplicateProfiles);
        $lines[] = sprintf('  still at last valid state        %d (120000 likes, rev 10)', $this->profilesAtLastValidState);

        return implode(PHP_EOL, $lines).PHP_EOL;
    }

    private function seconds(?int $ms): string
    {
        return $ms === null ? '-' : number_format($ms / 1000, 1).' s';
    }

    private function number(?float $value, int $decimals): string
    {
        return $value === null ? '-' : number_format($value, $decimals);
    }
}
