<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentAuxLog extends Model
{
    protected $fillable = [
        'user_id',
        'client_log_id',
        'date_key',
        'bucket_key',
        'label',
        'quota_minutes',
        'used_seconds',
        'remaining_seconds',
        'was_overtime',
        'started_at_wib',
        'ended_at_wib',
    ];

    protected $casts = [
        'quota_minutes' => 'integer',
        'used_seconds' => 'integer',
        'remaining_seconds' => 'integer',
        'was_overtime' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
