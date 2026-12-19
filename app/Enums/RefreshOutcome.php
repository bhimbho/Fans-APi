<?php

namespace App\Enums;

/** What one upstream call actually achieved. Stored in refresh_attempts.outcome. */
enum RefreshOutcome: string
{
    case Success = 'success';
    case Duplicate = 'duplicate';
    case StaleRevision = 'stale_revision';
    case RateLimited = 'rate_limited';
    case ServerError = 'server_error';
    case Timeout = 'timeout';
    case Malformed = 'malformed';
    case Permanent = 'permanent';
    case Unauthorized = 'unauthorized';
}
