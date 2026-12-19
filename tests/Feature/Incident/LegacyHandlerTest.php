<?php

namespace Tests\Feature\Incident;

use App\Data\RefreshContext;
use App\Enums\RefreshOutcome;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Refresh\LegacyRefreshHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Characterization tests: they record what the broken (legacy) handler
 * actually does, as the brief asks. They pass because the handler is broken.
 * The behaviour each one pins is wrong; tests/Feature/Incident/
 * RefreshRegressionTest.php states the correct behaviour.
 */
class LegacyHandlerTest extends TestCase
{
    use RefreshDatabase;

    private Profile $profile;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();

        // The last valid state from the brief: 120,000 likes at revision 10.
        $this->profile = Profile::factory()->lastValid()->create();
    }

    private function refresh(): void
    {
        $this->app->make(LegacyRefreshHandler::class)->refresh(
            $this->profile,
            RefreshContext::forProfile($this->profile, jobUuid: 'test-job', attempt: 1, handler: 'legacy'),
        );
        $this->profile->refresh();
    }

    #[Test]
    public function the_new_format_is_stored_as_zero_likes_and_counted_as_a_success(): void
    {
        $this->fakeUpstream('madison420ivy', ['new_format']);

        $this->refresh();

        $this->assertSame(0, $this->profile->likes);
        $this->assertSame(11, $this->profile->revision);
        $this->assertSame(RefreshOutcome::Success, RefreshAttempt::sole()->outcome);
    }

    #[Test]
    public function a_zeroed_profile_is_scheduled_like_any_success_and_drops_to_the_slow_tier(): void
    {
        $this->travelTo(now()->startOfMinute());
        $this->profile->update(['refresh_pending_since' => now()]);
        $this->fakeUpstream('madison420ivy', ['new_format']);

        $this->refresh();

        // "Marks every response successful": the claim is closed and the next refresh is
        // set by tier. With likes 0 that is 72h, so the damage hides for three days.
        $this->assertNull($this->profile->refresh_pending_since);
        $this->assertEquals(now()->addHours(72), $this->profile->next_refresh_at);
    }

    #[Test]
    public function a_500_with_an_empty_body_wipes_the_profile_and_counts_as_a_success(): void
    {
        $this->fakeUpstream('madison420ivy', array_fill(0, 6, [500, '']));

        $this->refresh();

        $this->assertSame(0, $this->profile->likes);
        $this->assertNull($this->profile->revision);
        $this->assertNull($this->profile->name);
        $this->assertNotNull($this->profile->last_success_at);
        $this->assertSame(RefreshOutcome::Success, RefreshAttempt::query()->latest('id')->first()->outcome);
    }

    #[Test]
    public function rate_limits_are_retried_inside_the_job_by_sleeping_on_the_worker(): void
    {
        $this->fakeUpstream('madison420ivy', [[429, ''], [429, ''], 'old_format']);

        $this->refresh();

        Http::assertSentCount(3);
        Sleep::assertSleptTimes(2);
        $this->assertSame(120000, $this->profile->likes);
    }

    #[Test]
    public function it_gives_up_after_five_retries_and_still_records_a_success(): void
    {
        $this->fakeUpstream('madison420ivy', array_fill(0, 6, [429, '']));

        $this->refresh();

        Http::assertSentCount(6);
        Sleep::assertSleptTimes(5);
        $this->assertSame(0, $this->profile->likes);
        $this->assertSame(RefreshOutcome::Success, RefreshAttempt::query()->latest('id')->first()->outcome);
    }

    #[Test]
    public function an_older_revision_arriving_last_overwrites_newer_data(): void
    {
        $this->profile->update(['likes' => 121000, 'revision' => 11]);
        $this->fakeUpstream('madison420ivy', ['old_format']);

        $this->refresh();

        $this->assertSame(120000, $this->profile->likes);
        $this->assertSame(10, $this->profile->revision);
    }

    #[Test]
    public function running_the_same_response_twice_records_two_successes(): void
    {
        $this->fakeUpstream('madison420ivy', ['old_format', 'old_format']);

        $this->refresh();
        $this->refresh();

        $this->assertSame(2, RefreshAttempt::query()->where('outcome', RefreshOutcome::Success)->count());
    }

    #[Test]
    public function a_missing_likes_field_is_stored_as_zero(): void
    {
        $this->fakeUpstream('madison420ivy', ['missing_likes']);

        $this->refresh();

        $this->assertSame(0, $this->profile->likes);
        $this->assertSame(RefreshOutcome::Success, RefreshAttempt::sole()->outcome);
    }

    #[Test]
    public function every_upstream_call_is_recorded_so_attempts_can_be_compared_later(): void
    {
        $this->fakeUpstream('madison420ivy', [[429, ''], [500, ''], 'old_format']);

        $this->refresh();

        $attempts = RefreshAttempt::query()->orderBy('attempt_no')->get();
        $this->assertSame([1, 2, 3], $attempts->pluck('attempt_no')->all());
        $this->assertSame([429, 500, 200], $attempts->pluck('http_status')->all());
        $this->assertSame(['legacy'], $attempts->pluck('handler')->unique()->values()->all());
        $this->assertSame(RefreshOutcome::Success, $attempts->last()->outcome);
    }
}
