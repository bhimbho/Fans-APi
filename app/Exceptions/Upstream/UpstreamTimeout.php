<?php

namespace App\Exceptions\Upstream;

use App\Enums\FailureKind;

final class UpstreamTimeout extends UpstreamException
{
    public function kind(): FailureKind
    {
        return FailureKind::Timeout;
    }
}
