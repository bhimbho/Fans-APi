<?php

namespace Tests\Feature\Refresh;

use App\Contracts\RefreshHandler;
use App\Data\RefreshContext;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The job is thin in step 4: retries and isolation come in step 5. */
class RefreshProfileJobTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_is_unique_per_profile_for_an_hour(): void
    {
        $job = new RefreshProfileJob(42, 7);
        $this->assertSame(7, $job->accountId);

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame('42', $job->uniqueId());
        $this->assertSame(3600, $job->uniqueFor);
        $this->assertSame('refresh', $job->queue);
    }

    #[Test]
    public function it_hands_the_profile_and_context_to_the_configured_handler(): void
    {
        $profile = Profile::factory()->create();
        $spy = new class implements RefreshHandler
        {
            public ?RefreshContext $context = null;

            public function refresh(Profile $profile, RefreshContext $context): void
            {
                $this->context = $context;
            }
        };
        $this->app->instance(RefreshHandler::class, $spy);

        RefreshProfileJob::dispatchSync($profile->id, $profile->account_id);

        $this->assertSame($profile->id, $spy->context->profileId);
        $this->assertSame($profile->account_id, $spy->context->accountId);
        $this->assertSame(config('refresh.handler'), $spy->context->handler);
    }

    #[Test]
    public function a_profile_deleted_before_the_job_runs_is_skipped_quietly(): void
    {
        RefreshProfileJob::dispatchSync(999_999, 1);

        $this->assertTrue(true, 'no exception');
    }
}
