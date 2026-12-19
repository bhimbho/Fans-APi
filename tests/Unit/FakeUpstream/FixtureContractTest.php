<?php

namespace Tests\Unit\FakeUpstream;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pins the fixtures to the values the task brief specifies, so later tests
 * can rely on them without re-checking.
 */
class FixtureContractTest extends TestCase
{
    private function fixture(string $name): mixed
    {
        $path = dirname(__DIR__, 2)."/Fixtures/upstream/{$name}.json";
        $this->assertFileExists($path);

        return json_decode((string) file_get_contents($path), true);
    }

    #[Test]
    public function the_old_format_has_top_level_likes_120000_at_revision_10(): void
    {
        $data = $this->fixture('old_format');

        $this->assertSame(120000, $data['likes']);
        $this->assertSame(10, $data['revision']);
        $this->assertArrayNotHasKey('profile', $data);
    }

    #[Test]
    public function the_new_format_has_nested_likes_121000_at_revision_11(): void
    {
        $data = $this->fixture('new_format');

        $this->assertSame(121000, $data['profile']['likes']);
        $this->assertSame(11, $data['revision']);
        $this->assertArrayNotHasKey('likes', $data);
    }

    #[Test]
    public function the_invalid_likes_fixtures_carry_the_value_their_name_says(): void
    {
        $this->assertArrayNotHasKey('likes', $this->fixture('missing_likes'));
        $this->assertArrayNotHasKey('profile', $this->fixture('missing_likes'));
        $this->assertSame(0, $this->fixture('zero_likes')['profile']['likes']);
        $this->assertSame(-5, $this->fixture('negative_likes')['profile']['likes']);
        $this->assertSame('abc', $this->fixture('non_numeric_likes')['profile']['likes']);
        $this->assertSame('121000', $this->fixture('numeric_string_likes')['profile']['likes']);
        $this->assertSame(12.5, $this->fixture('float_likes')['profile']['likes']);
        $this->assertNull($this->fixture('null_likes')['profile']['likes']);
    }

    #[Test]
    public function the_both_fields_fixtures_agree_and_disagree_as_named(): void
    {
        $agree = $this->fixture('both_fields_agree');
        $disagree = $this->fixture('both_fields_disagree');

        $this->assertSame($agree['likes'], $agree['profile']['likes']);
        $this->assertNotSame($disagree['likes'], $disagree['profile']['likes']);
    }

    #[Test]
    public function the_broken_body_fixtures_are_not_json_objects(): void
    {
        $this->assertSame([1, 2, 3], $this->fixture('not_an_object'));
        $this->assertNull($this->fixture('invalid_json'));
    }
}
