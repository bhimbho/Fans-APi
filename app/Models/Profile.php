<?php

namespace App\Models;

use Database\Factories\ProfileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Searchable;

class Profile extends Model
{
    /** @use HasFactory<ProfileFactory> */
    use HasFactory;

    /*
     * Scout with the database engine: search runs ILIKE over these columns.
     * Writes go through query-builder updates (ProfileWriter), so no model
     * events fire; there is no separate index to keep in sync anyway.
     */
    use Searchable;

    protected $fillable = [
        'account_id', 'username', 'upstream_id', 'name', 'about', 'avatar_url', 'header_url',
        'posts_count', 'photos_count', 'videos_count', 'likes', 'is_verified',
        'joined_at', 'extra', 'revision', 'last_attempt_at', 'last_success_at',
        'last_failure_at', 'last_failure_reason', 'consecutive_failures',
        'next_refresh_at', 'refresh_pending_since',
    ];

    protected function casts(): array
    {
        return [
            'upstream_id' => 'integer',
            'posts_count' => 'integer',
            'photos_count' => 'integer',
            'videos_count' => 'integer',
            'likes' => 'integer',
            'revision' => 'integer',
            'is_verified' => 'boolean',
            'joined_at' => 'immutable_datetime',
            'extra' => 'array',
            'last_attempt_at' => 'immutable_datetime',
            'last_success_at' => 'immutable_datetime',
            'last_failure_at' => 'immutable_datetime',
            'consecutive_failures' => 'integer',
            'next_refresh_at' => 'immutable_datetime',
            'refresh_pending_since' => 'immutable_datetime',
        ];
    }

    /** @return array<string, mixed> */
    public function toSearchableArray(): array
    {
        return [
            'username' => $this->username,
            'name' => $this->name,
            'about' => $this->about,
        ];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return HasMany<RefreshAttempt, $this> */
    public function attempts(): HasMany
    {
        return $this->hasMany(RefreshAttempt::class);
    }
}
