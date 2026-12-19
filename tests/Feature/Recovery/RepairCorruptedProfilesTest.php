<?php

namespace Tests\Feature\Recovery;

use App\Data\RefreshContext;
use App\Enums\RefreshOutcome;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Recovery\RepairCorruptedProfiles;
use App\Refresh\RefreshProfile;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    private function attempt(Profile $profile, string $handler, RefreshOutcome $outcome, ?int $likes, ?int $revision, CarbonImmutable $at): void
    {
        RefreshAttempt::query()->forceCreate([
            'profile_id' => $profile->id, 'account_id' => $profile->account_id, 'attempt_no' => 1,
            'handler' => $handler, 'outcome' => $outcome, 'likes' => $likes, 'revision' => $revision,
            'duration_ms' => 5, 'created_at' => $at,
        ]);
    }

    /** The incident: 120000 at rev 10 was good, then legacy stored 0 at rev 11 and called it success. */
    private function zeroedByLegacy(string $username = 'madison420ivy'): Profile
    {
        $profile = Profile::factory()->lastValid()->create(['username' => $username]);
        $this->attempt($profile, 'legacy', RefreshOutcome::Success, 120000, 10, $this->incident->subDay());
        $this->attempt($profile, 'legacy', RefreshOutcome::Success, 0, 11, $this->incident->addMinutes(5));
        $profile->update(['likes' => 0, 'revision' => 11, 'next_refresh_at' => now()->addHours(72)]);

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
        $profile = $this->zeroedByLegacy();
        $this->fakeUpstream('madison420ivy', ['new_format']);

        $this->refresh($profile);

        $this->assertSame(0, $profile->fresh()->likes);
        $this->assertSame(RefreshOutcome::Duplicate, RefreshAttempt::query()->latest('id')->first()->outcome);
    }

    #[Test]
    public function repair_restores_the_last_valid_state_and_makes_the_profile_due(): void
    {
        $profile = $this->zeroedByLegacy();

        $result = $this->repair();

        $profile = $profile->fresh();
        $this->assertSame(1, $result->damaged);
        $this->assertSame(1, $result->restored);
        $this->assertSame(120000, $profile->likes);
        $this->assertSame(10, $profile->revision);
        $this->assertNull($profile->next_refresh_at, 'due now, not in 72h');
    }

    #[Test]
    public function after_repair_the_fixed_handler_applies_the_current_revision(): void
    {
        $profile = $this->zeroedByLegacy();
        $this->fakeUpstream('madison420ivy', ['new_format']);

        $this->repair();
        $this->refresh($profile);

        $profile = $profile->fresh();
        $this->assertSame(121000, $profile->likes);
        $this->assertSame(11, $profile->revision);
        $this->assertSame(RefreshOutcome::Success, RefreshAttempt::query()->latest('id')->first()->outcome);
    }

    #[Test]
    public function a_profile_with_no_good_history_is_reset_so_any_revision_applies(): void
    {
        $profile = Profile::factory()->lastValid()->create();
        $this->attempt($profile, 'legacy', RefreshOutcome::Success, 0, null, $this->incident->addMinute());
        $profile->update(['likes' => 0, 'revision' => null, 'name' => null]); // wiped by a 500
        $this->fakeUpstream('madison420ivy', ['new_format']);

        $result = $this->repair();
        $this->refresh($profile);

        $this->assertSame(1, $result->resetForRefetch);
        $this->assertSame(121000, $profile->fresh()->likes);
    }

    #[Test]
    public function a_dry_run_changes_nothing(): void
    {
        $profile = $this->zeroedByLegacy();

        $result = $this->repair(apply: false);

        $this->assertSame(1, $result->damaged);
        $this->assertSame(0, $profile->fresh()->likes);
        $this->assertNotNull($profile->fresh()->next_refresh_at);
    }

    #[Test]
    public function genuine_zeros_and_already_healed_profiles_are_left_alone(): void
    {
        // A real explicit 0, validated by the fixed handler.
        $real = Profile::factory()->create(['username' => 'realzero', 'likes' => 0, 'revision' => 4]);
        $this->attempt($real, 'fixed', RefreshOutcome::Success, 0, 4, $this->incident->addMinute());
        // Zeroed by legacy, but a newer revision has since been stored.
        $healed = $this->zeroedByLegacy('healed');
        $healed->update(['likes' => 130000, 'revision' => 12]);
        // Zeroed before the incident window.
        $old = Profile::factory()->create(['username' => 'older', 'likes' => 0, 'revision' => 3]);
        $this->attempt($old, 'legacy', RefreshOutcome::Success, 0, 3, $this->incident->subDays(2));

        $result = $this->repair();

        $this->assertSame(0, $result->damaged);
        $this->assertSame(0, $real->fresh()->likes);
        $this->assertSame(130000, $healed->fresh()->likes);
    }

    #[Test]
    public function the_command_is_a_dry_run_unless_told_to_apply(): void
    {
        $profile = $this->zeroedByLegacy();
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
