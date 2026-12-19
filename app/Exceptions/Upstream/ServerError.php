<?php

namespace App\Exceptions\Upstream;

use App\Enums\FailureKind;

final class ServerError extends UpstreamException
{
    public function kind(): FailureKind
    {
        return FailureKind::ServerError;
    }
}
