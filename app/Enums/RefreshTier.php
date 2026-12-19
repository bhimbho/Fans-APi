<?php

namespace App\Enums;

/** How often a profile is refreshed. The 100,000 boundary lives only here. */
enum RefreshTier: string
{
    case Daily = 'daily';
    case Every72h = 'every_72h';

    private const int DAILY_ABOVE_LIKES = 100_000;

    /** Strictly above 100,000 likes refreshes daily; exactly 100,000 does not. */
    public static function forLikes(?int $likes): self
    {
        return $likes !== null && $likes > self::DAILY_ABOVE_LIKES ? self::Daily : self::Every72h;
    }

    public function hours(): int
    {
        return match ($this) {
            self::Daily => 24,
            self::Every72h => 72,
        };
    }
}
