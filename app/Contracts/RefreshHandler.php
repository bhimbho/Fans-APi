<?php

namespace App\Contracts;

use App\Data\RefreshContext;
use App\Models\Profile;

/**
 * Refreshes one profile from upstream. Two implementations exist: the broken
 * legacy one (kept to reproduce the incident) and the fixed one.
 */
interface RefreshHandler
{
    public function refresh(Profile $profile, RefreshContext $context): void;
}
