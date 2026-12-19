<?php

namespace App\Console\Commands;

use App\Models\WorkloadRun;
use App\Workload\WorkloadReporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('workload:report {run? : run id; defaults to the latest run}')]
#[Description('Print the metrics for a workload run')]
class WorkloadReportCommand extends Command
{
    public function handle(WorkloadReporter $reporter): int
    {
        $run = $this->argument('run')
            ? WorkloadRun::query()->find($this->argument('run'))
            : WorkloadRun::query()->latest('started_at')->latest('id')->first();

        if ($run === null) {
            $this->error('No workload run found. Start one with: php artisan workload:run');

            return self::FAILURE;
        }

        $text = $reporter->reportFor($run);

        if ($text === null) {
            $this->error("Run {$run->id} never finished and its accounts were replaced by a later run, so it has no report.");

            return self::FAILURE;
        }

        $this->line($text);

        return self::SUCCESS;
    }
}
