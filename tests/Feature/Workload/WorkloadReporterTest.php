<?php

namespace Tests\Feature\Workload;

use App\Data\WorkloadSettings;
use App\Enums\RefreshOutcome;
use App\Models\Account;
use App\Models\Profile;
use App\Models\QueueSample;
use App\Models\RefreshAttempt;
use App\Models\WorkloadRun;
use App\Queue\AccountThrottle;
use App\Workload\PrepareWorkload;
use App\Workload\WorkloadReporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesTestRedis;
use Tests\TestCase;

class WorkloadReporterTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestRedis;

    private WorkloadRun $run;

    private Account $busy;

    private Account $healthy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfMinute());
        $this->run = $this->app->make(PrepareWorkload::class)(new WorkloadSettings('fixed', busyProfiles: 2, healthyProfiles: 2, rateLimitSeconds: 10));
        $this->busy = Account::query()->where('name', 'workload-busy')->sole();
        $this->healthy = Account::query()->where('name', 'workload-healthy')->sole();
    }

    private function attempt(Profile $profile, RefreshOutcome $outcome, int $secondsIntoRun, ?int $likes = null, int $memoryKb = 2048): void
    {
        // forceCreate: created_at is not fillable, and the run timing depends on it.
        RefreshAttempt::query()->forceCreate([
            'profile_id' => $profile->id, 'account_id' => $profile->account_id, 'attempt_no' => 1,
            'handler' => 'fixed', 'outcome' => $outcome, 'duration_ms' => 4, 'likes' => $likes,
            'peak_memory_kb' => $memoryKb, 'created_at' => $this->run->started_at->addSeconds($secondsIntoRun),
        ]);
    }

    #[Test]
    public function it_separates_claimed_from_verified_successes_per_account(): void
    {
        [$b1, $b2] = $this->busy->profiles()->orderBy('id')->get()->all();
        [$h1, $h2] = $this->healthy->profiles()->orderBy('id')->get()->all();

        // Busy: two 429s then a real success for b1; b2 "succeeded" but stored 0 likes.
        $this->attempt($b1, RefreshOutcome::RateLimited, 1);
        $this->attempt($b1, RefreshOutcome::RateLimited, 6);
        $this->attempt($b1, RefreshOutcome::Success, 12, 121000, 4096);
        $b1->update(['likes' => 121000, 'revision' => 11]);
        $this->attempt($b2, RefreshOutcome::Success, 3, 0);
        $b2->update(['likes' => 0, 'revision' => 11]);

        // Healthy: both verified quickly.
        $this->attempt($h1, RefreshOutcome::Success, 1, 121000);
        $this->attempt($h2, RefreshOutcome::Success, 2, 121000);
        $h1->update(['likes' => 121000, 'revision' => 11]);
        $h2->update(['likes' => 121000, 'revision' => 11]);

        $this->app->make(AccountThrottle::class)->recordDeferral($this->busy->id);
        $this->app->make(AccountThrottle::class)->recordDeferral($this->busy->id);

        $report = $this->app->make(WorkloadReporter::class)->build($this->run);
        $busy = $report->accounts['workload-busy'];
        $healthy = $report->accounts['workload-healthy'];

        $this->assertSame(2, $busy->profiles);
        $this->assertSame(2, $busy->claimedSuccesses);
        $this->assertSame(1, $busy->verifiedSuccesses);
        $this->assertSame(4, $busy->upstreamAttempts);
        $this->assertSame(4.0, $busy->attemptsPerVerifiedSuccess);
        $this->assertSame(1, $busy->zeroedProfiles);
        $this->assertSame(2, $busy->deferrals);
        $this->assertSame(['rate_limited' => 2, 'success' => 2], $busy->outcomes);
        $this->assertSame(4096, $busy->peakMemoryKb);
        $this->assertSame(12.0, $busy->lastVerifiedSuccessSeconds);

        $this->assertSame(2, $healthy->verifiedSuccesses);
        $this->assertSame(1.0, $healthy->attemptsPerVerifiedSuccess);
        $this->assertSame(1.0, $healthy->firstVerifiedSuccessSeconds);
        $this->assertSame(2.0, $healthy->lastVerifiedSuccessSeconds);
    }

    #[Test]
    public function no_verified_success_gives_no_ratio_instead_of_dividing_by_zero(): void
    {
        $this->attempt($this->busy->profiles()->first(), RefreshOutcome::RateLimited, 1);

        $busy = $this->app->make(WorkloadReporter::class)->build($this->run)->accounts['workload-busy'];

        $this->assertNull($busy->attemptsPerVerifiedSuccess);
        $this->assertNull($busy->firstVerifiedSuccessSeconds);
    }

    #[Test]
    public function it_reports_the_oldest_waiting_job_age_from_the_samples(): void
    {
        $b = $this->busy->id;
        $h = $this->healthy->id;
        foreach ([[1, 500, [$b => 500]], [2, 7_200, [$b => 7_200, $h => 900]], [3, 3_100, [$h => 3_100]], [4, null, []]] as [$second, $age, $byAccount]) {
            QueueSample::query()->create([
                'run_id' => $this->run->id, 'sampled_at' => $this->run->started_at->addSeconds($second),
                'waiting' => $age === null ? 0 : 3, 'delayed_due' => 0, 'delayed_total' => 0, 'reserved' => 0,
                'oldest_waiting_age_ms' => $age, 'oldest_waiting_age_ms_by_account' => $byAccount,
            ]);
        }

        $report = $this->app->make(WorkloadReporter::class)->build($this->run);

        $this->assertSame(7_200, $report->maxOldestWaitingAgeMs);
        $this->assertSame(7_200, $report->accounts['workload-busy']->maxOldestWaitingAgeMs);
        $this->assertSame(3_100, $report->accounts['workload-healthy']->maxOldestWaitingAgeMs);
        $this->assertSame(4, $report->samples);
        $this->assertSame(3, $report->maxWaiting);
    }

    #[Test]
    public function it_checks_the_stored_data_for_the_whole_run(): void
    {
        $report = $this->app->make(WorkloadReporter::class)->build($this->run);

        $this->assertSame(0, $report->duplicateProfiles);
        $this->assertSame(4, $report->profilesAtLastValidState, 'nothing refreshed yet: all still 120000/rev 10');
    }

    #[Test]
    public function the_report_renders_as_text_with_both_success_counts(): void
    {
        $text = $this->app->make(WorkloadReporter::class)->build($this->run)->toText();

        $this->assertStringContainsString('workload-busy', $text);
        $this->assertStringContainsString('verified', $text);
        $this->assertStringContainsString('claimed', $text);
        $this->assertStringContainsString('oldest waiting job', $text);
    }

    #[Test]
    public function a_finished_run_keeps_its_own_report_after_the_next_run_replaces_the_accounts(): void
    {
        $b1 = $this->busy->profiles()->orderBy('id')->first();
        $this->attempt($b1, RefreshOutcome::Success, 3, 121000);
        $b1->update(['likes' => 121000, 'revision' => 11]);
        $this->app->make(WorkloadReporter::class)->finish($this->run);

        $runB = $this->app->make(PrepareWorkload::class)(new WorkloadSettings('legacy', busyProfiles: 5, healthyProfiles: 1));

        $this->artisan('workload:report', ['run' => $this->run->id])
            ->expectsOutputToContain($this->run->id)
            ->expectsOutputToContain('successes verified in database   1')
            ->expectsOutputToContain('profiles                         2')
            ->assertSuccessful();
        $this->artisan('workload:report')
            ->expectsOutputToContain($runB->id)
            ->expectsOutputToContain('profiles                         5')
            ->assertSuccessful();
    }

    #[Test]
    public function an_unfinished_run_that_was_replaced_has_no_report_rather_than_a_wrong_one(): void
    {
        $this->app->make(PrepareWorkload::class)(new WorkloadSettings('fixed', busyProfiles: 1, healthyProfiles: 1));

        $this->artisan('workload:report', ['run' => $this->run->id])
            ->expectsOutputToContain('replaced')
            ->assertFailed();
    }
}
