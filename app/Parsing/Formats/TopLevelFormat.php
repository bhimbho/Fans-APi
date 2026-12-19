<?php

namespace App\Parsing\Formats;

/** The original format: {"likes": 120000, "revision": 10}. */
final class TopLevelFormat implements PayloadFormat
{
    public function supports(array $payload): bool
    {
        return array_key_exists('likes', $payload);
    }

    public function likes(array $payload): mixed
    {
        return $payload['likes'];
    }

    public function revision(array $payload): mixed
    {
        return $payload['revision'] ?? null;
    }
}
