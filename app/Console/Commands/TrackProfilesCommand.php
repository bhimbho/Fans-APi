<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Persistence\ProfileRegistry;
use App\Scheduling\DispatchDueProfiles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profiles:track
    {username* : one or more usernames}
    {--account=default : the account (upstream identity) that refreshes them}
    {--now : queue their first refresh immediately instead of waiting for the scheduler}')]
#[Description('Start tracking profiles; the scheduler refreshes them from the configured source')]
class TrackProfilesCommand extends Command
{
    private const string USERNAME = '/^[A-Za-z0-9._-]{1,64}$/';

    public function handle(ProfileRegistry $registry, DispatchDueProfiles $dispatch): int
    {
        $usernames = array_values(array_unique(array_map('strtolower', (array) $this->argument('username'))));
        $invalid = array_filter($usernames, fn (string $u) => ! preg_match(self::USERNAME, $u));

        if ($invalid !== []) {
            $this->error('Invalid username(s): '.implode(', ', $invalid).'. Nothing was tracked.');

            return self::FAILURE;
        }

        $account = Account::query()->firstOrCreate(['name' => (string) $this->option('account')]);
        $ids = array_map(fn (string $u) => $registry->track($account, $u)->id, $usernames);
        $this->info(sprintf('Tracking %d profile(s) under account "%s".', count($ids), $account->name));

        if ($this->option('now')) {
            $queued = $dispatch(scope: fn ($query) => $query->whereKey($ids));
            $this->info("Queued {$queued} refresh(es); profiles already pending or not due yet are skipped.");
        }

        return self::SUCCESS;
    }
}
