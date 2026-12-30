<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class DailyBreakSchedule extends Model
{
    use HasFactory;
    use SoftDeletes;

    public const RETENTION_ACTIVE_DAYS = 10;
    public const RETENTION_TRASH_DAYS = 2;

    protected $fillable = [
        'title',
        'schedule_date',
        'tahun',
        'bulan',
        'day_num',
        'site',
        'source_sheet',
        'original_filename',
        'file_path',
        'mime_type',
        'file_size',
        'notes',
        'total_nakers_count',
        'on_duty_count',
        'tukar_shift_count',
        'tukar_break_count',
        'off_leave_count',
        'sheets_data',
        'summary_meta',
        'uploaded_by',
        'retain_until',
        'trash_source',
        'trashed_by',
        'purge_after',
    ];

    protected function casts(): array
    {
        return [
            'schedule_date'      => 'date:Y-m-d',
            'tahun'              => 'integer',
            'bulan'              => 'integer',
            'day_num'            => 'integer',
            'file_size'          => 'integer',
            'total_nakers_count' => 'integer',
            'on_duty_count'      => 'integer',
            'tukar_shift_count'  => 'integer',
            'tukar_break_count'  => 'integer',
            'off_leave_count'    => 'integer',
            'sheets_data'        => 'array',
            'summary_meta'       => 'array',
            'retain_until'       => 'datetime',
            'purge_after'        => 'datetime',
            'deleted_at'         => 'datetime',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function trashedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'trashed_by');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(DailyBreakEntry::class, 'daily_break_schedule_id');
    }
}
