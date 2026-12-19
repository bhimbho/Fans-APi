<?php

namespace Tests\Unit\Parsing;

use App\Data\ProfileData;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The DTO's own invariants: a backstop behind the parser. */
class ProfileDataTest extends TestCase
{
    #[Test]
    public function zero_likes_is_allowed(): void
    {
        $this->assertSame(0, (new ProfileData(username: 'a', revision: 1, likes: 0))->likes);
    }

    #[Test]
    public function negative_likes_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ProfileData(username: 'a', revision: 1, likes: -1);
    }

    #[Test]
    public function a_revision_below_one_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ProfileData(username: 'a', revision: 0, likes: 1);
    }
}
