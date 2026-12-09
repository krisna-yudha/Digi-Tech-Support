<?php

use App\Models\CutiKuota;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Normalize kuota cuti tahunan seluruh naker ke 12 hari/tahun dan lengkapi user naker yang belum memiliki kuota.
     */
    public function up(): void
    {
        $tahun = 2026;
        $users = User::with('roles')->get();

        $userByNorm = [];
        foreach ($users as $u) {
            $norm = strtolower(preg_replace('/\s+/', ' ', trim($u->name)));
            if ($norm !== '') {
                $userByNorm[$norm] = $u;
            }
        }

        // 1. Pastikan seluruh record CutiKuota yang ada memiliki hak_cuti = 12 dan user_id tertaut
        $kuotas = CutiKuota::where('tahun', $tahun)->get();
        $kuotaByNorm = [];
        $kuotaByUserId = [];

        foreach ($kuotas as $k) {
            $norm = strtolower(preg_replace('/\s+/', ' ', trim($k->nama)));
            $matchedUser = $k->user_id ? $users->firstWhere('id', $k->user_id) : ($userByNorm[$norm] ?? null);

            $diambil = max(0, (int)$k->cuti_diambil);
            $sisa = max(0, 12 - $diambil);
            $statusLabel = ($sisa <= 2) ? 'CUTI HAMPIR HABIS' : 'SISA CUTI AMAN';

            $k->hak_cuti = 12;
            $k->sisa_cuti = $sisa;
            $k->status_cuti = $statusLabel;
            $k->keterangan = $statusLabel;
            if ($matchedUser) {
                $k->user_id = $matchedUser->id;
                if (!empty(trim((string)$matchedUser->jabatan))) {
                    $k->layanan = trim((string)$matchedUser->jabatan);
                }
                if (!empty(trim((string)$matchedUser->gender)) && empty(trim((string)$k->gender))) {
                    $k->gender = trim((string)$matchedUser->gender);
                }
            }
            $k->save();

            if ($norm !== '') {
                $kuotaByNorm[$norm] = $k;
            }
            if ($k->user_id) {
                $kuotaByUserId[$k->user_id] = $k;
            }
        }

        // 2. Pastikan seluruh naker (Agent, TS, DC, SPV, atau memiliki jabatan) memiliki kuota 12 hari/tahun
        foreach ($users as $u) {
            $isNaker = $u->hasAnyRole(['DC', 'TS', 'Agent', 'SPV']) || !empty(trim((string)$u->jabatan));
            if (!$isNaker) {
                continue;
            }

            $norm = strtolower(preg_replace('/\s+/', ' ', trim($u->name)));
            if (isset($kuotaByUserId[$u->id]) || ($norm !== '' && isset($kuotaByNorm[$norm]))) {
                continue;
            }

            $defaultLayanan = trim((string)$u->jabatan);
            if ($defaultLayanan === '') {
                if ($u->hasRole('DC')) {
                    $defaultLayanan = 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL';
                } elseif ($u->hasRole('TS')) {
                    $defaultLayanan = 'NON CSO - TECHNICAL SUPPORT';
                } elseif ($u->hasRole('SPV')) {
                    $defaultLayanan = 'NON CSO - SUPERVISOR';
                } else {
                    $defaultLayanan = 'CSO INBOUND';
                }
            }

            CutiKuota::create([
                'user_id'             => $u->id,
                'nama'                => trim($u->name),
                'site'                => 'SMG',
                'gender'              => $u->gender ?: null,
                'layanan'             => $defaultLayanan,
                'tahun'               => $tahun,
                'hak_cuti'            => 12,
                'cuti_diambil'        => 0,
                'sisa_cuti'           => 12,
                'status_cuti'         => 'SISA CUTI AMAN',
                'keterangan'          => 'SISA CUTI AMAN',
                'kehadiran_pct'       => 100.00,
                'ketepatan_hadir_pct' => 100.00,
                'total_late_minutes'  => 0,
                'total_ctd'           => 0,
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Tidak membatalkan hak cuti 12 hari agar kuota tahunan tetap konsisten.
    }
};
