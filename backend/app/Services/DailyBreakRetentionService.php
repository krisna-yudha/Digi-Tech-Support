<?php

namespace App\Services;

use App\Models\DailyBreakSchedule;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class DailyBreakRetentionService
{
    private const LAST_RUN_CACHE_KEY = 'daily_break_retention_last_ts';

    /**
     * Pindahkan jadwal break ke Queue Sampah (retensi 2 hari sebelum hapus permanen).
     */
    public function moveToTrash(DailyBreakSchedule $schedule, string $source = 'manual', ?int $actorId = null): DailyBreakSchedule
    {
        if ($schedule->trashed()) {
            return $schedule;
        }

        $now = Carbon::now();
        $schedule->trash_source = $source;
        $schedule->trashed_by = $actorId;
        $schedule->purge_after = $now->copy()->addDays(DailyBreakSchedule::RETENTION_TRASH_DAYS);
        $schedule->save();
        $schedule->delete();

        return $schedule->fresh();
    }

    /**
     * Pulihkan jadwal break dari Queue Sampah dan beri jendela retensi aktif baru (10 hari).
     */
    public function restoreFromTrash(DailyBreakSchedule $schedule): DailyBreakSchedule
    {
        $now = Carbon::now();
        $schedule->restore();
        $schedule->trash_source = null;
        $schedule->trashed_by = null;
        $schedule->purge_after = null;
        $schedule->retain_until = $now->copy()->addDays(DailyBreakSchedule::RETENTION_ACTIVE_DAYS);
        $schedule->save();

        return $schedule->fresh();
    }

    /**
     * Hapus permanen file upload dan seluruh data break dari database.
     */
    public function forcePurge(DailyBreakSchedule $schedule): bool
    {
        $filePath = $schedule->file_path;

        $deleted = DB::transaction(function () use ($schedule) {
            $schedule->entries()->delete();
            return (bool)$schedule->forceDelete();
        });

        if ($deleted && $filePath && Storage::disk('local')->exists($filePath)) {
            Storage::disk('local')->delete($filePath);
        }

        return $deleted;
    }

    /**
     * Kosongkan seluruh Queue Sampah secara manual.
     */
    public function emptyTrash(): int
    {
        $count = 0;
        DailyBreakSchedule::onlyTrashed()
            ->orderBy('id')
            ->get()
            ->each(function (DailyBreakSchedule $schedule) use (&$count) {
                if ($this->forcePurge($schedule)) {
                    $count++;
                }
            });

        return $count;
    }

    /**
     * Jalankan siklus retensi lengkap:
     * 1) Data aktif >= 10 hari -> masuk Queue Sampah (2 hari)
     * 2) Data di Queue Sampah >= 2 hari -> dihapus permanen (file & entries)
     *
     * @return array{moved_to_trash: int, purged_permanently: int, executed_at: string}
     */
    public function runRetentionSweep(): array
    {
        $now = Carbon::now();
        $movedToTrash = 0;
        $purgedPermanently = 0;

        // Tahap 1: Jadwal aktif melewati batas retensi 10 hari -> masuk ke Queue Sampah
        $expiredActive = DailyBreakSchedule::query()
            ->where(function ($q) use ($now) {
                $q->where('retain_until', '<=', $now)
                    ->orWhere(function ($sub) use ($now) {
                        $sub->whereNull('retain_until')
                            ->where('created_at', '<=', $now->copy()->subDays(DailyBreakSchedule::RETENTION_ACTIVE_DAYS));
                    });
            })
            ->orderBy('id')
            ->get();

        foreach ($expiredActive as $schedule) {
            $this->moveToTrash($schedule, 'auto_retention', null);
            $movedToTrash++;
        }

        // Tahap 2: Item dalam Queue Sampah melewati 2 hari -> hapus permanen file + data break
        $expiredTrash = DailyBreakSchedule::onlyTrashed()
            ->where(function ($q) use ($now) {
                $q->where('purge_after', '<=', $now)
                    ->orWhere(function ($sub) use ($now) {
                        $sub->whereNull('purge_after')
                            ->where('deleted_at', '<=', $now->copy()->subDays(DailyBreakSchedule::RETENTION_TRASH_DAYS));
                    });
            })
            ->orderBy('id')
            ->get();

        foreach ($expiredTrash as $trashedSchedule) {
            if ($this->forcePurge($trashedSchedule)) {
                $purgedPermanently++;
            }
        }

        Cache::forever(self::LAST_RUN_CACHE_KEY, $now->timestamp);

        return [
            'moved_to_trash'     => $movedToTrash,
            'purged_permanently' => $purgedPermanently,
            'executed_at'        => $now->toIso8601String(),
        ];
    }

    /**
     * Jalankan sweep otomatis secara berkala saat endpoint diakses agar tetap berjalan
     * meskipun scheduler cron sistem tidak aktif di lingkungan Windows/XAMPP.
     */
    public function runRetentionSweepIfDue(int $cooldownSeconds = 600): ?array
    {
        $nowTs = Carbon::now()->timestamp;
        $lastTs = Cache::get(self::LAST_RUN_CACHE_KEY);

        if ($lastTs !== null && abs($nowTs - (int)$lastTs) < $cooldownSeconds) {
            return null;
        }

        return $this->runRetentionSweep();
    }
}
