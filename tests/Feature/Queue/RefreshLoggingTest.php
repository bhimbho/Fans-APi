<?php

namespace Tests\Feature\Queue;

use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use App\Queue\AccountThrottle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesTestRedis;
use Tests\TestCase;

/**
 * Runs real jobs through the sync queue (so the middleware runs) and reads
 * the JSON lines the `refresh` log channel writes.
 */
class RefreshLoggingTest extends TestCase
{
    use RefreshDatabase;
    use UsesTestRedis;

    private const string SECRET = 'sk-live-super-secret-credential';

    private string $logFile;

    private Profile $profile;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();

        $this->logFile = tempnam(sys_get_temp_dir(), 'refresh-log');
        config(['logging.channels.refresh.path' => $this->logFile]);

        $account = Account::factory()->create(['credential' => self::SECRET]);
        $this->profile = Profile::factory()->lastValid()->for($account)->create();
    }

    protected function tearDown(): void
    {
        @unlink($this->logFile);
        parent::tearDown();
    }

    /** @return list<array<string, mixed>> */
    private function lines(): array
    {
        $raw = trim((string) file_get_contents($this->logFile));

        return $raw === '' ? [] : array_map(fn ($l) => json_decode($l, true, flags: JSON_THROW_ON_ERROR), explode("\n", $raw));
    }

    /** @return array<string, mixed> */
    private function line(string $message): array
    {
        $found = array_values(array_filter($this->lines(), fn ($l) => $l['message'] === $message));
        $this->assertNotEmpty($found, "No [{$message}] log line. Got: ".implode(', ', array_column($this->lines(), 'message')));

        return $found[0];
    }

    /** Context fields Laravel puts in each record's `extra`, plus the record's own context. */
    private function fields(array $line): array
    {
        return ($line['extra'] ?? []) + ($line['context'] ?? []);
    }

    #[Test]
    public function an_attempt_line_identifies_the_account_profile_job_and_attempt(): void
    {
        $this->fakeUpstream('madison420ivy', [[429, '']]);

        RefreshProfileJob::dispatchSync($this->profile->id, $this->profile->account_id);

        $attempt = $this->fields($this->line('refresh.attempt'));
        $this->assertSame($this->profile->account_id, $attempt['account_id']);
        $this->assertSame($this->profile->id, $attempt['profile_id']);
        $this->assertSame('madison420ivy', $attempt['username']);
        $this->assertNotEmpty($attempt['job_uuid']);
        $this->assertSame(1, $attempt['attempt']);
        $this->assertSame('rate_limited', $attempt['outcome']);
        $this->assertSame(429, $attempt['http_status']);
        $this->assertArrayHasKey('duration_ms', $attempt);
        $this->assertArrayHasKey('peak_memory_kb', $attempt);

        $retry = $this->fields($this->line('refresh.retry'));
        $this->assertSame($attempt['job_uuid'], $retry['job_uuid']);
        $this->assertSame('release', $retry['action']);
        $this->assertGreaterThan(0, $retry['delay_seconds']);
        $this->assertGreaterThan(0, $retry['account_cooldown_seconds']);
    }

    #[Test]
    public function a_deferred_job_is_logged_with_the_reason(): void
    {
        $this->app->make(AccountThrottle::class)->coolDown($this->profile->account_id, 30);

        RefreshProfileJob::dispatchSync($this->profile->id, $this->profile->account_id);

        $deferred = $this->fields($this->line('refresh.deferred'));
        $this->assertSame('account_cooldown', $deferred['reason']);
        $this->assertSame($this->profile->id, $deferred['profile_id']);
        $this->assertGreaterThanOrEqual(29, $deferred['delay_seconds']);
    }

    #[Test]
    public function a_success_is_logged(): void
    {
        $this->fakeUpstream('madison420ivy', ['new_format']);

        RefreshProfileJob::dispatchSync($this->profile->id, $this->profile->account_id);

        $attempt = $this->fields($this->line('refresh.attempt'));
        $this->assertSame('success', $attempt['outcome']);
        $this->assertSame(11, $attempt['revision']);
        $this->assertSame(121000, $attempt['likes']);
    }

    #[Test]
    public function the_account_credential_never_reaches_the_logs(): void
    {
        $this->fakeUpstream('madison420ivy', [[429, ''], [500, ''], 'missing_likes', 'new_format']);

        foreach (range(1, 4) as $ignored) {
            rescue(fn () => RefreshProfileJob::dispatchSync($this->profile->id, $this->profile->account_id), report: false);
            $this->app->make(AccountThrottle::class)->clearCooldown($this->profile->account_id);
        }

        $log = (string) file_get_contents($this->logFile);
        $this->assertNotSame('', $log);
        $this->assertStringNotContainsString(self::SECRET, $log);
        $this->assertStringNotContainsString('credential', $log);
    }
}
