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
            'name' => $this->name,
            'about' => $this->about,
            'likes' => $this->likes,
            'revision' => $this->revision,
            'posts_count' => $this->posts_count,
            'is_verified' => $this->is_verified,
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
