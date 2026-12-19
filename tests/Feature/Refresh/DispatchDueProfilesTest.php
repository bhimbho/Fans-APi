<?php

namespace Tests\Feature\Refresh;

use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use App\Scheduling\DispatchDueProfiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DispatchDueProfilesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo(now()->startOfMinute());
    }

    private function dispatchDue(): int
    {
        return $this->app->make(DispatchDueProfiles::class)();
    }

    /** @return list<int> */
    private function dispatchedProfileIds(): array
    {
        return Queue::pushed(RefreshProfileJob::class)->map(fn (RefreshProfileJob $job) => $job->profileId)->sort()->values()->all();
    }

    #[Test]
    public function it_dispatches_due_and_never_refreshed_profiles_and_claims_them(): void
    {
        $due = Profile::factory()->create(['next_refresh_at' => now()->subMinute()]);
        $never = Profile::factory()->create(['next_refresh_at' => null]);
        $notDue = Profile::factory()->create(['next_refresh_at' => now()->addMinute()]);

        $this->assertSame(2, $this->dispatchDue());

        $this->assertSame([$due->id, $never->id], $this->dispatchedProfileIds());
        $this->assertEquals(now(), $due->fresh()->refresh_pending_since);
        $this->assertNull($notDue->fresh()->refresh_pending_since);
        Queue::assertPushedOn('refresh', RefreshProfileJob::class);
        Queue::assertPushed(RefreshProfileJob::class, fn (RefreshProfileJob $job) => $job->profileId !== $due->id || $job->accountId === $due->account_id);
    }

    #[Test]
    public function work_that_is_already_pending_is_not_scheduled_again(): void
    {
        Profile::factory()->create(['next_refresh_at' => now()->subMinute()]);

        $this->assertSame(1, $this->dispatchDue());
        $this->assertSame(0, $this->dispatchDue());

        Queue::assertPushed(RefreshProfileJob::class, 1);
    }

    #[Test]
    public function a_claim_older_than_one_hour_is_treated_as_lost_and_claimed_again(): void
    {
        $lost = Profile::factory()->create([
            'next_refresh_at' => now()->subHours(2),
            'refresh_pending_since' => now()->subMinutes(61),
        ]);
        Profile::factory()->create([
            'next_refresh_at' => now()->subHours(2),
            'refresh_pending_since' => now()->subMinutes(59),
        ]);

        $this->assertSame(1, $this->dispatchDue());
        $this->assertSame([$lost->id], $this->dispatchedProfileIds());
        $this->assertEquals(now(), $lost->fresh()->refresh_pending_since);
    }

    #[Test]
    public function profiles_of_a_paused_account_are_skipped(): void
    {
        $paused = Account::factory()->create(['paused_until' => now()->addMinutes(10), 'pause_reason' => 'unauthorized']);
        $expired = Account::factory()->create(['paused_until' => now()->subMinute()]);
        Profile::factory()->for($paused)->create(['next_refresh_at' => null]);
        $ok = Profile::factory()->for($expired)->create(['next_refresh_at' => null]);

        $this->assertSame(1, $this->dispatchDue());
        $this->assertSame([$ok->id], $this->dispatchedProfileIds());
    }

    #[Test]
    public function it_walks_many_profiles_in_chunks(): void
    {
        Profile::factory()->count(250)->create(['next_refresh_at' => null]);

        $this->assertSame(250, $this->app->make(DispatchDueProfiles::class)(chunkSize: 100));
        Queue::assertPushed(RefreshProfileJob::class, 250);
    }

    #[Test]
    public function the_artisan_command_dispatches_due_profiles(): void
    {
        Profile::factory()->create(['next_refresh_at' => null]);

        $this->artisan('profiles:dispatch-due')
            ->expectsOutputToContain('Dispatched 1')
            ->assertSuccessful();
    }

    #[Test]
    public function the_command_is_scheduled_every_minute(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('profiles:dispatch-due')
            ->assertSuccessful();
    }

    #[Test]
    public function dispatch_can_be_limited_to_some_profiles_and_sent_to_another_queue(): void
    {
        $workload = Profile::factory()->create(['username' => 'workload-busy-1', 'next_refresh_at' => null]);
        $ordinary = Profile::factory()->create(['username' => 'someone', 'next_refresh_at' => null]);

        $count = $this->app->make(DispatchDueProfiles::class)(
            queue: 'refresh-workload',
            scope: fn ($query) => $query->where('username', 'like', 'workload-%'),
        );

        $this->assertSame(1, $count);
        $this->assertSame([$workload->id], $this->dispatchedProfileIds());
        Queue::assertPushedOn('refresh-workload', RefreshProfileJob::class);
        $this->assertNull($ordinary->fresh()->refresh_pending_since, 'not claimed, so the scheduler still owns it');
    }
}
