<?php

namespace App\Workload;

use App\Data\AccountWorkloadReport;
use App\Data\WorkloadReport;
use App\Data\WorkloadSettings;
use App\Enums\RefreshOutcome;
use App\Models\Account;
use App\Models\Profile;
use App\Models\QueueSample;
use App\Models\RefreshAttempt;
use App\Models\WorkloadRun;
use App\Queue\AccountThrottle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds the before/after numbers for one workload run from what the run left
 * behind: refresh_attempts rows (one per upstream call), the profiles table
 * (what was actually stored) and the queue samples.
 */
final readonly class WorkloadReporter
{
    public function __construct(private AccountThrottle $throttle) {}

    /** Ends a run and stores its report, which can't be rebuilt once the next run starts. */
    public function finish(WorkloadRun $run): WorkloadReport
    {
        $run->update(['finished_at' => now()]);
        $report = $this->build($run->fresh());
        $run->update(['report' => $report->toText()]);

        return $report;
    }

    /**
     * The run's report: the stored one for a finished run, built live for the
     * latest run, and null for an older run that never finished (its accounts
     * and attempts belong to a later run now).
     */
    public function reportFor(WorkloadRun $run): ?string
    {
        if ($run->report !== null) {
            return $run->report;
        }

        $latest = WorkloadRun::query()->latest('started_at')->latest('id')->value('id');

        return $latest === $run->id ? $this->build($run)->toText() : null;
    }

    /** Builds from the current workload accounts: only valid for the latest run. */
    public function build(WorkloadRun $run): WorkloadReport
    {
        $samples = QueueSample::query()->where('run_id', $run->id);
        $oldestByAccount = $this->maxOldestByAccount((clone $samples)->get());
        $accounts = [];

        foreach ([PrepareWorkload::BUSY, PrepareWorkload::HEALTHY] as $name) {
            $account = Account::query()->where('name', $name)->first();

            if ($account !== null) {
                $accounts[$name] = $this->account($run, $account, $oldestByAccount[$account->id] ?? null);
            }
        }

        $workloadProfiles = Profile::query()->where('username', 'like', 'workload-%');

        return new WorkloadReport(
            run: $run,
            accounts: $accounts,
            samples: (clone $samples)->count(),
            maxWaiting: (int) (clone $samples)->max(DB::raw('waiting + delayed_due')),
            maxOldestWaitingAgeMs: ($max = (clone $samples)->max('oldest_waiting_age_ms')) === null ? null : (int) $max,
            duplicateProfiles: (clone $workloadProfiles)
                ->select(DB::raw('lower(username)'))
                ->groupBy(DB::raw('lower(username)'))
                ->havingRaw('count(*) > 1')
                ->get()
                ->count(),
            profilesAtLastValidState: (clone $workloadProfiles)
                ->where('likes', WorkloadSettings::LAST_VALID_LIKES)
                ->where('revision', WorkloadSettings::LAST_VALID_REVISION)
                ->count(),
        );
    }

    /**
     * @param  Collection<int, QueueSample>  $samples
     * @return array<int, int> account id => worst oldest-waiting age seen
     */
    private function maxOldestByAccount(Collection $samples): array
    {
        $max = [];

        foreach ($samples as $sample) {
            foreach ($sample->oldest_waiting_age_ms_by_account ?? [] as $accountId => $age) {
                $max[(int) $accountId] = max($max[(int) $accountId] ?? 0, (int) $age);
            }
        }

        return $max;
    }

    private function account(WorkloadRun $run, Account $account, ?int $maxOldestWaitingAgeMs): AccountWorkloadReport
    {
        $attempts = RefreshAttempt::query()
            ->where('account_id', $account->id)
            ->where('created_at', '>=', $run->started_at);

        // Timing of verified successes: success attempts that stored the expected likes.
        $verifiedAttempts = (clone $attempts)
            ->where('outcome', RefreshOutcome::Success)
            ->where('likes', WorkloadSettings::EXPECTED_LIKES);

        $profiles = $account->profiles();
        $verified = (clone $profiles)
            ->where('likes', WorkloadSettings::EXPECTED_LIKES)
            ->where('revision', WorkloadSettings::EXPECTED_REVISION)
            ->count();
        $upstreamAttempts = (clone $attempts)->count();

        return new AccountWorkloadReport(
            account: $account->name,
            profiles: (clone $profiles)->count(),
            claimedSuccesses: (clone $attempts)->where('outcome', RefreshOutcome::Success)->count(),
            verifiedSuccesses: $verified,
            upstreamAttempts: $upstreamAttempts,
            attemptsPerVerifiedSuccess: $verified === 0 ? null : round($upstreamAttempts / $verified, 2),
            zeroedProfiles: (clone $profiles)->where('likes', 0)->count(),
            deferrals: $this->throttle->deferrals($account->id),
            outcomes: $this->outcomes($attempts),
            peakMemoryKb: ($peak = (clone $attempts)->max('peak_memory_kb')) === null ? null : (int) $peak,
            firstVerifiedSuccessSeconds: $this->secondsSinceStart($run, (clone $verifiedAttempts)->min('created_at')),
            lastVerifiedSuccessSeconds: $this->secondsSinceStart($run, (clone $verifiedAttempts)->max('created_at')),
            maxOldestWaitingAgeMs: $maxOldestWaitingAgeMs,
        );
    }

    /**
     * @param  Builder<RefreshAttempt>  $attempts
     * @return array<string, int>
     */
    private function outcomes(Builder $attempts): array
    {
        $counts = (clone $attempts)
            ->toBase()
            ->select('outcome', DB::raw('count(*) as n'))
            ->groupBy('outcome')
            ->pluck('n', 'outcome')
            ->map(fn ($n) => (int) $n)
            ->all();
        ksort($counts);

        return $counts;
    }

    private function secondsSinceStart(WorkloadRun $run, ?string $at): ?float
    {
        if ($at === null) {
            return null;
        }

        return round($run->started_at->diffInMilliseconds(CarbonImmutable::parse($at)) / 1000, 3);
    }
}
