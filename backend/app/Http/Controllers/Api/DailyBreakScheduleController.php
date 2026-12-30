<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CutiKuota;
use App\Models\DailyBreakEntry;
use App\Models\DailyBreakSchedule;
use App\Models\User;
use App\Services\CutiRuleService;
use App\Services\DailyBreakImportService;
use App\Services\DailyBreakRetentionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DailyBreakScheduleController extends Controller
{
    public function __construct(
        private DailyBreakImportService $breakService,
        private CutiRuleService $ruleService,
        private DailyBreakRetentionService $retentionService,
    ) {}

    private function isManager(?User $user): bool
    {
        return $user && ($user->hasRole('DC') || $user->hasRole('SPV') || $user->hasRole('Admin'));
    }

    private function formatScheduleHeader(DailyBreakSchedule $schedule): array
    {
        $now = Carbon::now();
        $dateStr = $schedule->schedule_date instanceof Carbon
            ? $schedule->schedule_date->format('Y-m-d')
            : (string)$schedule->schedule_date;
        $dateLabel = $dateStr ? Carbon::parse($dateStr)->locale('id')->translatedFormat('l, d F Y') : '-';
        $monthName = (DailyBreakImportService::MONTH_NAMES_ID[$schedule->bulan] ?? $schedule->bulan) . ' ' . $schedule->tahun;

        $retainUntil = $schedule->retain_until
            ?: ($schedule->created_at ? $schedule->created_at->copy()->addDays(DailyBreakSchedule::RETENTION_ACTIVE_DAYS) : null);
        $retentionHoursLeft = ($retainUntil && !$schedule->trashed())
            ? max(0, (int)ceil(max(0, $now->diffInSeconds($retainUntil, false)) / 3600))
            : null;
        $retentionDaysLeft = $retentionHoursLeft !== null
            ? (int)ceil($retentionHoursLeft / 24)
            : null;

        $isTrashed = $schedule->trashed();
        $purgeAfter = $schedule->purge_after;
        $trashHoursLeft = ($isTrashed && $purgeAfter)
            ? max(0, (int)ceil(max(0, $now->diffInSeconds($purgeAfter, false)) / 3600))
            : null;

        return [
            'id'                   => $schedule->id,
            'title'                => $schedule->title,
            'schedule_date'        => $dateStr,
            'date_label'           => $dateLabel,
            'tahun'                => (int)$schedule->tahun,
            'bulan'                => (int)$schedule->bulan,
            'day_num'              => (int)$schedule->day_num,
            'month_name'           => $monthName,
            'site'                 => $schedule->site,
            'source_sheet'         => $schedule->source_sheet,
            'original_filename'    => $schedule->original_filename,
            'mime_type'            => $schedule->mime_type,
            'file_size'            => (int)($schedule->file_size ?? 0),
            'has_file'             => (bool)($schedule->file_path && Storage::disk('local')->exists($schedule->file_path)),
            'notes'                => $schedule->notes,
            'total_nakers_count'   => (int)$schedule->total_nakers_count,
            'on_duty_count'        => (int)$schedule->on_duty_count,
            'tukar_shift_count'    => (int)$schedule->tukar_shift_count,
            'tukar_break_count'    => (int)$schedule->tukar_break_count,
            'off_leave_count'      => (int)$schedule->off_leave_count,
            'summary_meta'         => $schedule->summary_meta ?? null,
            'uploader_name'        => $schedule->uploader?->name ?? 'Desk Control',
            'retain_until'         => $retainUntil?->toIso8601String(),
            'retention_days_left'  => $retentionDaysLeft,
            'retention_hours_left' => $retentionHoursLeft,
            'is_trashed'           => $isTrashed,
            'trash_source'         => $schedule->trash_source,
            'trashed_by_name'      => $isTrashed
                ? ($schedule->trashed_by
                    ? ($schedule->trashedByUser?->name ?? 'Desk Control')
                    : ($schedule->trash_source === 'auto_retention' ? 'Sistem Retensi (10 Hari)' : 'Sistem'))
                : null,
            'deleted_at'           => $schedule->deleted_at?->toIso8601String(),
            'purge_after'          => $purgeAfter?->toIso8601String(),
            'trash_hours_left'     => $trashHoursLeft,
            'created_at'           => $schedule->created_at?->toIso8601String(),
            'updated_at'           => $schedule->updated_at?->toIso8601String(),
        ];
    }

    private function formatEntryRow(DailyBreakEntry $e): array
    {
        $dateStr = $e->schedule_date instanceof Carbon
            ? $e->schedule_date->format('Y-m-d')
            : (string)$e->schedule_date;

        return [
            'id'                     => $e->id,
            'daily_break_schedule_id'=> $e->daily_break_schedule_id,
            'user_id'                => $e->user_id,
            'schedule_date'          => $dateStr,
            'row_order'              => (int)$e->row_order,
            'section'                => $e->section,
            'nama'                   => $e->nama,
            'norm_nama'              => $e->norm_nama,
            'original_nama'          => $e->original_nama,
            'username_sip'           => $e->username_sip,
            'finger_id'              => $e->finger_id,
            'nip'                    => $e->nip,
            'channel'                => $e->channel,
            'shift_code'             => $e->shift_code,
            'original_shift_code'    => $e->original_shift_code,
            'final_schedule_shift'   => $e->final_schedule_shift,
            'cubicle'                => $e->cubicle,
            'break1_start'           => $e->break1_start,
            'break1_end'             => $e->break1_end,
            'break1_duration'        => $e->break1_duration,
            'break2_start'           => $e->break2_start,
            'break2_end'             => $e->break2_end,
            'break2_duration'        => $e->break2_duration,
            'forecast_break1_start'  => $e->forecast_break1_start,
            'forecast_break1_end'    => $e->forecast_break1_end,
            'forecast_break2_start'  => $e->forecast_break2_start,
            'forecast_break2_end'    => $e->forecast_break2_end,
            'actual_break1_start'    => $e->actual_break1_start,
            'actual_break1_end'      => $e->actual_break1_end,
            'actual_break1_duration' => $e->actual_break1_duration,
            'actual_break1_status'   => $e->actual_break1_status,
            'actual_break1_reason'   => $e->actual_break1_reason,
            'actual_break2_start'    => $e->actual_break2_start,
            'actual_break2_end'      => $e->actual_break2_end,
            'actual_break2_duration' => $e->actual_break2_duration,
            'actual_break2_status'   => $e->actual_break2_status,
            'actual_break2_reason'   => $e->actual_break2_reason,
            'status_category'        => $e->status_category,
            'is_shift_swapped'       => (bool)$e->is_shift_swapped,
            'is_break_swapped'       => (bool)$e->is_break_swapped,
            'swapped_with'           => $e->swapped_with,
            'keterangan'             => $e->keterangan,
            'clock_in'               => $e->clock_in,
            'clock_out'              => $e->clock_out,
            'status_kehadiran'       => $e->status_kehadiran,
        ];
    }

    /**
     * Daftar arsip jadwal break harian yang telah di-upload DC.
     */
    public function index(Request $request): JsonResponse
    {
        if (!$this->isManager($request->user())) {
            return response()->json(['message' => 'Hanya Desk Control (DC), SPV, atau Admin yang dapat mengakses arsip jadwal break.'], 403);
        }

        $this->retentionService->runRetentionSweepIfDue();

        $query = DailyBreakSchedule::with('uploader:id,name,email,jabatan');

        if ($request->filled('tahun')) {
            $query->where('tahun', (int)$request->input('tahun'));
        }
        if ($request->filled('bulan')) {
            $query->where('bulan', (int)$request->input('bulan'));
        }
        if ($request->filled('date')) {
            $query->whereDate('schedule_date', trim((string)$request->input('date')));
        }
        if ($request->filled('search')) {
            $q = trim((string)$request->input('search'));
            $query->where(function ($sub) use ($q) {
                $sub->where('title', 'LIKE', "%{$q}%")
                    ->orWhere('original_filename', 'LIKE', "%{$q}%")
                    ->orWhere('site', 'LIKE', "%{$q}%")
                    ->orWhere('notes', 'LIKE', "%{$q}%");
            });
        }

        $items = $query->orderByDesc('schedule_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn(DailyBreakSchedule $s) => $this->formatScheduleHeader($s))
            ->values();

        return response()->json([
            'success'          => true,
            'data'             => $items,
            'trash_count'      => DailyBreakSchedule::onlyTrashed()->count(),
            'retention_policy' => [
                'active_days' => DailyBreakSchedule::RETENTION_ACTIVE_DAYS,
                'trash_days'  => DailyBreakSchedule::RETENTION_TRASH_DAYS,
            ],
        ]);
    }

    /**
     * Daftar jadwal break yang berada dalam Queue Sampah (menunggu hapus permanen 2 hari).
     */
    public function trash(Request $request): JsonResponse
    {
        if (!$this->isManager($request->user())) {
            return response()->json(['message' => 'Hanya Desk Control (DC), SPV, atau Admin yang dapat mengakses Queue Sampah jadwal break.'], 403);
        }

        $this->retentionService->runRetentionSweepIfDue();

        $query = DailyBreakSchedule::onlyTrashed()
            ->with(['uploader:id,name,email,jabatan', 'trashedByUser:id,name,email,jabatan']);

        if ($request->filled('search')) {
            $q = trim((string)$request->input('search'));
            $query->where(function ($sub) use ($q) {
                $sub->where('title', 'LIKE', "%{$q}%")
                    ->orWhere('original_filename', 'LIKE', "%{$q}%")
                    ->orWhere('site', 'LIKE', "%{$q}%")
                    ->orWhere('notes', 'LIKE', "%{$q}%");
            });
        }

        $items = $query->orderBy('purge_after')
            ->orderByDesc('deleted_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn(DailyBreakSchedule $s) => $this->formatScheduleHeader($s))
            ->values();

        return response()->json([
            'success'          => true,
            'data'             => $items,
            'trash_count'      => $items->count(),
            'retention_policy' => [
                'active_days' => DailyBreakSchedule::RETENTION_ACTIVE_DAYS,
                'trash_days'  => DailyBreakSchedule::RETENTION_TRASH_DAYS,
            ],
        ]);
    }

    /**
     * Jalankan pemeriksaan & eksekusi retensi (10 hari -> Queue Sampah, 2 hari di sampah -> hapus permanen) secara manual.
     */
    public function runRetention(Request $request): JsonResponse
    {
        if (!$this->isManager($request->user())) {
            return response()->json(['message' => 'Hanya Desk Control (DC), SPV, atau Admin yang dapat menjalankan retensi jadwal break.'], 403);
        }

        $sweep = $this->retentionService->runRetentionSweep();

        return response()->json([
            'success'     => true,
            'message'     => "Pemeriksaan retensi selesai: {$sweep['moved_to_trash']} dipindah ke Queue Sampah, {$sweep['purged_permanently']} dihapus permanen.",
            'sweep'       => $sweep,
            'trash_count' => DailyBreakSchedule::onlyTrashed()->count(),
        ]);
    }

    /**
     * Preview file Excel/CSV Jadwal Break Harian sebelum disimpan.
     */
    public function preview(Request $request): JsonResponse
    {
        if (!$this->isManager($request->user())) {
            return response()->json(['message' => 'Hanya Desk Control (DC), SPV, atau Admin yang berhak melakukan preview Jadwal Break.'], 403);
        }

        $request->validate([
            'file'          => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:20480'],
            'schedule_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'xlsx');
        if ($ext === 'txt') {
            $ext = 'csv';
        }

        try {
            $parsed = $this->breakService->parseSpreadsheet(
                $file->getRealPath(),
                $ext,
                $request->filled('schedule_date') ? trim((string)$request->input('schedule_date')) : null,
                $file->getClientOriginalName()
            );
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Gagal membaca jadwal break: ' . $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'preview' => $parsed,
        ]);
    }

    /**
     * Upload & simpan file Jadwal Break Harian DC (file tersimpan di storage + parsed entries + raw sheets preview).
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$this->isManager($user)) {
            return response()->json(['message' => 'Hanya Desk Control (DC), SPV, atau Admin yang berhak mengunggah Jadwal Break.'], 403);
        }

        $validated = $request->validate([
            'file'          => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:20480'],
            'schedule_date' => ['nullable', 'date_format:Y-m-d'],
            'title'         => ['nullable', 'string', 'max:255'],
            'notes'         => ['nullable', 'string', 'max:1000'],
        ]);

        $file = $request->file('file');
        $originalFilename = $file->getClientOriginalName();
        $ext = strtolower($file->getClientOriginalExtension() ?: 'xlsx');
        if ($ext === 'txt') {
            $ext = 'csv';
        }

        try {
            $parsed = $this->breakService->parseSpreadsheet(
                $file->getRealPath(),
                $ext,
                $validated['schedule_date'] ?? null,
                $originalFilename
            );
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Gagal memproses Jadwal Break: ' . $e->getMessage()], 422);
        }

        $tahun = (int)$parsed['tahun'];
        $bulan = (int)$parsed['bulan'];
        $dayNum = (int)$parsed['day_num'];
        $dateLabel = $parsed['date_label'] ?? $parsed['schedule_date'];
        $siteTag = !empty($parsed['site']) ? " {$parsed['site']}" : '';
        $title = trim((string)($validated['title'] ?? '')) ?: "Jadwal Break{$siteTag} - {$dateLabel}";

        $storeExt = strtolower($file->getClientOriginalExtension() ?: 'xlsx');
        $storedFilename = sprintf('%04d_%02d_%02d_%s.%s', $tahun, $bulan, $dayNum, Str::uuid()->toString(), $storeExt);
        $storedPath = Storage::disk('local')->putFileAs("daily_break_schedules/{$tahun}/{$bulan}", $file, $storedFilename);

        $record = DailyBreakSchedule::create([
            'title'              => $title,
            'schedule_date'      => $parsed['schedule_date'],
            'tahun'              => $tahun,
            'bulan'              => $bulan,
            'day_num'            => $dayNum,
            'site'               => $parsed['site'] ?? null,
            'source_sheet'       => $parsed['source_sheet'] ?? null,
            'original_filename'  => $originalFilename,
            'file_path'          => $storedPath,
            'mime_type'          => $file->getClientMimeType() ?: $file->getMimeType(),
            'file_size'          => (int)$file->getSize(),
            'notes'              => $validated['notes'] ?? null,
            'total_nakers_count' => (int)$parsed['total_nakers_count'],
            'on_duty_count'      => (int)$parsed['on_duty_count'],
            'tukar_shift_count'  => (int)$parsed['tukar_shift_count'],
            'tukar_break_count'  => (int)$parsed['tukar_break_count'],
            'off_leave_count'    => (int)$parsed['off_leave_count'],
            'sheets_data'        => $parsed['sheets'] ?? null,
            'summary_meta'       => $parsed['summary_meta'] ?? null,
            'uploaded_by'        => $user->id,
            'retain_until'       => Carbon::now()->addDays(DailyBreakSchedule::RETENTION_ACTIVE_DAYS),
        ]);

        $this->breakService->persistEntries($record, $parsed['entries']);
        $record->load('uploader:id,name,email,jabatan');

        return response()->json([
            'success' => true,
            'message' => "Jadwal Break '{$record->title}' berhasil diunggah ({$record->on_duty_count} On Duty, {$record->tukar_shift_count} Tukar Shift, {$record->tukar_break_count} Tukar Break, {$record->off_leave_count} OFF/Cuti).",
            'data'    => $this->formatScheduleHeader($record),
        ], 201);
    }

    /**
     * Detail monitoring & preview multi-sheet dari jadwal break tersimpan.
     */
    public function show(Request $request, DailyBreakSchedule $dailyBreakSchedule): JsonResponse
    {
        if (!$this->isManager($request->user())) {
            return response()->json(['message' => 'Hanya Desk Control (DC), SPV, atau Admin yang berhak melihat detail Jadwal Break.'], 403);
        }

        $dailyBreakSchedule->load('uploader:id,name,email,jabatan');
        $sheets = $dailyBreakSchedule->sheets_data;
        if (empty($sheets) && $dailyBreakSchedule->file_path && Storage::disk('local')->exists($dailyBreakSchedule->file_path)) {
            try {
                $fullPath = Storage::disk('local')->path($dailyBreakSchedule->file_path);
                $ext = strtolower(pathinfo((string)($dailyBreakSchedule->original_filename ?: $dailyBreakSchedule->file_path), PATHINFO_EXTENSION) ?: 'xlsx');
                $wb = $this->breakService->readBreakWorkbook($fullPath, $ext, (int)$dailyBreakSchedule->day_num ?: null);
                $sheets = $wb['sheets'] ?? [];
                if (!empty($sheets)) {
                    $dailyBreakSchedule->sheets_data = $sheets;
                    $dailyBreakSchedule->save();
                }
            } catch (\Throwable) {
                $sheets = [];
            }
        }
        $sheets = $this->breakService->filterDateAndActualSheets(
            is_array($sheets) ? $sheets : [],
            (int)$dailyBreakSchedule->day_num ?: null
        );

        $entries = $dailyBreakSchedule->entries()
            ->orderBy('row_order')
            ->orderBy('nama')
            ->get()
            ->map(fn(DailyBreakEntry $e) => $this->formatEntryRow($e))
            ->values();

        return response()->json([
            'success'  => true,
            'schedule' => $this->formatScheduleHeader($dailyBreakSchedule),
            'sheets'   => $sheets ?? [],
            'entries'  => $entries,
        ]);
    }

    /**
     * Unduh file Excel/CSV asli Jadwal Break Harian yang tersimpan.
     */
    public function downloadFile(Request $request, DailyBreakSchedule $dailyBreakSchedule): BinaryFileResponse|JsonResponse
    {
        $user = $request->user() ?: auth('sanctum')->user();
        if (!$user && $request->filled('token')) {
            $token = PersonalAccessToken::findToken((string)$request->query('token'));
            if ($token) {
                $user = $token->tokenable;
            }
        }
        if (!$user || !$this->isManager($user)) {
            return response()->json(['message' => 'Hanya Desk Control (DC), SPV, atau Admin yang dapat mengunduh file asli Jadwal Break.'], 403);
        }

        if (!$dailyBreakSchedule->file_path || !Storage::disk('local')->exists($dailyBreakSchedule->file_path)) {
            return response()->json(['message' => 'File asli Jadwal Break tidak ditemukan di penyimpanan server.'], 404);
        }

        $fullPath = Storage::disk('local')->path($dailyBreakSchedule->file_path);
        $dateStr = $dailyBreakSchedule->schedule_date instanceof Carbon
            ? $dailyBreakSchedule->schedule_date->format('Y-m-d')
            : (string)$dailyBreakSchedule->schedule_date;
        $filename = str_replace('"', '', $dailyBreakSchedule->original_filename ?: "jadwal-break-{$dateStr}.xlsx");
        $mimeType = $dailyBreakSchedule->mime_type ?: (@mime_content_type($fullPath) ?: 'application/octet-stream');

        return response()->file($fullPath, [
            'Content-Type'        => $mimeType,
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    /**
     * Pindahkan arsip Jadwal Break Harian ke Queue Sampah (retensi 2 hari),
     * atau hapus permanen langsung apabila ?force=1.
     */
    public function destroy(Request $request, DailyBreakSchedule $dailyBreakSchedule): JsonResponse
    {
        if (!$this->isManager($request->user())) {
            return response()->json(['message' => 'Hanya Desk Control (DC), SPV, atau Admin yang berhak menghapus Jadwal Break.'], 403);
        }

        $title = $dailyBreakSchedule->title;
        if ($request->boolean('force')) {
            $this->retentionService->forcePurge($dailyBreakSchedule);
            return response()->json([
                'success'     => true,
                'purged'      => true,
                'trash_count' => DailyBreakSchedule::onlyTrashed()->count(),
                'message'     => "Arsip Jadwal Break '{$title}' dan file aslinya dihapus permanen.",
            ]);
        }

        $trashed = $this->retentionService->moveToTrash($dailyBreakSchedule, 'manual', $request->user()?->id);

        return response()->json([
            'success'     => true,
            'purged'      => false,
            'data'        => $this->formatScheduleHeader($trashed),
            'trash_count' => DailyBreakSchedule::onlyTrashed()->count(),
            'message'     => "Arsip '{$title}' dipindahkan ke Queue Sampah (otomatis terhapus permanen setelah 2 hari).",
        ]);
    }

    /**
     * Pulihkan Jadwal Break dari Queue Sampah menjadi arsip aktif kembali.
     */
    public function restore(Request $request, DailyBreakSchedule $dailyBreakSchedule): JsonResponse
    {
        if (!$this->isManager($request->user())) {
            return response()->json(['message' => 'Hanya Desk Control (DC), SPV, atau Admin yang berhak memulihkan Jadwal Break.'], 403);
        }

        if ($dailyBreakSchedule->trashed()) {
            $dailyBreakSchedule = $this->retentionService->restoreFromTrash($dailyBreakSchedule);
        }
        $dailyBreakSchedule->load('uploader:id,name,email,jabatan');

        return response()->json([
            'success'     => true,
            'data'        => $this->formatScheduleHeader($dailyBreakSchedule),
            'trash_count' => DailyBreakSchedule::onlyTrashed()->count(),
            'message'     => "Arsip '{$dailyBreakSchedule->title}' berhasil dipulihkan dari Queue Sampah.",
        ]);
    }

    /**
     * Hapus permanen satu item Jadwal Break dari Queue Sampah (hapus file upload & seluruh data break).
     */
    public function forceDestroy(Request $request, DailyBreakSchedule $dailyBreakSchedule): JsonResponse
    {
        if (!$this->isManager($request->user())) {
            return response()->json(['message' => 'Hanya Desk Control (DC), SPV, atau Admin yang berhak menghapus permanen Jadwal Break.'], 403);
        }

        $title = $dailyBreakSchedule->title;
        $this->retentionService->forcePurge($dailyBreakSchedule);

        return response()->json([
            'success'     => true,
            'trash_count' => DailyBreakSchedule::onlyTrashed()->count(),
            'message'     => "Arsip '{$title}' beserta file Excel dan data break-nya dihapus permanen.",
        ]);
    }

    /**
     * Kosongkan seluruh Queue Sampah secara manual (hapus permanen semua file & data di sampah).
     */
    public function emptyTrash(Request $request): JsonResponse
    {
        if (!$this->isManager($request->user())) {
            return response()->json(['message' => 'Hanya Desk Control (DC), SPV, atau Admin yang berhak mengosongkan Queue Sampah.'], 403);
        }

        $purgedCount = $this->retentionService->emptyTrash();

        return response()->json([
            'success'      => true,
            'purged_count' => $purgedCount,
            'trash_count'  => 0,
            'message'      => $purgedCount > 0
                ? "Queue Sampah berhasil dikosongkan ({$purgedCount} arsip & file dihapus permanen)."
                : 'Queue Sampah sudah kosong.',
        ]);
    }

    /**
     * Endpoint Naker: tampilkan jadwal break milik naker yang login sesuai nama / SIP / finger,
     * beserta daftar tanggal yang tersedia dan riwayat break pribadinya.
     */
    public function mySchedule(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $this->retentionService->runRetentionSweepIfDue();

        $nowWib = Carbon::now('Asia/Jakarta');
        $todayStr = $nowWib->format('Y-m-d');

        // Ambil 1 upload terbaru per schedule_date
        $latestSchedules = DailyBreakSchedule::with('uploader:id,name')
            ->orderByDesc('schedule_date')
            ->orderByDesc('id')
            ->get()
            ->unique(fn(DailyBreakSchedule $s) => $s->schedule_date instanceof Carbon
                ? $s->schedule_date->format('Y-m-d')
                : (string)$s->schedule_date)
            ->values();

        if ($latestSchedules->isEmpty()) {
            return response()->json([
                'has_schedule'    => false,
                'today_date'      => $todayStr,
                'selected_date'   => $request->input('date') ?: $todayStr,
                'schedule'        => null,
                'my_entry'        => null,
                'team_layanan'    => $this->ruleService->resolveUserLayanan($user, null),
                'team_entries'    => [],
                'team_summary'    => [
                    'total'       => 0,
                    'on_duty'     => 0,
                    'tukar_shift' => 0,
                    'tukar_break' => 0,
                    'off_leave'   => 0,
                ],
                'available_dates' => [],
                'my_history'      => [],
            ]);
        }

        $availableDates = $latestSchedules->map(function (DailyBreakSchedule $s) use ($todayStr) {
            $dStr = $s->schedule_date instanceof Carbon
                ? $s->schedule_date->format('Y-m-d')
                : (string)$s->schedule_date;
            return [
                'id'            => $s->id,
                'schedule_date' => $dStr,
                'date_label'    => Carbon::parse($dStr)->locale('id')->translatedFormat('l, d F Y'),
                'title'         => $s->title,
                'is_today'      => $dStr === $todayStr,
            ];
        })->values()->all();

        $reqDate = trim((string)$request->input('date', ''));
        $selectedSchedule = null;
        if ($reqDate !== '') {
            $selectedSchedule = $latestSchedules->first(function (DailyBreakSchedule $s) use ($reqDate) {
                $dStr = $s->schedule_date instanceof Carbon ? $s->schedule_date->format('Y-m-d') : (string)$s->schedule_date;
                return $dStr === $reqDate;
            });
        }
        if (!$selectedSchedule && $reqDate === '') {
            $selectedSchedule = $latestSchedules->first(function (DailyBreakSchedule $s) use ($todayStr) {
                $dStr = $s->schedule_date instanceof Carbon ? $s->schedule_date->format('Y-m-d') : (string)$s->schedule_date;
                return $dStr === $todayStr;
            }) ?: $latestSchedules->first();
        }

        $normName = $this->ruleService->normalizeName((string)$user->name);
        $accountLocal = strtolower(trim(explode('@', (string)$user->email)[0] ?? ''));
        $fingerClean = trim((string)($user->finger_id ?? ''));

        $recentScheduleIds = $latestSchedules->take(30)->pluck('id')->all();
        $myMatchedEntries = DailyBreakEntry::whereIn('daily_break_schedule_id', $recentScheduleIds)
            ->where(function ($q) use ($user, $normName, $accountLocal, $fingerClean) {
                $q->where('user_id', $user->id);
                if ($normName !== '') {
                    $q->orWhere('norm_nama', $normName);
                }
                if ($accountLocal !== '') {
                    $q->orWhereRaw('LOWER(TRIM(username_sip)) = ?', [$accountLocal]);
                }
                if ($fingerClean !== '') {
                    $q->orWhere('finger_id', $fingerClean);
                }
            })
            ->get()
            ->keyBy('daily_break_schedule_id');

        $myEntry = null;
        if ($selectedSchedule) {
            $matched = $myMatchedEntries->get($selectedSchedule->id);
            $myEntry = $matched ? $this->formatEntryRow($matched) : null;
        }

        $myHistory = [];
        foreach ($latestSchedules->take(30) as $sched) {
            $entry = $myMatchedEntries->get($sched->id);
            if (!$entry) {
                continue;
            }
            $row = $this->formatEntryRow($entry);
            $dStr = $row['schedule_date'];
            $row['date_label'] = Carbon::parse($dStr)->locale('id')->translatedFormat('l, d F Y');
            $row['schedule_title'] = $sched->title;
            $row['is_today'] = $dStr === $todayStr;
            $myHistory[] = $row;
        }

        $selectedDateOut = $selectedSchedule
            ? ($selectedSchedule->schedule_date instanceof Carbon
                ? $selectedSchedule->schedule_date->format('Y-m-d')
                : (string)$selectedSchedule->schedule_date)
            : ($reqDate !== '' ? $reqDate : $todayStr);

        // Ambil rekan satu layanan pada tanggal terpilih (menggunakan kanonik alias layanan agar toleran variasi spasi)
        $teamLayanan = trim((string)($myEntry['channel'] ?? ''));
        if ($teamLayanan === '') {
            $teamLayanan = $this->ruleService->resolveUserLayanan($user, null);
        }
        if ($teamLayanan === '') {
            $kuotaLay = CutiKuota::where('user_id', $user->id)
                ->when($normName !== '', fn($q) => $q->orWhereRaw('LOWER(TRIM(nama)) = ?', [$normName]))
                ->orderByDesc('tahun')
                ->value('layanan');
            $teamLayanan = trim((string)($kuotaLay ?? ''));
        }

        $teamEntries = [];
        $teamSummary = [
            'total'       => 0,
            'on_duty'     => 0,
            'tukar_shift' => 0,
            'tukar_break' => 0,
            'off_leave'   => 0,
        ];

        if ($selectedSchedule && $this->ruleService->hasOperationalLayanan($teamLayanan)) {
            $dayEntries = DailyBreakEntry::where('daily_break_schedule_id', $selectedSchedule->id)
                ->orderBy('row_order')
                ->orderBy('nama')
                ->get();

            $peerRows = [];
            foreach ($dayEntries as $de) {
                $isMe = ($de->user_id && (int)$de->user_id === (int)$user->id)
                    || ($normName !== '' && $de->norm_nama === $normName)
                    || ($accountLocal !== '' && strtolower(trim((string)$de->username_sip)) === $accountLocal)
                    || ($fingerClean !== '' && trim((string)($de->finger_id ?? '')) === $fingerClean);

                $sameLayanan = $this->ruleService->areSameLayanan($teamLayanan, $de->channel);
                if (!$sameLayanan && !$isMe) {
                    continue;
                }

                $formatted = $this->formatEntryRow($de);
                $formatted['is_me'] = $isMe;
                $peerRows[] = $formatted;

                $teamSummary['total']++;
                if ($formatted['status_category'] === 'ON_DUTY') {
                    $teamSummary['on_duty']++;
                } else {
                    $teamSummary['off_leave']++;
                }
                if ($formatted['is_shift_swapped']) {
                    $teamSummary['tukar_shift']++;
                }
                if ($formatted['is_break_swapped']) {
                    $teamSummary['tukar_break']++;
                }
            }

            usort($peerRows, function (array $a, array $b) {
                $meCmp = ($b['is_me'] ? 1 : 0) <=> ($a['is_me'] ? 1 : 0);
                if ($meCmp !== 0) return $meCmp;
                $dutyA = ($a['status_category'] === 'ON_DUTY') ? 0 : 1;
                $dutyB = ($b['status_category'] === 'ON_DUTY') ? 0 : 1;
                if ($dutyA !== $dutyB) return $dutyA <=> $dutyB;
                $ordCmp = ($a['row_order'] ?? 0) <=> ($b['row_order'] ?? 0);
                if ($ordCmp !== 0) return $ordCmp;
                return strcasecmp((string)($a['nama'] ?? ''), (string)($b['nama'] ?? ''));
            });

            $teamEntries = $peerRows;
        }

        return response()->json([
            'has_schedule'    => true,
            'today_date'      => $todayStr,
            'selected_date'   => $selectedDateOut,
            'schedule'        => $selectedSchedule ? $this->formatScheduleHeader($selectedSchedule) : null,
            'my_entry'        => $myEntry,
            'team_layanan'    => $teamLayanan,
            'team_entries'    => $teamEntries,
            'team_summary'    => $teamSummary,
            'available_dates' => $availableDates,
            'my_history'      => $myHistory,
        ]);
    }
}
