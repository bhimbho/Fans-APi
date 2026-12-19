<?php

namespace App\Exceptions\Upstream;

use App\Enums\FailureKind;

final class AccountUnauthorized extends UpstreamException
{
    public function kind(): FailureKind
    {
        return FailureKind::Unauthorized;
    }
}
