<?php

namespace Tests\Unit\Parsing;

use App\Data\FetchResponse;
use App\Data\ProfileData;
use App\Exceptions\Upstream\MalformedResponse;
use App\Parsing\ProfileResponseParser;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ProfileResponseParserTest extends TestCase
{
    private static function fixture(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2)."/Fixtures/upstream/{$name}.json");
    }

    private function parse(string $body, string $username = 'madison420ivy', ?int $observedRevision = null): ProfileData
    {
        return ProfileResponseParser::default()->parse(
            new FetchResponse(200, $body, 5, observedRevision: $observedRevision),
            $username,
        );
    }

    /** @return array<string, array{string, int, int}> */
    public static function validResponses(): array
    {
        return [
            'old format (top-level likes)' => ['old_format', 120000, 10],
            'new format (profile.likes)' => ['new_format', 121000, 11],
            'explicit zero likes is valid' => ['zero_likes', 0, 12],
            'both fields present and agreeing' => ['both_fields_agree', 121000, 11],
        ];
    }

    #[Test]
    #[DataProvider('validResponses')]
    public function it_accepts_valid_responses(string $fixture, int $likes, int $revision): void
    {
        $data = $this->parse(self::fixture($fixture));

        $this->assertSame($likes, $data->likes);
        $this->assertSame($revision, $data->revision);
    }

    /** @return array<string, array{string}> */
    public static function malformedFixtures(): array
    {
        return [
            'missing likes' => ['missing_likes'],
            'negative likes' => ['negative_likes'],
            'non-numeric likes' => ['non_numeric_likes'],
            'numeric string likes (strict)' => ['numeric_string_likes'],
            'float likes' => ['float_likes'],
            'null likes' => ['null_likes'],
            'both fields present and disagreeing' => ['both_fields_disagree'],
            'JSON array instead of an object' => ['not_an_object'],
            'invalid JSON' => ['invalid_json'],
        ];
    }

    #[Test]
    #[DataProvider('malformedFixtures')]
    public function it_rejects_malformed_fixtures(string $fixture): void
    {
        $this->expectException(MalformedResponse::class);

        $this->parse(self::fixture($fixture));
    }

    /** @return array<string, array{string}> */
    public static function malformedBodies(): array
    {
        return [
            'empty body' => [''],
            'whitespace body' => ['   '],
            'missing revision' => ['{"likes": 5}'],
            'zero revision' => ['{"likes": 5, "revision": 0}'],
            'negative revision' => ['{"likes": 5, "revision": -1}'],
            'string revision' => ['{"likes": 5, "revision": "11"}'],
            'float revision' => ['{"likes": 5, "revision": 11.5}'],
            'profile is not an object' => ['{"profile": 5, "revision": 11}'],
            'profile object without likes' => ['{"profile": {"name": "x"}, "revision": 11}'],
            'likes as a boolean' => ['{"likes": true, "revision": 11}'],
        ];
    }

    #[Test]
    #[DataProvider('malformedBodies')]
    public function it_rejects_malformed_bodies(string $body): void
    {
        $this->expectException(MalformedResponse::class);

        $this->parse($body);
    }

    #[Test]
    public function it_rejects_a_body_over_one_megabyte_before_decoding_it(): void
    {
        $this->expectException(MalformedResponse::class);
        $this->expectExceptionMessage('too large');

        $this->parse('{"likes": 5, "revision": 11, "pad": "'.str_repeat('x', 1024 * 1024).'"}');
    }

    #[Test]
    public function it_rejects_a_profile_for_a_different_username(): void
    {
        $this->expectException(MalformedResponse::class);
        $this->expectExceptionMessage('username');

        $this->parse(self::fixture('new_format'), username: 'someone-else');
    }

    #[Test]
    public function the_username_comparison_ignores_case(): void
    {
        $this->assertSame(121000, $this->parse(self::fixture('new_format'), username: 'Madison420Ivy')->likes);
    }

    #[Test]
    public function it_maps_the_other_profile_fields(): void
    {
        $data = $this->parse(self::fixture('new_format'));

        $this->assertSame('madison420ivy', $data->username);
        $this->assertSame('Madison Ivy', $data->name);
        $this->assertSame('Fixture profile used by the fake upstream.', $data->about);
        $this->assertSame('https://example.test/avatars/madison420ivy.jpg', $data->avatarUrl);
        $this->assertSame('https://example.test/headers/madison420ivy.jpg', $data->headerUrl);
        $this->assertSame(2104, $data->postsCount);
        $this->assertSame(1830, $data->photosCount);
        $this->assertSame(274, $data->videosCount);
        $this->assertTrue($data->isVerified);
        $this->assertEquals(CarbonImmutable::parse('2019-03-14T00:00:00+00:00'), $data->joinedAt);
    }

    #[Test]
    public function optional_fields_with_the_wrong_type_are_left_out_rather_than_guessed(): void
    {
        $data = $this->parse('{"likes": 5, "revision": 11, "name": 42, "postsCount": "many", "isVerified": "yes", "joinDate": "not a date"}');

        $this->assertSame(5, $data->likes);
        $this->assertNull($data->name);
        $this->assertNull($data->postsCount);
        $this->assertNull($data->isVerified);
        $this->assertNull($data->joinedAt);
    }

    #[Test]
    public function the_onlyfans_format_reads_likes_from_favorited_count_and_uses_the_observed_revision(): void
    {
        $data = $this->parse(self::fixture('onlyfans_profile'), observedRevision: 1766130000000);

        $this->assertSame(121000, $data->likes);
        $this->assertSame(1766130000000, $data->revision);
        $this->assertSame(2104, $data->postsCount);
    }

    #[Test]
    public function the_onlyfans_format_needs_an_observed_revision(): void
    {
        $this->expectException(MalformedResponse::class);
        $this->expectExceptionMessage('revision');

        $this->parse(self::fixture('onlyfans_profile'));
    }

    #[Test]
    public function an_upstream_revision_takes_precedence_over_the_observed_one(): void
    {
        $data = $this->parse(self::fixture('new_format'), observedRevision: 1766130000000);

        $this->assertSame(11, $data->revision);
    }

    #[Test]
    public function it_rejects_a_nested_profile_that_names_a_different_user(): void
    {
        $this->expectException(MalformedResponse::class);
        $this->expectExceptionMessage('username');

        $this->parse(json_encode(['revision' => 11, 'profile' => ['username' => 'someone-else', 'likes' => 121000]]));
    }

    #[Test]
    public function a_nested_username_that_matches_is_accepted(): void
    {
        $data = $this->parse(json_encode(['username' => 'madison420ivy', 'revision' => 11, 'profile' => ['username' => 'Madison420ivy', 'likes' => 121000]]));

        $this->assertSame(121000, $data->likes);
    }

    #[Test]
    public function the_real_payload_keeps_its_upstream_id_and_the_allow_listed_extras(): void
    {
        $data = $this->parse(self::fixture('onlyfans_profile'), observedRevision: 1_797_000_000_000);

        $this->assertSame(15585607, $data->upstreamId);
        $this->assertSame(2104, $data->mediasCount);
        $this->assertSame(3, $data->favoritesCount);
        $this->assertTrue($data->isPerformer);
        $this->assertNull($data->lastSeenAt, 'lastSeen is null in the fixture');
        $this->assertSame(['medias_count' => 2104, 'favorites_count' => 3, 'is_performer' => true], $data->extra());
    }

    #[Test]
    public function extras_with_the_wrong_type_are_left_out(): void
    {
        $data = $this->parse(json_encode([
            'username' => 'madison420ivy', 'revision' => 11, 'likes' => 5,
            'id' => 'not-a-number', 'mediasCount' => -1, 'isPerformer' => 'yes', 'lastSeen' => '2026-12-01T10:00:00+00:00',
        ]));

        $this->assertNull($data->upstreamId);
        $this->assertSame(['last_seen_at' => '2026-12-01T10:00:00+00:00'], $data->extra());
    }
}
