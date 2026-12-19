<?php

namespace Tests\Feature\Refresh;

use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TrackProfileCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    #[Test]
    public function it_starts_tracking_usernames_under_an_account(): void
    {
        $this->artisan('profiles:track', ['username' => ['Madison420ivy', 'other.user'], '--account' => 'guest'])
            ->expectsOutputToContain('Tracking 2')
            ->assertSuccessful();

        $account = Account::query()->where('name', 'guest')->sole();
        $this->assertSame(['madison420ivy', 'other.user'], $account->profiles()->orderBy('username')->pluck('username')->all());
        Queue::assertNothingPushed();
    }

    #[Test]
    public function tracking_again_is_harmless(): void
    {
        $this->artisan('profiles:track', ['username' => ['madison420ivy']])->assertSuccessful();
        $this->artisan('profiles:track', ['username' => ['MADISON420IVY']])->assertSuccessful();

        $this->assertSame(1, Profile::query()->count());
    }

    #[Test]
    public function now_queues_a_refresh_for_just_those_profiles(): void
    {
        $other = Profile::factory()->create(['next_refresh_at' => null]);

        $this->artisan('profiles:track', ['username' => ['madison420ivy'], '--now' => true])
            ->expectsOutputToContain('Queued 1')
            ->assertSuccessful();

        $tracked = Profile::query()->where('username', 'madison420ivy')->sole();
        Queue::assertPushedOn('refresh', RefreshProfileJob::class, fn (RefreshProfileJob $job) => $job->profileId === $tracked->id);
        Queue::assertNotPushed(RefreshProfileJob::class, fn (RefreshProfileJob $job) => $job->profileId === $other->id);
        $this->assertNotNull($tracked->fresh()->refresh_pending_since, 'claimed, so the scheduler will not queue it twice');
    }

    #[Test]
    public function invalid_usernames_are_refused(): void
    {
        $this->artisan('profiles:track', ['username' => ['ok_user', '../etc', str_repeat('a', 65)]])
            ->expectsOutputToContain('Invalid username')
            ->assertFailed();

        $this->assertSame(0, Profile::query()->count(), 'nothing is tracked when any name is invalid');
    }
}
