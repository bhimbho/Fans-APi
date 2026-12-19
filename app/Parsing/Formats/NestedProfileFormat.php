<?php

namespace App\Parsing\Formats;

/** The changed format: {"profile": {"likes": 121000}, "revision": 11}. */
final class NestedProfileFormat implements PayloadFormat
{
    public function supports(array $payload): bool
    {
        return is_array($payload['profile'] ?? null) && array_key_exists('likes', $payload['profile']);
    }

    public function likes(array $payload): mixed
    {
        return $payload['profile']['likes'];
    }

    public function revision(array $payload): mixed
    {
        return $payload['revision'] ?? null;
    }
}
