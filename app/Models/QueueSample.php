<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One snapshot of the refresh queue during a workload run. */
class QueueSample extends Model
{
    public $timestamps = false;

    protected $fillable = ['run_id', 'sampled_at', 'waiting', 'delayed_due', 'delayed_total', 'reserved', 'oldest_waiting_age_ms', 'oldest_waiting_age_ms_by_account'];

    protected function casts(): array
    {
        return [
            'sampled_at' => 'immutable_datetime',
            'waiting' => 'integer',
            'delayed_due' => 'integer',
            'delayed_total' => 'integer',
            'reserved' => 'integer',
            'oldest_waiting_age_ms' => 'integer',
            'oldest_waiting_age_ms_by_account' => 'array',
        ];
    }
}
