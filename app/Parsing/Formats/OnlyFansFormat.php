<?php

namespace App\Parsing\Formats;

/**
 * The real OnlyFans /api2/v2/users/{username} payload (evidence/live-fetch.md).
 * Likes are `favoritedCount`. It carries no revision, so the source's
 * observed revision (fetch time in ms) is used instead.
 */
final class OnlyFansFormat implements PayloadFormat
{
    public function supports(array $payload): bool
    {
        return array_key_exists('favoritedCount', $payload);
    }

    public function likes(array $payload): mixed
    {
        return $payload['favoritedCount'];
    }

    public function revision(array $payload): mixed
    {
        return null;
    }
}
