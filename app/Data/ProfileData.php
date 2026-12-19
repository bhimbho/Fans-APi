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
    ) {
        if ($likes < 0) {
            throw new InvalidArgumentException('likes cannot be negative.');
        }

        if ($revision < 1) {
            throw new InvalidArgumentException('revision must be at least 1.');
        }
    }

    /** Columns to write; fields upstream did not provide are left out so stored values stay. */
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
        ], fn ($value) => $value !== null);
    }
}
