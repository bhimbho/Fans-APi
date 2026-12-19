<?php

namespace App\Contracts;

use App\Data\SignedHeaders;

interface RequestSigner
{
    /**
     * @param  string  $path  The request path as sent, e.g. /api2/v2/users/madison420ivy
     * @param  string  $userId  "0" for a guest request
     */
    public function sign(string $path, string $userId = '0'): SignedHeaders;
}
