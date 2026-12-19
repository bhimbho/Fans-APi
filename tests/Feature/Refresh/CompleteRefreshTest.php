<?php

namespace Tests\Feature\Refresh;

use App\Models\Profile;
use App\Scheduling\CompleteRefresh;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The pending-claim lifecycle (PLAN.md, "The pending-claim lifecycle"). */
class CompleteRefreshTest extends TestCase
{
    use RefreshDatabase;

    private CompleteRefresh $complete;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfMinute());
        $this->complete = new CompleteRefresh;
    }

    #[Test]
    public function success_clears_the_claim_and_schedules_by_the_stored_likes(): void
    {
        $profile = Profile::factory()->lastValid()->create(['refresh_pending_since' => now()]);

        $this->complete->success($profile);

        $profile->refresh();
        $this->assertNull($profile->refresh_pending_since);
        $this->assertEquals(now()->addHours(24), $profile->next_refresh_at);
    }

    #[Test]
    public function success_for_a_small_profile_schedules_72_hours(): void
    {
        $profile = Profile::factory()->create(['likes' => 100_000, 'refresh_pending_since' => now()]);

        $this->complete->success($profile);

        $this->assertEquals(now()->addHours(72), $profile->fresh()->next_refresh_at);
    }

    #[Test]
    public function a_final_failure_clears_the_claim_and_backs_off_instead_of_redispatching_at_once(): void
    {
        $profile = Profile::factory()->lastValid()->create(['refresh_pending_since' => now(), 'consecutive_failures' => 0]);

        $this->complete->failure($profile, 'malformed: missing likes');

        $profile->refresh();
        $this->assertNull($profile->refresh_pending_since);
        $this->assertSame(1, $profile->consecutive_failures);
        $this->assertEquals(now()->addHour(), $profile->next_refresh_at);
        $this->assertSame('malformed: missing likes', $profile->last_failure_reason);
        $this->assertEquals(now(), $profile->last_failure_at);
        $this->assertSame(120000, $profile->likes, 'a failure never touches profile data');
    }

    #[Test]
    public function the_failure_backoff_doubles_and_is_capped_by_the_tier(): void
    {
        $profile = Profile::factory()->lastValid()->create(); // Daily tier: cap 24h

        $delays = [];
        foreach (range(1, 7) as $ignored) {
            $this->complete->failure($profile, 'server_error');
            $delays[] = (int) now()->diffInHours($profile->fresh()->next_refresh_at);
        }

        $this->assertSame([1, 2, 4, 8, 16, 24, 24], $delays);
    }
}
