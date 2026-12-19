<?php

namespace App\Http\Resources;

use App\Models\Profile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Profile */
class ProfileResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'username' => $this->username,
            'upstream_id' => $this->upstream_id,
            'name' => $this->name,
            'about' => $this->about,
            'avatar_url' => $this->avatar_url,
            'header_url' => $this->header_url,
            'likes' => $this->likes,
            'posts_count' => $this->posts_count,
            'photos_count' => $this->photos_count,
            'videos_count' => $this->videos_count,
            'medias_count' => $this->extra['medias_count'] ?? null,
            'favorites_count' => $this->extra['favorites_count'] ?? null,
            'is_verified' => $this->is_verified,
            'is_performer' => $this->extra['is_performer'] ?? null,
            'joined_at' => $this->joined_at?->toIso8601String(),
            'last_seen_at' => $this->extra['last_seen_at'] ?? null,
            'revision' => $this->revision,
            'refresh' => [
                'last_attempt_at' => $this->last_attempt_at?->toIso8601String(),
                'last_success_at' => $this->last_success_at?->toIso8601String(),
                'last_failure_at' => $this->last_failure_at?->toIso8601String(),
                'last_failure_reason' => $this->last_failure_reason,
                'consecutive_failures' => $this->consecutive_failures,
                'next_refresh_at' => $this->next_refresh_at?->toIso8601String(),
                'pending_since' => $this->refresh_pending_since?->toIso8601String(),
            ],
        ];
    }
}
