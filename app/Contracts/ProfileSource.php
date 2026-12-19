<?php

namespace App\Contracts;

use App\Data\FetchResponse;

interface ProfileSource
{
    /**
     * Fetches the raw profile response. Returns every HTTP response, whatever
     * its status; only transport failures (timeouts, connection errors) throw.
     */
    public function fetch(string $username): FetchResponse;
}
