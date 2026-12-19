<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class WorkloadRun extends Model
{
    use HasUlids;

    protected $fillable = ['mode', 'settings', 'started_at', 'finished_at', 'report'];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }
}
