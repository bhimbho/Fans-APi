<?php

namespace App\Exceptions\Upstream;

use App\Enums\FailureKind;
use RuntimeException;
use Throwable;

/**
 * A failed upstream call. Thrown by the fixed handler after the attempt is
 * recorded; the job turns it into a retry decision.
 */
abstract class UpstreamException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    abstract public function kind(): FailureKind;

    /** A short reason for profiles.last_failure_reason, e.g. "server_error: HTTP 500". */
    public function reason(): string
    {
        return mb_strimwidth($this->kind()->value.': '.$this->getMessage(), 0, 255, '…');
    }
}
