<?php

namespace Tests\Feature\Queue;

use App\Models\Account;
use App\Queue\AccountThrottle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Redis;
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

    #[Test]
    public function competing_cooldowns_from_many_workers_end_at_the_longest(): void
    {
        // 16 processes race a 60s cooldown against 5s ones. With read-then-write a
        // 5s write can land after the 60s one and shorten it.
        $pids = [];
        foreach (range(1, 16) as $n) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $throttle = new AccountThrottle(new RedisManager($this->app, 'phpredis', config('database.redis')));
                foreach (range(1, 200) as $i) {
                    $throttle->coolDown(7, ($n === 1 && $i === 100) ? 60 : 5);
                }
                // SIGKILL instead of exit: no destructors, so the parent's inherited
                // Postgres and Redis sockets are not closed from here.
                posix_kill(posix_getpid(), SIGKILL);
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $this->assertGreaterThan(55, $this->throttle->cooldownRemaining(7));
    }

    #[Test]
    public function extending_a_cooldown_is_a_single_atomic_redis_command(): void
    {
        $commands = [];
        Redis::enableEvents();
        Redis::purge(); // reconnect, so the connection reports its commands
        Redis::listen(function ($event) use (&$commands) {
            $commands[] = strtolower($event->command);
        });

        $this->throttle->coolDown(1, 30);

        $this->assertSame(['eval'], $commands, 'no read-then-write window');
    }
}
