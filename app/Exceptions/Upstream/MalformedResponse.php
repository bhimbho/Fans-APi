<?php

namespace App\Exceptions\Upstream;

use App\Enums\FailureKind;

final class MalformedResponse extends UpstreamException
{
    public function kind(): FailureKind
    {
        return FailureKind::Malformed;
    }
}
