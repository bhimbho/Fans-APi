<?php

namespace Tests\Feature\Queue;

use App\Models\Account;
use App\Queue\AccountThrottle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesTestRedis;
use Tests\TestCase;

class AccountThrottleTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestRedis;

    private AccountThrottle $throttle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->throttle = $this->app->make(AccountThrottle::class);
    }

    #[Test]
    public function an_account_without_a_cooldown_has_none_remaining(): void
    {
        $this->assertSame(0, $this->throttle->cooldownRemaining(1));
    }

    #[Test]
    public function a_cooldown_applies_to_the_account_only(): void
    {
        $this->throttle->coolDown(1, 30);

        $this->assertEqualsWithDelta(30, $this->throttle->cooldownRemaining(1), 1);
        $this->assertSame(0, $this->throttle->cooldownRemaining(2));
    }

    #[Test]
    public function a_shorter_cooldown_never_cuts_a_longer_one_short(): void
    {
        $this->throttle->coolDown(1, 30);
        $this->throttle->coolDown(1, 5);

        $this->assertEqualsWithDelta(30, $this->throttle->cooldownRemaining(1), 1);
    }

    #[Test]
    public function a_longer_cooldown_extends_the_current_one(): void
    {
        $this->throttle->coolDown(1, 5);
        $this->throttle->coolDown(1, 30);

        $this->assertEqualsWithDelta(30, $this->throttle->cooldownRemaining(1), 1);
    }

    #[Test]
    public function pausing_an_account_is_stored_on_the_account_with_a_reason(): void
    {
        $account = Account::factory()->create();
        $this->travelTo(now()->startOfMinute());

        $this->throttle->pause($account->id, 600, 'unauthorized: HTTP 401');

        $account->refresh();
        $this->assertEquals(now()->addSeconds(600), $account->paused_until);
        $this->assertSame('unauthorized: HTTP 401', $account->pause_reason);
        $this->assertSame(600, $this->throttle->pausedRemaining($account->id));
    }

    #[Test]
    public function an_expired_pause_has_none_remaining(): void
    {
        $account = Account::factory()->create(['paused_until' => now()->subMinute()]);

        $this->assertSame(0, $this->throttle->pausedRemaining($account->id));
    }

    #[Test]
    public function deferrals_are_counted_per_account(): void
    {
        $this->throttle->recordDeferral(1);
        $this->throttle->recordDeferral(1);
        $this->throttle->recordDeferral(2);

        $this->assertSame(2, $this->throttle->deferrals(1));
        $this->assertSame(1, $this->throttle->deferrals(2));
        $this->assertSame(0, $this->throttle->deferrals(3));
    }
}
