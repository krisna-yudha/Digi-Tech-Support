<?php

use App\Models\DailyBreakEntry;
use App\Models\DailyBreakSchedule;
use App\Services\DailyBreakImportService;
use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('daily_break_schedules') || !Schema::hasTable('daily_break_entries')) {
            return;
        }

        /** @var DailyBreakImportService $breakService */
        $breakService = app(DailyBreakImportService::class);
        $schedules = DailyBreakSchedule::orderBy('id')->get();

        foreach ($schedules as $schedule) {
            $dateStr = $schedule->schedule_date instanceof Carbon
                ? $schedule->schedule_date->format('Y-m-d')
                : trim((string)$schedule->schedule_date);

            if ($schedule->file_path && Storage::disk('local')->exists($schedule->file_path)) {
                try {
                    $fullPath = Storage::disk('local')->path($schedule->file_path);
                    $ext = strtolower(pathinfo((string)($schedule->original_filename ?: $schedule->file_path), PATHINFO_EXTENSION) ?: 'xlsx');
                    if ($ext === 'txt') {
                        $ext = 'csv';
                    }

                    $parsed = $breakService->parseSpreadsheet(
                        $fullPath,
                        $ext,
                        $dateStr ?: null,
                        $schedule->original_filename
                    );

                    $schedule->fill([
                        'total_nakers_count' => (int)$parsed['total_nakers_count'],
                        'on_duty_count'      => (int)$parsed['on_duty_count'],
                        'tukar_shift_count'  => (int)$parsed['tukar_shift_count'],
                        'tukar_break_count'  => (int)$parsed['tukar_break_count'],
                        'off_leave_count'    => (int)$parsed['off_leave_count'],
                        'summary_meta'       => $parsed['summary_meta'] ?? $schedule->summary_meta,
                    ])->save();

                    $breakService->persistEntries($schedule, $parsed['entries']);
                    continue;
                } catch (\Throwable) {
                    // Fallback pembersihan di bawah bila file gagal dibaca
                }
            }

            // Fallback bila file asli tidak ditemukan: bersihkan false positive Tukar Shift (shift sama tanpa catatan tukar)
            $entries = DailyBreakEntry::where('daily_break_schedule_id', $schedule->id)->get();
            $changed = false;
            foreach ($entries as $entry) {
                if (!$entry->is_shift_swapped) {
                    continue;
                }
                $ketUpper = strtoupper((string)($entry->keterangan ?? ''));
                $hasNote = str_contains($ketUpper, 'TUKAR SHIFT')
                    || str_contains($ketUpper, 'SWAP SHIFT')
                    || str_contains($ketUpper, 'GANTI SHIFT');
                $orig = strtoupper(trim((string)($entry->original_shift_code ?? '')));
                $curr = strtoupper(trim((string)($entry->shift_code ?? '')));

                if (!$hasNote && $orig !== '' && $curr !== '' && $orig === $curr) {
                    $entry->is_shift_swapped = false;
                    $entry->swapped_with = null;
                    $entry->save();
                    $changed = true;
                }
            }

            if ($changed) {
                $schedule->tukar_shift_count = $entries->where('is_shift_swapped', true)->count();
                $schedule->save();
            }
        }
    }

    public function down(): void
    {
        // Penyesuaian non-destruktif; tidak perlu rollback kolom.
    }
};
