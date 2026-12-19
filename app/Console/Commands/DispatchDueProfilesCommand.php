<?php

namespace App\Console\Commands;

use App\Scheduling\DispatchDueProfiles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profiles:dispatch-due')]
#[Description('Claim due profiles and queue one refresh job each')]
class DispatchDueProfilesCommand extends Command
{
    public function handle(DispatchDueProfiles $dispatch): int
    {
        $count = $dispatch();
        $this->info("Dispatched {$count} profile refreshes.");

        return self::SUCCESS;
    }
}
