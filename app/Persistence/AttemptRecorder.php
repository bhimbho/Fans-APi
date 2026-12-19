<?php

namespace App\Persistence;

use App\Data\RefreshContext;
use App\Enums\RefreshOutcome;
use App\Models\RefreshAttempt;
use Illuminate\Support\Facades\Log;

/**
 * Writes one refresh_attempts row per upstream call. Shared by both handlers,
 * so before/after numbers are measured the same way.
 */
final class AttemptRecorder
{
    public function record(
        RefreshContext $context,
        int $attemptNo,
        RefreshOutcome $outcome,
        ?int $httpStatus,
        int $durationMs,
        ?int $revision = null,
        ?int $likes = null,
        ?string $error = null,
    ): RefreshAttempt {
        $attempt = RefreshAttempt::query()->create([
            'profile_id' => $context->profileId,
            'account_id' => $context->accountId,
            'job_uuid' => $context->jobUuid,
            'job_attempt' => $context->attempt,
            'attempt_no' => $attemptNo,
            'handler' => $context->handler,
            'outcome' => $outcome,
            'http_status' => $httpStatus,
            'revision' => $revision,
            'likes' => $likes,
            'duration_ms' => $durationMs,
            'peak_memory_kb' => intdiv(memory_get_peak_usage(), 1024),
            'error' => $error,
        ]);

        Log::channel('refresh')->info('refresh.attempt', [
            ...$context->toArray(),
            'attempt_no' => $attemptNo,
            'outcome' => $outcome->value,
            'http_status' => $httpStatus,
            'revision' => $revision,
            'likes' => $likes,
            'duration_ms' => $durationMs,
            'peak_memory_kb' => $attempt->peak_memory_kb,
            'error' => $error,
        ]);

        return $attempt;
    }
}
