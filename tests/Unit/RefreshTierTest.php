<?php

namespace Tests\Unit;

use App\Enums\RefreshTier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class RefreshTierTest extends TestCase
{
    /** @return array<string, array{int|null, RefreshTier, int}> */
    public static function boundaries(): array
    {
        return [
            'no likes known yet' => [null, RefreshTier::Every72h, 72],
            'zero' => [0, RefreshTier::Every72h, 72],
            '99,999' => [99_999, RefreshTier::Every72h, 72],
            'exactly 100,000 is in the 72h group' => [100_000, RefreshTier::Every72h, 72],
            '100,001' => [100_001, RefreshTier::Daily, 24],
            '120,000' => [120_000, RefreshTier::Daily, 24],
        ];
    }

    #[Test]
    #[DataProvider('boundaries')]
    public function profiles_above_100000_likes_refresh_daily_and_all_others_every_72_hours(?int $likes, RefreshTier $tier, int $hours): void
    {
        $this->assertSame($tier, RefreshTier::forLikes($likes));
        $this->assertSame($hours, RefreshTier::forLikes($likes)->hours());
    }
}
