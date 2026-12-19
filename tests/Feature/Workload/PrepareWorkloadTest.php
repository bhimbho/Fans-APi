<?php

namespace Tests\Feature\Workload;

use App\Data\WorkloadSettings;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Models\WorkloadRun;
use App\Workload\PrepareWorkload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesTestRedis;
use Tests\TestCase;

class PrepareWorkloadTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestRedis;

    private function prepare(string $mode = 'fixed'): WorkloadRun
    {
        return $this->app->make(PrepareWorkload::class)(new WorkloadSettings(
            mode: $mode,
            busyProfiles: 3,
            healthyProfiles: 2,
            rateLimitSeconds: 10,
        ));
    }

    #[Test]
    public function it_creates_a_busy_and_a_healthy_account_at_the_last_valid_state(): void
    {
        $run = $this->prepare();

        $busy = Account::query()->where('name', 'workload-busy')->sole();
        $healthy = Account::query()->where('name', 'workload-healthy')->sole();
        $this->assertSame(3, $busy->profiles()->count());
        $this->assertSame(2, $healthy->profiles()->count());
        $this->assertSame(2, $busy->max_concurrency);

        foreach (Profile::all() as $profile) {
            $this->assertSame(120000, $profile->likes);
            $this->assertSame(10, $profile->revision);
            $this->assertNull($profile->next_refresh_at, 'due now');
        }

        $this->assertSame('fixed', $run->mode);
        $this->assertSame(3, $run->settings['busy_profiles']);
        $this->assertNotNull($run->started_at);
    }

    #[Test]
    public function the_busy_account_is_dispatched_first(): void
    {
        $this->prepare();

        $first = Profile::query()->orderBy('id')->first();
        $last = Profile::query()->orderByDesc('id')->first();
        $this->assertSame('workload-busy-1', $first->username);
        $this->assertSame('workload-healthy-2', $last->username);
    }

    #[Test]
    public function the_busy_account_is_rate_limited_for_a_window_then_recovers(): void
    {
        $this->prepare();

        $this->get('/fake-upstream/users/workload-busy-1')->assertStatus(429)->assertHeaderMissing('Retry-After');

        $this->travel(11)->seconds();

        $this->get('/fake-upstream/users/workload-busy-1')
            ->assertOk()
            ->assertJsonPath('username', 'workload-busy-1')
            ->assertJsonPath('profile.likes', WorkloadSettings::EXPECTED_LIKES)
            ->assertJsonPath('revision', WorkloadSettings::EXPECTED_REVISION);
    }

    #[Test]
    public function the_healthy_account_always_gets_valid_new_format_responses(): void
    {
        $this->prepare();

        $this->get('/fake-upstream/users/workload-healthy-1')
            ->assertOk()
            ->assertJsonPath('profile.likes', 121000)
            ->assertJsonPath('revision', 11);
    }

    #[Test]
    public function preparing_again_replaces_the_previous_workload_and_leaves_other_profiles(): void
    {
        $other = Profile::factory()->create(['username' => 'not-part-of-the-workload']);
        $this->prepare();
        RefreshAttempt::query()->create([
            'profile_id' => Profile::query()->where('username', 'workload-busy-1')->value('id'),
            'account_id' => Account::query()->where('name', 'workload-busy')->value('id'),
            'attempt_no' => 1, 'handler' => 'fixed', 'outcome' => 'success', 'duration_ms' => 1,
        ]);

        $this->prepare('legacy');

        $this->assertSame(5, Profile::query()->where('username', 'like', 'workload-%')->count());
        $this->assertSame(0, RefreshAttempt::query()->count());
        $this->assertTrue($other->exists());
        $this->assertNotNull($other->fresh());
        $this->assertSame(2, WorkloadRun::query()->count(), 'earlier runs are kept for comparison');
    }

    #[Test]
    public function an_account_can_have_no_profiles(): void
    {
        $this->app->make(PrepareWorkload::class)(new WorkloadSettings(mode: 'fixed', busyProfiles: 0, healthyProfiles: 1));

        $this->assertSame(['workload-healthy-1'], Profile::query()->pluck('username')->all());
    }

    #[Test]
    public function the_busy_account_can_be_slow_instead_of_rate_limited(): void
    {
        // The fairness case: a backlog of slow requests on one account, healthy work behind it.
        $this->app->make(PrepareWorkload::class)(new WorkloadSettings(
            mode: 'fixed', busyProfiles: 1, healthyProfiles: 1, rateLimitSeconds: 0, busyDelayMs: 1500,
        ));

        $started = hrtime(true);
        $this->get('/fake-upstream/users/workload-busy-1')->assertOk()->assertJsonPath('revision', 11);
        $this->assertGreaterThanOrEqual(1400, (hrtime(true) - $started) / 1e6, 'no 429 window, just slow');

        $started = hrtime(true);
        $this->get('/fake-upstream/users/workload-healthy-1')->assertOk();
        $this->assertLessThan(500, (hrtime(true) - $started) / 1e6, 'the healthy account stays fast');
    }
}
