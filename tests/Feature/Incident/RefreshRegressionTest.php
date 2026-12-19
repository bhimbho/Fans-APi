<?php

namespace Tests\Feature\Incident;

use App\Contracts\RefreshHandler;
use App\Data\RefreshContext;
use App\Enums\RefreshOutcome;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Regression tests for the incident. They state the correct behaviour and run
 * against whichever handler is configured (REFRESH_HANDLER). With the legacy
 * handler they fail: that is the reproduction. They must pass, unedited, once
 * the fixed handler is the default.
 *
 * They check stored data and recorded outcomes only, not control flow: a
 * handler may throw to ask for a retry, so each refresh is wrapped in rescue().
 */
class RefreshRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Profile $profile;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();

        $this->profile = Profile::factory()->lastValid()->create();
    }

    private function refresh(): void
    {
        $handler = $this->app->make(RefreshHandler::class);

        rescue(fn () => $handler->refresh(
            $this->profile,
            RefreshContext::forProfile($this->profile, jobUuid: 'test-job', attempt: 1, handler: (string) config('refresh.handler')),
        ), report: false);

        $this->profile->refresh();
    }

    private function successes(): int
    {
        return RefreshAttempt::query()->where('outcome', RefreshOutcome::Success)->count();
    }

    private function assertLastValidDataKept(): void
    {
        $this->assertSame(120000, $this->profile->likes);
        $this->assertSame(10, $this->profile->revision);
        $this->assertSame('Madison Ivy', $this->profile->name);
    }

    #[Test]
    public function the_new_nested_format_is_accepted(): void
    {
        $this->fakeUpstream('madison420ivy', ['new_format']);

        $this->refresh();

        $this->assertSame(121000, $this->profile->likes);
        $this->assertSame(11, $this->profile->revision);
        $this->assertSame(1, $this->successes());
    }

    #[Test]
    public function the_old_format_is_still_accepted(): void
    {
        $this->profile->update(['likes' => 1, 'revision' => 9]);
        $this->fakeUpstream('madison420ivy', ['old_format']);

        $this->refresh();

        $this->assertSame(120000, $this->profile->likes);
        $this->assertSame(10, $this->profile->revision);
    }

    #[Test]
    public function a_500_with_an_empty_body_keeps_the_last_valid_data_and_is_not_a_success(): void
    {
        $this->fakeUpstream('madison420ivy', array_fill(0, 6, [500, '']));

        $this->refresh();

        $this->assertLastValidDataKept();
        $this->assertSame(0, $this->successes());
        $this->assertNotNull($this->profile->last_failure_at);
        $this->assertNotNull($this->profile->last_attempt_at);
    }

    #[Test]
    public function a_missing_likes_field_is_rejected_and_keeps_the_last_valid_data(): void
    {
        $this->fakeUpstream('madison420ivy', ['missing_likes']);

        $this->refresh();

        $this->assertLastValidDataKept();
        $this->assertSame(0, $this->successes());
        $this->assertSame(RefreshOutcome::Malformed, RefreshAttempt::sole()->outcome);
    }

    #[Test]
    public function an_older_revision_arriving_last_does_not_overwrite_newer_data(): void
    {
        $this->fakeUpstream('madison420ivy', ['new_format', 'old_format']);

        $this->refresh();
        $this->refresh();

        $this->assertSame(121000, $this->profile->likes);
        $this->assertSame(11, $this->profile->revision);
        $this->assertSame(RefreshOutcome::StaleRevision, RefreshAttempt::query()->latest('id')->first()->outcome);
    }

    #[Test]
    public function the_same_response_applied_twice_is_a_duplicate_not_a_second_success(): void
    {
        $this->fakeUpstream('madison420ivy', ['new_format', 'new_format']);

        $this->refresh();
        $this->refresh();

        $this->assertSame(121000, $this->profile->likes);
        $this->assertSame(1, $this->successes());
        $this->assertSame(RefreshOutcome::Duplicate, RefreshAttempt::query()->latest('id')->first()->outcome);
    }

    #[Test]
    public function a_rate_limit_does_not_block_the_worker_with_sleeps(): void
    {
        $this->fakeUpstream('madison420ivy', [[429, ''], 'new_format']);

        $this->refresh();

        Sleep::assertNeverSlept();
        $this->assertLastValidDataKept();
        $this->assertSame(RefreshOutcome::RateLimited, RefreshAttempt::sole()->outcome);
    }
}
