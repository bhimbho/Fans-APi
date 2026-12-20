<?php

namespace App\Data;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A validated upstream profile. Only ProfileResponseParser builds these from
 * upstream data; the constructor re-checks the invariants as a backstop.
 * A null optional field means "upstream did not provide it", not "clear it".
 */
final readonly class ProfileData
{
    public function __construct(
        public string $username,
        public int $revision,
        public int $likes,
        public ?string $name = null,
        public ?string $about = null,
        public ?string $avatarUrl = null,
        public ?string $headerUrl = null,
        public ?int $postsCount = null,
        public ?int $photosCount = null,
        public ?int $videosCount = null,
        public ?bool $isVerified = null,
        public ?CarbonImmutable $joinedAt = null,
        public ?int $upstreamId = null,
        public ?int $mediasCount = null,
        public ?int $favoritesCount = null,
        public ?bool $isPerformer = null,
        public ?CarbonImmutable $lastSeenAt = null,
    ) {
        if ($likes < 0) {
            throw new InvalidArgumentException('likes cannot be negative.');
        }

        if ($revision < 1) {
            throw new InvalidArgumentException('revision must be at least 1.');
        }
    }

    /**
     * Columns to write; fields upstream did not provide are left out so stored
     * values stay. The extras are not a column here: ProfileWriter merges extra()
     * key by key into the stored JSON, so a missing extra keeps its stored value too.
     */
    public function columns(): array
    {
        return array_filter([
            'likes' => $this->likes,
            'revision' => $this->revision,
            'name' => $this->name,
            'about' => $this->about,
            'avatar_url' => $this->avatarUrl,
            'header_url' => $this->headerUrl,
            'posts_count' => $this->postsCount,
            'photos_count' => $this->photosCount,
            'videos_count' => $this->videosCount,
            'is_verified' => $this->isVerified,
            'joined_at' => $this->joinedAt,
            'upstream_id' => $this->upstreamId,
        ], fn ($value) => $value !== null);
    }

    /**
     * The allow-listed extras kept in profiles.extra (JSON). Anything else in
     * the payload is deliberately not stored, and the raw body never is.
     *
     * @return array<string, int|bool|string>
     */
    public function extra(): array
    {
        return array_filter([
            'medias_count' => $this->mediasCount,
            'favorites_count' => $this->favoritesCount,
            'is_performer' => $this->isPerformer,
            'last_seen_at' => $this->lastSeenAt?->toIso8601String(),
        ], fn ($value) => $value !== null);
    }
}
