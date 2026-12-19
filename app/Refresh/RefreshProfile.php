<?php

namespace App\Refresh;

use App\Contracts\ProfileSource;
use App\Contracts\RefreshHandler;
use App\Data\FetchResponse;
use App\Data\RefreshContext;
use App\Exceptions\Upstream\AccountUnauthorized;
use App\Exceptions\Upstream\PermanentFailure;
use App\Exceptions\Upstream\RateLimited;
use App\Exceptions\Upstream\ServerError;
use App\Exceptions\Upstream\UpstreamException;
use App\Exceptions\Upstream\UpstreamTimeout;
use App\Models\Profile;
use App\Parsing\ProfileResponseParser;
use App\Persistence\AttemptRecorder;
use App\Persistence\ProfileWriter;
use App\Scheduling\CompleteRefresh;
use Illuminate\Http\Client\ConnectionException;

/**
 * The fixed handler (REFRESH_HANDLER=fixed).
 *
 *   fetch → classify status → parse and validate → conditional write → record → complete
 *
 * A failure never touches profile data: it records the attempt, updates the
 * failure fields and throws a typed UpstreamException. It never sleeps; the
 * job decides whether and when to retry.
 */
final readonly class RefreshProfile implements RefreshHandler
{
    private const int ERROR_SNIPPET = 1000;

    public function __construct(
        private ProfileSource $source,
        private ProfileResponseParser $parser,
        private ProfileWriter $writer,
        private AttemptRecorder $attempts,
        private CompleteRefresh $complete,
    ) {}

    public function refresh(Profile $profile, RefreshContext $context): void
    {
        $started = hrtime(true);

        try {
            $response = $this->source->fetch($profile->username);
        } catch (ConnectionException $e) {
            $this->failed($profile, $context, new UpstreamTimeout($e->getMessage(), previous: $e), null, $this->elapsedMs($started));
        }

        try {
            $this->assertSuccessfulStatus($response);
            $data = $this->parser->parse($response, $profile->username);
        } catch (UpstreamException $e) {
            $this->failed($profile, $context, $e, $response->status, $response->durationMs);
        }

        $written = $this->writer->apply($profile, $data);

        if ($written->outcome !== $written::APPLIED) {
            Profile::query()->whereKey($profile->getKey())->update(['last_attempt_at' => now()]);
        }

        $this->attempts->record(
            $context,
            attemptNo: 1,
            outcome: $written->refreshOutcome(),
            httpStatus: $response->status,
            durationMs: $response->durationMs,
            revision: $data->revision,
            likes: $data->likes,
        );

        $this->complete->success($profile);
    }

    private function assertSuccessfulStatus(FetchResponse $response): void
    {
        $status = $response->status;
        $label = "HTTP {$status}".($response->body === '' ? ' with an empty body' : '');

        match (true) {
            $status === 429 => throw new RateLimited($label, 429, $this->retryAfter($response)),
            $status === 401, $status === 403 => throw new AccountUnauthorized($label, $status),
            $status >= 500 => throw new ServerError($label, $status),
            $status < 200 || $status >= 300 => throw new PermanentFailure($label, $status),
            default => null,
        };
    }

    /** Retry-After in seconds, when upstream sends one (it usually doesn't). */
    private function retryAfter(FetchResponse $response): ?int
    {
        $value = $response->header('retry-after');

        return $value !== null && ctype_digit($value) ? (int) $value : null;
    }

    private function failed(Profile $profile, RefreshContext $context, UpstreamException $e, ?int $httpStatus, int $durationMs): never
    {
        $this->attempts->record(
            $context,
            attemptNo: 1,
            outcome: $e->kind()->outcome(),
            httpStatus: $httpStatus,
            durationMs: $durationMs,
            error: mb_strimwidth($e->getMessage(), 0, self::ERROR_SNIPPET, '…'),
        );

        $now = now();
        Profile::query()->whereKey($profile->getKey())->update([
            'last_attempt_at' => $now,
            'last_failure_at' => $now,
            'last_failure_reason' => $e->reason(),
        ]);

        throw $e;
    }

    private function elapsedMs(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
