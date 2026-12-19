<?php

namespace App\Models;

use Database\Factories\AccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The upstream identity (credentials and rate-limit bucket) used to fetch
 * profiles. Rate limits and isolation apply per account.
 */
class Account extends Model
{
    /** @use HasFactory<AccountFactory> */
    use HasFactory;

    protected $fillable = ['name', 'credential', 'max_concurrency', 'paused_until', 'pause_reason'];

    protected $hidden = ['credential'];

    protected function casts(): array
    {
        return [
            'credential' => 'encrypted',
            'max_concurrency' => 'integer',
            'paused_until' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<Profile, $this> */
    public function profiles(): HasMany
    {
        return $this->hasMany(Profile::class);
    }
}
