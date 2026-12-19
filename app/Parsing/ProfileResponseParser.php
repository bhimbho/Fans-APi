<?php

namespace App\Parsing;

use App\Data\FetchResponse;
use App\Data\ProfileData;
use App\Exceptions\Upstream\MalformedResponse;
use App\Parsing\Formats\NestedProfileFormat;
use App\Parsing\Formats\OnlyFansFormat;
use App\Parsing\Formats\PayloadFormat;
use App\Parsing\Formats\TopLevelFormat;
use Carbon\CarbonImmutable;
use JsonException;
use Throwable;

/**
 * The boundary: raw upstream bytes in, a validated ProfileData out, or a
 * MalformedResponse. Nothing after this reads raw arrays, so there are no
 * silent defaults (the original bug).
 */
final readonly class ProfileResponseParser
{
    public const int MAX_BODY_BYTES = 1024 * 1024;

    /** @param  list<PayloadFormat>  $formats  Tried in order; the first that supports the payload wins. */
    public function __construct(private array $formats) {}

    public static function default(): self
    {
        return new self([new NestedProfileFormat, new TopLevelFormat, new OnlyFansFormat]);
    }

    public function parse(FetchResponse $response, string $username): ProfileData
    {
        $payload = $this->decode($response->body);

        if (array_key_exists('profile', $payload) && ! is_array($payload['profile'])) {
            throw new MalformedResponse('profile is not an object', 200);
        }

        $this->assertLikesAgree($payload);
        $this->assertUsername($payload, $username);

        $format = $this->formatFor($payload);

        return new ProfileData(...[
            'username' => strtolower($username),
            'revision' => $this->revision($format->revision($payload), $response->observedRevision),
            'likes' => $this->likes($format->likes($payload)),
            ...$this->optionalFields($payload),
        ]);
    }

    /** @return array<string, mixed> */
    private function decode(string $body): array
    {
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw new MalformedResponse('body too large ('.strlen($body).' bytes)', 200);
        }

        if (trim($body) === '') {
            throw new MalformedResponse('empty body', 200);
        }

        try {
            $payload = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new MalformedResponse('invalid JSON: '.$e->getMessage(), 200);
        }

        if (! is_array($payload) || array_is_list($payload)) {
            throw new MalformedResponse('body is not a JSON object', 200);
        }

        return $payload;
    }

    /** @param  array<string, mixed>  $payload */
    private function assertLikesAgree(array $payload): void
    {
        $nested = $payload['profile'] ?? null;

        if (array_key_exists('likes', $payload) && is_array($nested) && array_key_exists('likes', $nested)
            && $payload['likes'] !== $nested['likes']) {
            throw new MalformedResponse('likes and profile.likes disagree', 200);
        }
    }

    /**
     * Every place a supported format names the user must name the one asked
     * for: the top level, and the nested profile the new format reads from.
     *
     * @param  array<string, mixed>  $payload
     */
    private function assertUsername(array $payload, string $username): void
    {
        $reported = [$payload['username'] ?? null, is_array($payload['profile'] ?? null) ? ($payload['profile']['username'] ?? null) : null];

        foreach ($reported as $name) {
            if ($name !== null && (! is_string($name) || strcasecmp($name, $username) !== 0)) {
                throw new MalformedResponse('username mismatch: asked for '.$username.', got '.(is_string($name) ? $name : get_debug_type($name)), 200);
            }
        }
    }

    /** @param  array<string, mixed>  $payload */
    private function formatFor(array $payload): PayloadFormat
    {
        foreach ($this->formats as $format) {
            if ($format->supports($payload)) {
                return $format;
            }
        }

        throw new MalformedResponse('missing likes', 200);
    }

    private function likes(mixed $likes): int
    {
        if (! is_int($likes) || $likes < 0) {
            throw new MalformedResponse('likes must be a non-negative integer, got '.get_debug_type($likes), 200);
        }

        return $likes;
    }

    private function revision(mixed $revision, ?int $observed): int
    {
        if ($revision === null) {
            return $observed ?? throw new MalformedResponse('missing revision', 200);
        }

        if (! is_int($revision) || $revision < 1) {
            throw new MalformedResponse('revision must be a positive integer, got '.get_debug_type($revision), 200);
        }

        return $revision;
    }

    /**
     * Optional fields are taken only when they have the expected type. A wrong
     * type is left out (null), so the stored value is kept rather than guessed.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function optionalFields(array $payload): array
    {
        $fields = $payload + (is_array($payload['profile'] ?? null) ? $payload['profile'] : []);
        $string = fn (string $key) => is_string($fields[$key] ?? null) ? $fields[$key] : null;
        $count = fn (string $key) => is_int($fields[$key] ?? null) && $fields[$key] >= 0 ? $fields[$key] : null;

        return [
            'name' => $string('name'),
            'about' => $string('about'),
            'avatarUrl' => $string('avatar'),
            'headerUrl' => $string('header'),
            'postsCount' => $count('postsCount'),
            'photosCount' => $count('photosCount'),
            'videosCount' => $count('videosCount'),
            'isVerified' => is_bool($fields['isVerified'] ?? null) ? $fields['isVerified'] : null,
            'joinedAt' => $this->date($string('joinDate')),
            'upstreamId' => is_int($fields['id'] ?? null) && $fields['id'] > 0 ? $fields['id'] : null,
            'mediasCount' => $count('mediasCount'),
            'favoritesCount' => $count('favoritesCount'),
            'isPerformer' => is_bool($fields['isPerformer'] ?? null) ? $fields['isPerformer'] : null,
            'lastSeenAt' => $this->date($string('lastSeen')),
        ];
    }

    private function date(?string $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
