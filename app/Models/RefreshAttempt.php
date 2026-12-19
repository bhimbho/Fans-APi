<?php

namespace App\Models;

use App\Enums\RefreshOutcome;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One upstream HTTP call and what actually came of it. */
class RefreshAttempt extends Model
{
    public const null UPDATED_AT = null;

    protected $fillable = [
        'profile_id', 'account_id', 'job_uuid', 'job_attempt', 'attempt_no', 'handler',
        'outcome', 'http_status', 'revision', 'likes', 'duration_ms', 'peak_memory_kb', 'error',
    ];

    protected function casts(): array
    {
        return [
            'outcome' => RefreshOutcome::class,
            'job_attempt' => 'integer',
            'attempt_no' => 'integer',
            'http_status' => 'integer',
            'revision' => 'integer',
            'likes' => 'integer',
            'duration_ms' => 'integer',
            'peak_memory_kb' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Profile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }
}
