<?php

namespace Tests\Feature\Workload;

use App\Enums\RefreshOutcome;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use Carbon\CarbonInterval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesTestRedis;
use Tests\TestCase;

/**
 * "Replay a job after its database write": the worker wrote the profile but
 * died before acknowledging the job, so Redis hands the same job (same UUID,
 * next attempt) to another worker after retry_after.
 *
 * This proves what happens when the same payload runs again after the write.
 * It does not prove anything about a real process crash: see the README.
 */
class CrashReplayTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestRedis;

    private Profile $profile;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->travelTo(now()->startOfMinute());
        $this->profile = Profile::factory()->lastValid()->create(['refresh_pending_since' => now()]);
    }

    private function runJob(int $attempt): RefreshProfileJob
    {
        $job = new RefreshProfileJob($this->profile->id, $this->profile->account_id);
        $job->setJob($this->fakeQueueJob('crashed-job', $attempt));
        $this->app->call([$job, 'handle']);

        return $job;
    }

    #[Test]
    public function replaying_a_job_after_its_write_is_a_harmless_duplicate(): void
    {
        $this->fakeUpstream('madison420ivy', ['new_format', 'new_format']);

        $this->runJob(attempt: 1);           // wrote 121000 / rev 11, then "crashed"
        $afterFirst = $this->profile->fresh();
        $this->travel(61)->seconds();         // Redis retry_after passes
        $replay = $this->runJob(attempt: 2); // same UUID, next attempt

        $profile = $this->profile->fresh();
        $this->assertSame(121000, $profile->likes);
        $this->assertSame(11, $profile->revision);
        $this->assertEquals($afterFirst->last_success_at, $profile->last_success_at, 'the replay is not a second success');
        $this->assertSame(
            [RefreshOutcome::Success, RefreshOutcome::Duplicate],
            RefreshAttempt::query()->orderBy('id')->pluck('outcome')->all(),
        );
        $this->assertSame(['crashed-job'], RefreshAttempt::query()->pluck('job_uuid')->unique()->values()->all());
        $this->assertNull($profile->refresh_pending_since);
        $replay->assertNotReleased();
        $this->assertFalse($replay->job->hasFailed());
    }

    #[Test]
    public function a_replay_that_sees_newer_data_does_not_roll_it_back(): void
    {
        // The first run wrote revision 11; meanwhile revision 12 was accepted.
        $this->fakeUpstream('madison420ivy', ['new_format', 'new_format']);
        $this->runJob(attempt: 1);
        $this->profile->update(['likes' => 125000, 'revision' => 12]);

        $this->runJob(attempt: 2);

        $this->assertSame(125000, $this->profile->fresh()->likes);
        $this->assertSame(RefreshOutcome::StaleRevision, RefreshAttempt::query()->latest('id')->first()->outcome);
    }

    #[Test]
    public function the_optional_crash_hook_pauses_only_after_the_write_is_committed(): void
    {
        config(['refresh.debug.pause_after_write_seconds' => 15]);
        $this->fakeUpstream('madison420ivy', ['new_format']);
        $likesDuringPause = null;
        $attemptsDuringPause = null;
        Sleep::whenFakingSleep(function (CarbonInterval $duration) use (&$likesDuringPause, &$attemptsDuringPause) {
            $likesDuringPause = Profile::query()->whereKey($this->profile->id)->value('likes');
            $attemptsDuringPause = RefreshAttempt::query()->pluck('outcome')->all();
        });

        $this->runJob(attempt: 1);

        Sleep::assertSleptTimes(1);
        Sleep::assertSequence([Sleep::for(15)->seconds()]);
        $this->assertSame(121000, $likesDuringPause, 'the write is visible while the worker is paused, so a kill -9 then is "after the write"');
        $this->assertSame([RefreshOutcome::Success], $attemptsDuringPause, 'a crash now must not lose the record of the write');
    }

    #[Test]
    public function the_write_and_its_attempt_row_commit_together(): void
    {
        $this->fakeUpstream('madison420ivy', ['new_format']);
        RefreshAttempt::creating(fn () => throw new \RuntimeException('attempts table unavailable'));

        try {
            $this->runJob(attempt: 1);
            $this->fail('the job should have thrown');
        } catch (\RuntimeException) {
        }

        $profile = $this->profile->fresh();
        $this->assertSame(120000, $profile->likes, 'no write without its attempt row');
        $this->assertSame(10, $profile->revision);
    }

    #[Test]
    public function the_crash_hook_is_off_by_default(): void
    {
        $this->fakeUpstream('madison420ivy', ['new_format']);

        $this->runJob(attempt: 1);

        Sleep::assertNeverSlept();
    }
}
