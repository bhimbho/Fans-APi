<?php

namespace App\Console\Commands;

use App\Data\WorkloadSettings;
use App\Models\Account;
use App\Scheduling\DispatchDueProfiles;
use App\Workload\PrepareWorkload;
use App\Workload\QueueSampler;
use App\Workload\WorkloadReporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Sleep;

#[Signature('workload:run
    {--mode=fixed : legacy or fixed; must match the handler the Horizon workers run}
    {--busy=30 : profiles on the rate-limited account}
    {--healthy=15 : profiles on the healthy account}
    {--rate-limit-seconds=10 : how long the busy account gets 429s (0 = none)}
    {--busy-delay-ms=0 : make every busy-account response this slow (fairness case)}
    {--timeout=300 : stop sampling after this many seconds}
    {--no-wait : seed and dispatch only, do not sample or report}')]
#[Description('Run the repeatable two-account workload and report before/after metrics')]
class WorkloadRunCommand extends Command
{
    /** Its own queue, so clearing it can never touch ordinary refresh work. */
    public const string QUEUE = 'refresh-workload';

    /** Consecutive empty samples before the queue counts as drained. */
    private const int DRAINED_SAMPLES = 3;

    public function handle(
        PrepareWorkload $prepare,
        DispatchDueProfiles $dispatch,
        QueueSampler $sampler,
        WorkloadReporter $reporter,
        RedisFactory $redis,
    ): int {
        if ($this->laravel->environment('production')) {
            $this->error('workload:run resets data and clears a queue: it never runs in production.');

            return self::FAILURE;
        }

        $mode = (string) $this->option('mode');
        $workers = (string) config('refresh.handler');

        if (! in_array($mode, ['legacy', 'fixed'], true)) {
            $this->error("Unknown mode [{$mode}]: use legacy or fixed.");

            return self::FAILURE;
        }

        if ((int) $this->option('busy') < 0 || (int) $this->option('healthy') < 0) {
            $this->error('--busy and --healthy must be 0 or more.');

            return self::FAILURE;
        }

        if ($mode !== $workers) {
            $this->error("The workers run the {$workers} handler. Restart the containers with REFRESH_HANDLER={$mode} first:");
            $this->line("  REFRESH_HANDLER={$mode} ./vendor/bin/sail up -d");

            return self::FAILURE;
        }

        // Start from an empty workload queue, so the oldest waiting job belongs to this run.
        $redis->connection()->del(array_map(
            fn (string $suffix) => 'queues:'.self::QUEUE.$suffix,
            ['', ':delayed', ':reserved', ':notify'],
        ));

        $run = $prepare(new WorkloadSettings(
            mode: $mode,
            busyProfiles: (int) $this->option('busy'),
            healthyProfiles: (int) $this->option('healthy'),
            rateLimitSeconds: (int) $this->option('rate-limit-seconds'),
            busyDelayMs: (int) $this->option('busy-delay-ms'),
        ));

        $count = $dispatch(
            queue: self::QUEUE,
            scope: fn ($query) => $query->whereIn('account_id', Account::query()->select('id')
                ->whereIn('name', [PrepareWorkload::BUSY, PrepareWorkload::HEALTHY])),
        );
        $this->info("Dispatched {$count} profile refreshes for run {$run->id} ({$mode}).");

        if ($this->option('no-wait')) {
            return self::SUCCESS;
        }

        $deadline = now()->addSeconds((int) $this->option('timeout'));
        $empty = 0;

        while ($empty < self::DRAINED_SAMPLES && now()->lessThan($deadline)) {
            Sleep::for(1)->second();
            $sample = $sampler->record($run->id, self::QUEUE);
            $empty = $sample->isDrained() ? $empty + 1 : 0;

            $this->line(sprintf(
                '  waiting %3d  delayed %3d (due %3d)  running %d  oldest waiting %s',
                $sample->waiting, $sample->delayedTotal, $sample->delayedDue, $sample->reserved,
                $sample->oldestWaitingAgeMs === null ? '-' : round($sample->oldestWaitingAgeMs / 1000, 1).'s',
            ));
        }

        if ($empty < self::DRAINED_SAMPLES) {
            $this->warn('Timed out before the queue drained; the report covers what finished.');
        }

        $report = $reporter->finish($run);
        $this->newLine();
        $this->line($report->toText());

        return self::SUCCESS;
    }
}
