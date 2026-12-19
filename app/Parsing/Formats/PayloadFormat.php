<?php

namespace App\Parsing\Formats;

/**
 * One upstream payload layout. A format only says where likes and revision
 * live; ProfileResponseParser validates the values.
 *
 * @phpstan-type Payload array<string, mixed>
 */
interface PayloadFormat
{
    /** @param  array<string, mixed>  $payload */
    public function supports(array $payload): bool;

    /** @param  array<string, mixed>  $payload  The raw, unvalidated likes value. */
    public function likes(array $payload): mixed;

    /**
     * @param  array<string, mixed>  $payload
     * @return mixed The raw revision, or null when this format carries none.
     */
    public function revision(array $payload): mixed;
}
