<?php

namespace App\Exceptions\Upstream;

use App\Enums\FailureKind;

final class PermanentFailure extends UpstreamException
{
    public function kind(): FailureKind
    {
        return FailureKind::Permanent;
    }
}
