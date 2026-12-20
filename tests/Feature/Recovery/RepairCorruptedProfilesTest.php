<?php

namespace Tests\Feature\Recovery;

use App\Data\RefreshContext;
use App\Enums\RefreshOutcome;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Recovery\RepairCorruptedProfiles;
use App\Refresh\RefreshProfile;
use App\Scheduling\DispatchDueProfiles;
use Carbon\CarbonImmutable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesTestRedis;
use Tests\TestCase;

class RepairCorruptedProfilesTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestRedis;

    private CarbonImmutable $incident;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfMinute());
        $this->incident = now()->toImmutable()->subHour();
    }

    private function attempt(Profile $profile, string $handler, RefreshOutcome $outcome, ?int $likes, ?int $revision, CarbonImmutable $at, int $status = 200): void
    {
        RefreshAttempt::query()->forceCreate([
            'profile_id' => $profile->id, 'account_id' => $profile->account_id, 'attempt_no' => 1,
            'handler' => $handler, 'outcome' => $outcome, 'likes' => $likes, 'revision' => $revision,
            'http_status' => $status, 'duration_ms' => 5, 'created_at' => $at,
        ]);
    }

    /**
     * Legacy stored likes 0 at revision 11 from an HTTP 200 and called it success.
     * From the database alone this can't be told apart from a real zero.
     */
    private function zeroFrom200(string $username = 'madison420ivy'): Profile
    {
        $profile = Profile::factory()->lastValid()->create(['username' => $username]);
        $this->attempt($profile, 'legacy', RefreshOutcome::Success, 120000, 10, $this->incident->subDay());
        $this->attempt($profile, 'legacy', RefreshOutcome::Success, 0, 11, $this->incident->addMinutes(5));
        $profile->update(['likes' => 0, 'revision' => 11, 'next_refresh_at' => now()->addHours(72)]);

        return $profile->fresh();
    }

    /** Legacy recorded an error response (here a 500 with an empty body) as success and wiped the row. */
    private function wipedByError(int $status = 500, bool $withHistory = true, string $username = 'madison420ivy'): Profile
    {
        $profile = Profile::factory()->lastValid()->create(['username' => $username]);
        if ($withHistory) {
            $this->attempt($profile, 'legacy', RefreshOutcome::Success, 120000, 10, $this->incident->subDay());
        }
        $this->attempt($profile, 'legacy', RefreshOutcome::Success, 0, null, $this->incident->addMinute(), $status);
        $profile->update(['likes' => 0, 'revision' => null, 'name' => null, 'next_refresh_at' => now()->addHours(72)]);

        return $profile->fresh();
    }

    private function refresh(Profile $profile): void
    {
        $this->app->make(RefreshProfile::class)->refresh($profile->fresh(), RefreshContext::forProfile($profile->fresh(), 'job-'.uniqid(), 1, 'fixed'));
    }

    private function repair(bool $apply = true)
    {
        return $this->app->make(RepairCorruptedProfiles::class)($this->incident, $apply);
    }

    #[Test]
    public function without_repair_the_fixed_handler_cannot_heal_a_zeroed_profile(): void
    {
        // Characterization: legacy stored revision 11 with likes 0, so revision 11
        // fetched correctly is a duplicate. The zero stays until upstream publishes 12.
        $profile = $this->zeroFrom200();
        $this->fakeUpstream('madison420ivy', ['new_format']);

        $this->refresh($profile);

        $this->assertSame(0, $profile->fresh()->likes);
        $this->assertSame(RefreshOutcome::Duplicate, RefreshAttempt::query()->latest('id')->first()->outcome);
    }

    #[Test]
    public function a_zero_from_a_200_is_not_overwritten_but_queued_for_a_validated_refetch(): void
    {
        $profile = $this->zeroFrom200();

        $result = $this->repair();

        $profile = $profile->fresh();
        $this->assertSame(1, $result->revalidate);
        $this->assertSame(0, $result->restored);
        $this->assertSame(0, $profile->likes, 'no older value is put back: the zero may be real');
        $this->assertSame(10, $profile->revision, 'watermark lowered by one so revision 11 can be fetched again');
        $this->assertNull($profile->next_refresh_at, 'due now');
    }

    #[Test]
    public function the_refetch_then_stores_what_upstream_really_says(): void
    {
        $profile = $this->zeroFrom200();
        $this->fakeUpstream('madison420ivy', ['new_format']);

        $this->repair();
        $this->refresh($profile);

        $this->assertSame(121000, $profile->fresh()->likes);
        $this->assertSame(11, $profile->fresh()->revision);
        $this->assertSame(RefreshOutcome::Success, RefreshAttempt::query()->latest('id')->first()->outcome);
    }

    #[Test]
    public function a_legitimate_zero_written_by_the_legacy_handler_stays_zero(): void
    {
        // Old format, explicit "likes": 0: legacy read it correctly.
        $legitZero = json_encode(['username' => 'madison420ivy', 'likes' => 0, 'revision' => 11]);
        $profile = $this->zeroFrom200();
        $this->fakeUpstream('madison420ivy', [[200, $legitZero]]);

        $this->repair();
        $this->assertSame(0, $profile->fresh()->likes, 'repair alone never puts the older 120000 back');
        $this->refresh($profile);

        $profile = $profile->fresh();
        $this->assertSame(0, $profile->likes, 'and the validated refetch keeps it');
        $this->assertSame(11, $profile->revision);
        $this->assertSame(RefreshOutcome::Success, RefreshAttempt::query()->latest('id')->first()->outcome, 'validated by the fixed handler');
    }

    #[Test]
    public function an_error_response_recorded_as_success_is_restored_from_history(): void
    {
        // A 500 carries no data, so the zero is certainly damage.
        $profile = $this->wipedByError();

        $result = $this->repair();

        $profile = $profile->fresh();
        $this->assertSame(1, $result->restored);
        $this->assertSame(120000, $profile->likes);
        $this->assertSame(10, $profile->revision);
        $this->assertNull($profile->next_refresh_at);
    }

    #[Test]
    public function a_validated_zero_is_the_state_restored_not_an_older_nonzero(): void
    {
        // 120000/rev10, then the fixed handler validated 0/rev11, then a legacy 500 wiped the row.
        $profile = Profile::factory()->lastValid()->create();
        $this->attempt($profile, 'legacy', RefreshOutcome::Success, 120000, 10, $this->incident->subDay());
        $this->attempt($profile, 'fixed', RefreshOutcome::Success, 0, 11, $this->incident->subHour());
        $this->attempt($profile, 'legacy', RefreshOutcome::Success, 0, null, $this->incident->addMinute(), 500);
        $profile->update(['likes' => 0, 'revision' => null]);

        $result = $this->repair();

        $profile = $profile->fresh();
        $this->assertSame(1, $result->restored);
        $this->assertSame(0, $profile->likes);
        $this->assertSame(11, $profile->revision);
    }

    #[Test]
    public function an_ambiguous_legacy_zero_is_not_evidence_of_a_valid_state(): void
    {
        // A legacy 200 zero can't be told apart from the bug, so the restore skips past it to rev 10;
        // the fixed handler can then fetch rev 11 again and validate it.
        $profile = Profile::factory()->lastValid()->create();
        $this->attempt($profile, 'legacy', RefreshOutcome::Success, 120000, 10, $this->incident->subDay());
        $this->attempt($profile, 'legacy', RefreshOutcome::Success, 0, 11, $this->incident->addMinutes(1));
        $this->attempt($profile, 'legacy', RefreshOutcome::Success, 0, null, $this->incident->addMinutes(2), 500);
        $profile->update(['likes' => 0, 'revision' => null]);

        $this->repair();

        $profile = $profile->fresh();
        $this->assertSame(120000, $profile->likes);
        $this->assertSame(10, $profile->revision);
    }

    #[Test]
    public function a_state_validated_between_two_wipes_is_the_one_restored(): void
    {
        // 120000/rev10, wiped, re-validated by the fixed handler at 125000/rev12, wiped again.
        $profile = Profile::factory()->lastValid()->create();
        $this->attempt($profile, 'legacy', RefreshOutcome::Success, 120000, 10, $this->incident->subDay());
        $this->attempt($profile, 'legacy', RefreshOutcome::Success, 0, null, $this->incident->addMinutes(1), 500);
        $this->attempt($profile, 'fixed', RefreshOutcome::Success, 125000, 12, $this->incident->addMinutes(2));
        $this->attempt($profile, 'legacy', RefreshOutcome::Success, 0, null, $this->incident->addMinutes(3), 429);
        $profile->update(['likes' => 0, 'revision' => null]);

        $this->repair();

        $profile = $profile->fresh();
        $this->assertSame(125000, $profile->likes);
        $this->assertSame(12, $profile->revision);
    }

    #[Test]
    public function an_error_response_with_no_history_is_reset_so_any_revision_applies(): void
    {
        $profile = $this->wipedByError(status: 429, withHistory: false);
        $this->fakeUpstream('madison420ivy', ['new_format']);

        $result = $this->repair();
        $this->refresh($profile);

        $this->assertSame(1, $result->resetForRefetch);
        $this->assertSame(121000, $profile->fresh()->likes);
    }

    #[Test]
    public function an_abandoned_claim_is_cleared_so_the_next_dispatch_refetches(): void
    {
        Queue::fake();
        $profile = $this->zeroFrom200();
        $profile->update(['refresh_pending_since' => now()->subMinutes(10)]); // worker died; no job holds the lock

        $result = $this->repair();

        $this->assertSame(1, $result->claimsCleared);
        $this->assertNull($profile->fresh()->refresh_pending_since);
        $this->assertSame(1, $this->app->make(DispatchDueProfiles::class)());
    }

    #[Test]
    public function a_claim_held_by_a_live_job_is_left_alone(): void
    {
        $profile = $this->zeroFrom200();
        $profile->update(['refresh_pending_since' => now()->subMinute()]);
        $lock = Cache::lock(UniqueLock::getKey(new RefreshProfileJob($profile->id, $profile->account_id)), 3600);
        $this->assertTrue($lock->get(), 'a queued or running job holds this');

        $result = $this->repair();

        $this->assertSame(0, $result->claimsCleared);
        $this->assertNotNull($profile->fresh()->refresh_pending_since, 'that job will refetch it and clear the claim');
        $lock->release();
    }

    #[Test]
    public function a_dry_run_changes_nothing(): void
    {
        $profile = $this->zeroFrom200();
        $wiped = $this->wipedByError(username: 'wiped');

        $result = $this->repair(apply: false);

        $this->assertSame(2, $result->damaged);
        $this->assertSame(0, $profile->fresh()->likes);
        $this->assertSame(11, $profile->fresh()->revision);
        $this->assertSame(0, $wiped->fresh()->likes);
        $this->assertNotNull($profile->fresh()->next_refresh_at);
    }

    #[Test]
    public function fixed_handler_zeros_and_profiles_changed_since_are_left_alone(): void
    {
        // A real explicit 0, validated by the fixed handler.
        $real = Profile::factory()->create(['username' => 'realzero', 'likes' => 0, 'revision' => 4]);
        $this->attempt($real, 'fixed', RefreshOutcome::Success, 0, 4, $this->incident->addMinute());
        // Zeroed by legacy, but a newer revision has since been stored.
        $healed = $this->zeroFrom200('healed');
        $healed->update(['likes' => 130000, 'revision' => 12]);
        // Zeroed before the incident window.
        $old = Profile::factory()->create(['username' => 'older', 'likes' => 0, 'revision' => 3]);
        $this->attempt($old, 'legacy', RefreshOutcome::Success, 0, 3, $this->incident->subDays(2));

        $result = $this->repair();

        $this->assertSame(0, $result->damaged);
        $this->assertSame(4, $real->fresh()->revision);
        $this->assertSame(130000, $healed->fresh()->likes);
        $this->assertSame(3, $old->fresh()->revision);
    }

    #[Test]
    public function the_command_is_a_dry_run_unless_told_to_apply(): void
    {
        $profile = $this->wipedByError();
        $since = $this->incident->toIso8601String();

        $this->artisan('profiles:repair', ['--since' => $since])
            ->expectsOutputToContain('1 profile')
            ->expectsOutputToContain('dry run')
            ->assertSuccessful();
        $this->assertSame(0, $profile->fresh()->likes);

        $this->artisan('profiles:repair', ['--since' => $since, '--apply' => true])->assertSuccessful();
        $this->assertSame(120000, $profile->fresh()->likes);
    }
}
