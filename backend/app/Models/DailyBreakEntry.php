<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyBreakEntry extends Model
{
    use HasFactory;

    protected $fillable = [
        'daily_break_schedule_id',
        'user_id',
        'schedule_date',
        'row_order',
        'section',
        'nama',
        'norm_nama',
        'original_nama',
        'username_sip',
        'finger_id',
        'nip',
        'channel',
        'shift_code',
        'original_shift_code',
        'final_schedule_shift',
        'cubicle',
        'break1_start',
        'break1_end',
        'break1_duration',
        'break2_start',
        'break2_end',
        'break2_duration',
        'forecast_break1_start',
        'forecast_break1_end',
        'forecast_break2_start',
        'forecast_break2_end',
        'actual_break1_start',
        'actual_break1_end',
        'actual_break1_duration',
        'actual_break1_status',
        'actual_break1_reason',
        'actual_break2_start',
        'actual_break2_end',
        'actual_break2_duration',
        'actual_break2_status',
        'actual_break2_reason',
        'status_category',
        'is_shift_swapped',
        'is_break_swapped',
        'swapped_with',
        'keterangan',
        'clock_in',
        'clock_out',
        'status_kehadiran',
    ];

    protected function casts(): array
    {
        return [
            'schedule_date'    => 'date:Y-m-d',
            'row_order'        => 'integer',
            'is_shift_swapped' => 'boolean',
            'is_break_swapped' => 'boolean',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(DailyBreakSchedule::class, 'daily_break_schedule_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
