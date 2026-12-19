<?php

namespace App\Enums;

/** Why an upstream call failed. Decides whether and how to retry. */
enum FailureKind: string
{
    case RateLimited = 'rate_limited';
    case ServerError = 'server_error';
    case Timeout = 'timeout';
    case Malformed = 'malformed';
    case Permanent = 'permanent';
    case Unauthorized = 'unauthorized';

    public function isRetryable(): bool
    {
        return match ($this) {
            self::RateLimited, self::ServerError, self::Timeout, self::Unauthorized => true,
            self::Malformed, self::Permanent => false,
        };
    }

    public function outcome(): RefreshOutcome
    {
        return RefreshOutcome::from($this->value);
    }
}
