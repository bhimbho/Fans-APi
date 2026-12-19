<?php

namespace App\Console\Commands;

use App\Recovery\RepairCorruptedProfiles;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profiles:repair
    {--since= : start of the incident window (any date PHP can parse)}
    {--apply : write the changes; without it this is a dry run}')]
#[Description('Restore profiles zeroed by the legacy handler and make them due for re-fetch')]
class RepairProfilesCommand extends Command
{
    public function handle(RepairCorruptedProfiles $repair): int
    {
        if (! $this->option('since')) {
            $this->error('--since is required: the start of the incident window.');

            return self::FAILURE;
        }

        $since = CarbonImmutable::parse((string) $this->option('since'));
        $result = $repair($since, (bool) $this->option('apply'));

        $this->line(sprintf(
            '%d profile(s) zeroed by the legacy handler since %s:',
            $result->damaged, $since->toIso8601String(),
        ));
        $this->line(sprintf('  %d from error responses, restored from attempt history', $result->restored));
        $this->line(sprintf('  %d from error responses with no history, revision cleared', $result->resetForRefetch));
        $this->line(sprintf('  %d zeros from HTTP 200 (may be real): data kept, one validated re-fetch allowed', $result->revalidate));
        $this->line(sprintf('  %d abandoned pending claims cleared', $result->claimsCleared));
        $this->line($result->applied
            ? 'Applied. They are due now: the next profiles:dispatch-due re-fetches them.'
            : 'This was a dry run; nothing changed. Re-run with --apply.');

        return self::SUCCESS;
    }
}
