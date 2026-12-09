<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CutiRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'nama',
        'layanan',
        'request_type',
        'start_date',
        'end_date',
        'dates_requested',
        'dates_approved',
        'total_days',
        'alasan',
        'kehadiran_pct',
        'ketepatan_hadir_pct',
        'late_minutes',
        'status',
        'switch_notes',
        'approved_by',
        'approved_at',
        'company_approved',
        'company_approved_at',
        'company_approved_by',
        'company_notes',
    ];

    protected function casts(): array
    {
        return [
            'start_date'          => 'date',
            'end_date'            => 'date',
            'dates_requested'     => 'array',
            'dates_approved'      => 'array',
            'total_days'          => 'integer',
            'kehadiran_pct'       => 'float',
            'ketepatan_hadir_pct' => 'float',
            'late_minutes'        => 'integer',
            'approved_at'         => 'datetime',
            'company_approved'    => 'boolean',
            'company_approved_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function companyApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'company_approved_by');
    }
}
