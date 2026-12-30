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
    ];

    protected $casts = [
        'buckets_json' => 'array',
        'sound_enabled' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
