<?php

namespace Tests\Feature\Refresh;

use App\Data\RefreshContext;
use App\Enums\FailureKind;
use App\Enums\RefreshOutcome;
use App\Exceptions\Upstream\AccountUnauthorized;
use App\Exceptions\Upstream\MalformedResponse;
use App\Exceptions\Upstream\PermanentFailure;
use App\Exceptions\Upstream\RateLimited;
use App\Exceptions\Upstream\ServerError;
use App\Exceptions\Upstream\UpstreamException;
use App\Exceptions\Upstream\UpstreamTimeout;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Refresh\RefreshProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The fixed handler. */
class RefreshProfileTest extends TestCase
{
    use RefreshDatabase;

    private Profile $profile;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->travelTo(now()->startOfMinute());

        $this->profile = Profile::factory()->lastValid()->create([
            'refresh_pending_since' => now()->subMinute(),
        ]);
    }

    private function refresh(): void
    {
        $this->app->make(RefreshProfile::class)->refresh(
            $this->profile,
            RefreshContext::forProfile($this->profile, jobUuid: 'job-1', attempt: 2, handler: 'fixed'),
        );
    }

    private function assertLastValidDataKept(): void
    {
        $profile = $this->profile->fresh();
        $this->assertSame(120000, $profile->likes);
        $this->assertSame(10, $profile->revision);
        $this->assertSame('Madison Ivy', $profile->name);
    }

    #[Test]
    public function a_valid_response_is_applied_and_the_next_refresh_is_scheduled_by_tier(): void
    {
        $this->fakeUpstream('madison420ivy', ['new_format']);

        $this->refresh();

        $profile = $this->profile->fresh();
        $this->assertSame(121000, $profile->likes);
        $this->assertNull($profile->refresh_pending_since);
        $this->assertEquals(now()->addHours(24), $profile->next_refresh_at);
        $this->assertEquals(now(), $profile->last_attempt_at);

        $attempt = RefreshAttempt::sole();
        $this->assertSame(RefreshOutcome::Success, $attempt->outcome);
        $this->assertSame([200, 11, 121000, 'job-1', 2, 1, 'fixed'], [
            $attempt->http_status, $attempt->revision, $attempt->likes,
            $attempt->job_uuid, $attempt->job_attempt, $attempt->attempt_no, $attempt->handler,
        ]);
    }

    #[Test]
    public function exactly_100000_likes_schedules_the_72_hour_refresh(): void
    {
        $this->fakeUpstream('madison420ivy', [[200, '{"username": "madison420ivy", "likes": 100000, "revision": 11}']]);

        $this->refresh();

        $this->assertEquals(now()->addHours(72), $this->profile->fresh()->next_refresh_at);
    }

    #[Test]
    public function a_duplicate_response_still_completes_the_refresh(): void
    {
        $this->fakeUpstream('madison420ivy', ['old_format']);

        $this->refresh();

        $profile = $this->profile->fresh();
        $this->assertSame(RefreshOutcome::Duplicate, RefreshAttempt::sole()->outcome);
        $this->assertNull($profile->refresh_pending_since);
        $this->assertNotNull($profile->next_refresh_at);
    }

    /** @return array<string, array{list<int|string>|array{int, string}, class-string<UpstreamException>, RefreshOutcome, FailureKind}> */
    public static function failures(): array
    {
        return [
            '429 without Retry-After' => [[429, ''], RateLimited::class, RefreshOutcome::RateLimited, FailureKind::RateLimited],
            '500 with an empty body' => [[500, ''], ServerError::class, RefreshOutcome::ServerError, FailureKind::ServerError],
            '503' => [[503, '<html>busy</html>'], ServerError::class, RefreshOutcome::ServerError, FailureKind::ServerError],
            '401' => [[401, ''], AccountUnauthorized::class, RefreshOutcome::Unauthorized, FailureKind::Unauthorized],
            '403' => [[403, ''], AccountUnauthorized::class, RefreshOutcome::Unauthorized, FailureKind::Unauthorized],
            '404' => [[404, '{"error":"not_found"}'], PermanentFailure::class, RefreshOutcome::Permanent, FailureKind::Permanent],
            '200 with missing likes' => [[200, '{"username": "madison420ivy", "revision": 11}'], MalformedResponse::class, RefreshOutcome::Malformed, FailureKind::Malformed],
            '200 with an empty body' => [[200, ''], MalformedResponse::class, RefreshOutcome::Malformed, FailureKind::Malformed],
        ];
    }

    /** @param  array{int, string}  $response */
    #[Test]
    #[DataProvider('failures')]
    public function a_failure_keeps_the_data_records_the_attempt_and_throws_a_typed_exception(array $response, string $exception, RefreshOutcome $outcome, FailureKind $kind): void
    {
        $this->fakeUpstream('madison420ivy', [$response]);

        try {
            $this->refresh();
            $this->fail("Expected {$exception}.");
        } catch (UpstreamException $e) {
            $this->assertInstanceOf($exception, $e);
            $this->assertSame($kind, $e->kind());
        }

        $this->assertLastValidDataKept();
        $attempt = RefreshAttempt::sole();
        $this->assertSame($outcome, $attempt->outcome);
        $this->assertSame($response[0], $attempt->http_status);
        $this->assertNotNull($attempt->error);

        $profile = $this->profile->fresh();
        $this->assertEquals(now(), $profile->last_attempt_at);
        $this->assertEquals(now(), $profile->last_failure_at);
        $this->assertStringStartsWith($kind->value, $profile->last_failure_reason);
        $this->assertTrue($profile->last_success_at->lessThan(now()), 'last_success_at must not move on failure');
        // The claim is kept: the job decides whether to retry (step 5).
        $this->assertNotNull($profile->refresh_pending_since);
        Sleep::assertNeverSlept();
    }

    #[Test]
    public function a_timeout_is_recorded_as_a_timeout_and_keeps_the_data(): void
    {
        Http::preventStrayRequests();
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out after 5001 milliseconds'));

        try {
            $this->refresh();
            $this->fail('Expected UpstreamTimeout.');
        } catch (UpstreamTimeout $e) {
            $this->assertSame(FailureKind::Timeout, $e->kind());
        }

        $this->assertLastValidDataKept();
        $attempt = RefreshAttempt::sole();
        $this->assertSame(RefreshOutcome::Timeout, $attempt->outcome);
        $this->assertNull($attempt->http_status);
    }

    #[Test]
    public function a_retry_after_header_is_kept_on_the_rate_limit_exception(): void
    {
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response('', 429, ['Retry-After' => '30'])]);

        try {
            $this->refresh();
        } catch (RateLimited $e) {
            $this->assertSame(30, $e->retryAfterSeconds);

            return;
        }

        $this->fail('Expected RateLimited.');
    }

    #[Test]
    public function a_failure_reason_never_contains_more_than_a_short_snippet_of_the_body(): void
    {
        $this->fakeUpstream('madison420ivy', [[200, '{"revision": 11, "username": "madison420ivy", "pad": "'.str_repeat('x', 5000).'"}']]);

        rescue(fn () => $this->refresh(), report: false);

        $this->assertLessThanOrEqual(255, strlen((string) $this->profile->fresh()->last_failure_reason));
        $this->assertLessThanOrEqual(1000, strlen((string) RefreshAttempt::sole()->error));
    }
}
