<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentAuxState extends Model
{
    protected $fillable = [
        'user_id',
        'date_key',
        'buckets_json',
        'sound_enabled',
        'push_sent_json',
    ];

    protected $casts = [
        'buckets_json' => 'array',
        'sound_enabled' => 'boolean',
        'push_sent_json' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
