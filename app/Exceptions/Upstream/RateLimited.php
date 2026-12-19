<?php

namespace App\Exceptions\Upstream;

use App\Enums\FailureKind;

final class RateLimited extends UpstreamException
{
    public function __construct(string $message, ?int $httpStatus = 429, public readonly ?int $retryAfterSeconds = null)
    {
        parent::__construct($message, $httpStatus);
    }

    public function kind(): FailureKind
    {
        return FailureKind::RateLimited;
    }
}
