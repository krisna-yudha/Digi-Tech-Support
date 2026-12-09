<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CutiKuota extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'nama',
        'site',
        'gender',
        'layanan',
        'finger_id',
        'team_leader',
        'join_date',
        'is_below_min_tenure',
        'custom_hak_cuti',
        'tahun',
        'hak_cuti',
        'cuti_diambil',
        'sisa_cuti',
        'status_cuti',
        'keterangan',
        'kehadiran_pct',
        'ketepatan_hadir_pct',
        'total_late_minutes',
        'total_ctd',
        'monthly_usage',
    ];

    protected function casts(): array
    {
        return [
            'join_date'           => 'date:Y-m-d',
            'is_below_min_tenure' => 'boolean',
            'custom_hak_cuti'     => 'integer',
            'hak_cuti'            => 'integer',
            'cuti_diambil'        => 'integer',
            'sisa_cuti'           => 'integer',
            'kehadiran_pct'       => 'float',
            'ketepatan_hadir_pct' => 'float',
            'total_late_minutes'  => 'integer',
            'total_ctd'           => 'integer',
            'monthly_usage'       => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
