<?php

namespace App\Services;

use App\Models\CutiFinalSchedule;
use App\Models\CutiFinalScheduleEntry;
use App\Models\CutiKuota;
use App\Models\CutiRequest;
use App\Models\DailyBreakEntry;
use App\Models\DailyBreakSchedule;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class FinalScheduleImportService
{
    public const MONTH_NAMES_ID = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];

    public const MONTH_SHORT_ID = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];

    private const MONTH_LOOKUP = [
        'JANUARI' => 1, 'JANUARY' => 1, 'JAN' => 1,
        'FEBRUARI' => 2, 'FEBRUARY' => 2, 'FEB' => 2,
        'MARET' => 3, 'MARCH' => 3, 'MAR' => 3,
        'APRIL' => 4, 'APR' => 4,
        'MEI' => 5, 'MAY' => 5,
        'JUNI' => 6, 'JUNE' => 6, 'JUN' => 6,
        'JULI' => 7, 'JULY' => 7, 'JUL' => 7,
        'AGUSTUS' => 8, 'AUGUST' => 8, 'AGU' => 8, 'AUG' => 8,
        'SEPTEMBER' => 9, 'SEPT' => 9, 'SEP' => 9,
        'OKTOBER' => 10, 'OCTOBER' => 10, 'OKT' => 10, 'OCT' => 10,
        'NOVEMBER' => 11, 'NOV' => 11,
        'DESEMBER' => 12, 'DECEMBER' => 12, 'DES' => 12, 'DEC' => 12,
    ];

    public const DAY_NAMES_ID = [
        'Sunday' => 'Min', 'Monday' => 'Sen', 'Tuesday' => 'Sel',
        'Wednesday' => 'Rab', 'Thursday' => 'Kam', 'Friday' => 'Jum', 'Saturday' => 'Sab',
    ];

    private const SKIP_SHEET_PATTERNS = [
        '/^COVER/i',
        '/^DATA\s*BASE$/i',
        '/^DATABASE$/i',
        '/^DATA\s*CA$/i',
        '/^TEAM\s*TL$/i',
        '/^NAMA\s*TL$/i',
    ];

    private const OFF_CODES = ['L', 'OFF'];
    private const LEAVE_CODES = ['CUTI', 'CTD', 'CTSK'];
    private const INACTIVE_CODES = ['RESIGN'];

    public function __construct(private CutiRuleService $ruleService)
    {
    }

    public function normalizeLayananKey(?string $layanan): string
    {
        return strtolower(preg_replace('/\s+/', ' ', trim((string)$layanan)));
    }

    public function canonicalLayananAlias(?string $layanan): string
    {
        return $this->ruleService->canonicalLayananKey($layanan);
    }

    public static function classifyShiftCode(?string $code): string
    {
        $c = strtoupper(trim((string)$code));
        if ($c === '') {
            return 'EMPTY';
        }
        if (in_array($c, self::OFF_CODES, true)) {
            return 'OFF';
        }
        if ($c === 'CTD') {
            return 'CTD';
        }
        if ($c === 'CTSK') {
            return 'CTSK';
        }
        if ($c === 'CUTI') {
            return 'CUTI';
        }
        if (in_array($c, self::INACTIVE_CODES, true)) {
            return 'RESIGN';
        }
        if (str_starts_with($c, 'TR')) {
            return 'TRAINING';
        }
        return 'SHIFT';
    }

    /**
     * Parse file jadwal final (.xlsx, .xls, .csv) menjadi struktur terdeteksi siap preview / simpan.
     *
     * @return array<string, mixed>
     */
    public function parseSpreadsheet(
        string $filePath,
        string $ext,
        ?int $preferredYear = null,
        ?int $preferredMonth = null,
        bool $allowAutoDetectPeriod = true,
        ?string $originalFilename = null,
        bool $allowPeriodOverride = false
    ): array {
        $ext = strtolower(trim($ext));

        if ($ext === 'csv' || $ext === 'txt') {
            $sheets = [['name' => 'CSV', 'rows' => $this->readCsvSheet($filePath)]];
        } else {
            $sheets = $this->readSpreadsheetSheets($filePath, $ext);
        }

        if (empty($sheets)) {
            throw new \InvalidArgumentException('Tidak ada sheet jadwal yang dapat dibaca dari file.');
        }

        $filenameBase = $originalFilename ? (pathinfo($originalFilename, PATHINFO_FILENAME) ?: $originalFilename) : '';
        $filenameHint = $filenameBase !== ''
            ? $this->extractPeriodHintFromText($filenameBase)
            : ['ym' => null, 'month' => null, 'year' => null];
        $hintYearForDates = $filenameHint['year'] ?? $preferredYear;

        // Cari semua kandidat baris jadwal dari sheet prioritas (GABUNGAN / sheet layanan)
        $parsedCandidates = [];
        $sourceSheetsUsed = [];
        $periodHistogram = [];

        foreach ($sheets as $sheet) {
            $res = $this->extractDateHeaderAndRows($sheet['rows'], $sheet['name'], $hintYearForDates);
            if ($res === null) {
                continue;
            }
            $sourceSheetsUsed[] = $sheet['name'];
            foreach ($res['period_counts'] as $ymKey => $cnt) {
                $periodHistogram[$ymKey] = ($periodHistogram[$ymKey] ?? 0) + $cnt;
            }
            $parsedCandidates[] = $res;
        }

        if (empty($parsedCandidates)) {
            throw new \InvalidArgumentException(
                'Format kolom jadwal tidak terdeteksi. Pastikan file memiliki header NAMA, LAYANAN, dan kolom tanggal jadwal (seperti sheet GABUNGAN).'
            );
        }

        // Tentukan periode (tahun, bulan) target dari header tanggal + sinyal judul sheet & nama file
        $headerYm = null;
        if (!empty($periodHistogram)) {
            arsort($periodHistogram);
            $topYm = array_key_first($periodHistogram);
            if ($topYm && preg_match('/^(\d{4})-(\d{2})$/', (string)$topYm)) {
                $headerYm = (string)$topYm;
            }
        }

        [$explicitHintYm, $hintSource] = $this->resolveBestExplicitPeriodHint(
            $parsedCandidates,
            $filenameHint,
            $headerYm,
            $preferredYear,
            $preferredMonth
        );

        $periodWarning = null;
        $detectedYm = null;
        if ($headerYm !== null) {
            if ($explicitHintYm !== null && $explicitHintYm !== $headerYm) {
                $detectedYm = $explicitHintYm;
                $headerLabel = $this->formatYmLabel($headerYm);
                $detLabel = $this->formatYmLabel($detectedYm);
                $periodWarning = "Header tanggal di sheet terbaca {$headerLabel}, namun {$hintSource} menunjukkan {$detLabel}. Periode otomatis disesuaikan ke {$detLabel}.";
            } else {
                $detectedYm = $headerYm;
            }
        } elseif ($explicitHintYm !== null) {
            $detectedYm = $explicitHintYm;
        }

        $detectedYear = null;
        $detectedMonth = null;
        if ($detectedYm !== null && preg_match('/^(\d{4})-(\d{2})$/', $detectedYm, $dm)) {
            $detectedYear = (int)$dm[1];
            $detectedMonth = (int)$dm[2];
        }

        $targetYear = $preferredYear;
        $targetMonth = $preferredMonth;

        if ($detectedYear !== null && $detectedMonth !== null) {
            $prefYm = ($preferredYear && $preferredMonth)
                ? sprintf('%04d-%02d', $preferredYear, $preferredMonth)
                : null;
            $resolvedDetectedYm = sprintf('%04d-%02d', $detectedYear, $detectedMonth);

            if ($allowPeriodOverride && $prefYm !== null) {
                $targetYear = $preferredYear;
                $targetMonth = $preferredMonth;
                if ($prefYm !== $resolvedDetectedYm) {
                    $reqLabel = $this->formatYmLabel($prefYm);
                    $detLabel = $this->formatYmLabel($resolvedDetectedYm);
                    $periodWarning = "Menggunakan periode pilihan manual ({$reqLabel}); file terdeteksi {$detLabel}.";
                }
            } elseif ($prefYm && isset($periodHistogram[$prefYm]) && ($explicitHintYm === null || $explicitHintYm === $prefYm)) {
                $targetYear = $preferredYear;
                $targetMonth = $preferredMonth;
            } elseif ($allowAutoDetectPeriod || !$prefYm || $prefYm === $resolvedDetectedYm) {
                $targetYear = $detectedYear;
                $targetMonth = $detectedMonth;
            } else {
                $detLabel = (self::MONTH_NAMES_ID[$detectedMonth] ?? $detectedMonth) . ' ' . $detectedYear;
                $reqLabel = (self::MONTH_NAMES_ID[$preferredMonth] ?? $preferredMonth) . ' ' . $preferredYear;
                throw new \InvalidArgumentException(
                    "File yang diunggah berisi jadwal periode {$detLabel}, tidak sesuai dengan periode dipilih ({$reqLabel})."
                );
            }
        } else {
            $nowWib = Carbon::now('Asia/Jakarta');
            $targetYear = $targetYear ?: (int)$nowWib->year;
            $targetMonth = $targetMonth ?: (int)$nowWib->month;
            $detectedYear = $targetYear;
            $detectedMonth = $targetMonth;
        }

        $daysInMonth = Carbon::createFromDate($targetYear, $targetMonth, 1)->daysInMonth;
        $targetYm = sprintf('%04d-%02d', $targetYear, $targetMonth);

        // Bangun daftar naker ter-normalisasi (deduplikasi bila membaca multi-sheet)
        $nakersByKey = [];
        $orderCounter = 0;

        foreach ($parsedCandidates as $cand) {
            $dayColMap = $cand['date_columns_by_ym'][$targetYm] ?? [];
            if (empty($dayColMap) && !empty($cand['plain_day_columns'])) {
                foreach ($cand['plain_day_columns'] as $cIdx => $dayNum) {
                    if ($dayNum >= 1 && $dayNum <= $daysInMonth) {
                        $dayColMap[$cIdx] = $dayNum;
                    }
                }
            }
            if (empty($dayColMap) && !empty($cand['date_columns_by_ym'])) {
                // Gunakan urutan kolom tanggal header sebagai nomor hari 1..N jika template berasal dari bulan lain
                $fallbackYm = array_key_first($cand['date_columns_by_ym']);
                $fallbackCols = $fallbackYm ? ($cand['date_columns_by_ym'][$fallbackYm] ?? []) : [];
                foreach ($fallbackCols as $cIdx => $dayNum) {
                    if ($dayNum >= 1 && $dayNum <= $daysInMonth) {
                        $dayColMap[$cIdx] = $dayNum;
                    }
                }
            }

            if (empty($dayColMap)) {
                continue;
            }

            foreach ($cand['raw_rows'] as $raw) {
                $rawDays = [];
                foreach ($dayColMap as $cIdx => $dayNum) {
                    $cellRaw = $raw['cells'][$cIdx] ?? null;
                    $code = $this->normalizeShiftCell($cellRaw);
                    if ($code !== '') {
                        $rawDays[(string)$dayNum] = $code;
                    }
                }

                $stats = $this->recomputeRowShiftStats($rawDays);
                $days = $stats['days'];
                $shiftSummary = $stats['shift_summary'];
                $workingDays = $stats['total_hari_kerja'];

                if (empty($days) && $raw['layanan'] === '') {
                    continue;
                }

                $normNama = $this->ruleService->normalizeName($raw['nama']);
                if ($normNama === '') {
                    continue;
                }

                $layanan = $raw['layanan'] !== ''
                    ? $raw['layanan']
                    : $this->inferLayananFromSheetName($cand['sheet_name']);

                $entry = [
                    'row_order'        => $raw['no'] ?: (++$orderCounter),
                    'nama'             => $raw['nama'],
                    'norm_nama'        => $normNama,
                    'email_corpo'      => $raw['email_corpo'] ?: null,
                    'nip'              => $raw['nip'] ?: null,
                    'username_sip'     => $raw['username_sip'] ?: $this->ruleService->resolveUsernameSip(null, $raw['nama']),
                    'finger_id'        => $raw['finger_id'] ?: null,
                    'gender'           => $raw['gender'] ?: null,
                    'level'            => $raw['level'] ?: $this->ruleService->resolveLevel($layanan),
                    'layanan'          => $layanan,
                    'norm_layanan'     => $this->normalizeLayananKey($layanan),
                    'team_leader'      => $raw['team_leader'] ?: null,
                    'days'             => $days,
                    'shift_summary'    => $shiftSummary,
                    'total_hari_kerja' => $workingDays,
                    'total_hari'       => count($days),
                    'kesesuaian'       => $raw['kesesuaian'] ?: null,
                ];

                if (!isset($nakersByKey[$normNama])) {
                    $nakersByKey[$normNama] = $entry;
                } else {
                    // Merge extra days if any
                    $existing = $nakersByKey[$normNama];
                    $existing['days'] = $existing['days'] + $entry['days'];
                    ksort($existing['days'], SORT_NUMERIC);
                    $nakersByKey[$normNama] = $existing;
                }
            }
        }

        $nakers = array_values($nakersByKey);
        if (empty($nakers)) {
            throw new \InvalidArgumentException(
                'Tidak ditemukan baris jadwal naker yang valid untuk periode '
                . (self::MONTH_NAMES_ID[$targetMonth] ?? $targetMonth) . " {$targetYear}."
            );
        }

        // Hitung agregasi layanan & shift global
        $layananCounts = [];
        $globalShiftSummary = [];
        $totalCells = 0;

        foreach ($nakers as &$nk) {
            $lay = $nk['layanan'] ?: 'Tanpa Layanan';
            $layananCounts[$lay] = ($layananCounts[$lay] ?? 0) + 1;
            $totalCells += count($nk['days']);
            foreach ($nk['shift_summary'] as $code => $cnt) {
                $globalShiftSummary[$code] = ($globalShiftSummary[$code] ?? 0) + $cnt;
            }
        }
        unset($nk);

        ksort($layananCounts);
        arsort($globalShiftSummary);

        $layanansBreakdown = [];
        foreach ($layananCounts as $layName => $cnt) {
            $layanansBreakdown[] = [
                'layanan' => $layName,
                'count'   => $cnt,
            ];
        }

        $distinctLayanans = array_keys($layananCounts);
        $isCombined = count($distinctLayanans) > 1
            || in_array('GABUNGAN', array_map('strtoupper', $sourceSheetsUsed), true);
        $detectedLayanan = count($distinctLayanans) === 1
            ? $distinctLayanans[0]
            : 'ALL LAYANAN';

        $calendar = $this->buildMonthCalendarAndWeeks($targetYear, $targetMonth);
        $monthLabel = (self::MONTH_NAMES_ID[$targetMonth] ?? (string)$targetMonth) . ' ' . $targetYear;

        return [
            'tahun'               => $targetYear,
            'bulan'               => $targetMonth,
            'month_name'          => $monthLabel,
            'detected_year'       => $detectedYear,
            'detected_month'      => $detectedMonth,
            'period_warning'      => $periodWarning,
            'detected_layanan'    => $detectedLayanan,
            'is_combined'         => $isCombined,
            'source_sheet'        => implode(', ', $sourceSheetsUsed),
            'days_in_month'       => $daysInMonth,
            'dates'               => $calendar['dates'],
            'weeks'               => $calendar['weeks'],
            'default_week_index'  => $calendar['default_week_index'],
            'nakers_count'        => count($nakers),
            'entries_count'       => $totalCells,
            'layanans_count'      => count($distinctLayanans),
            'layanans'            => $distinctLayanans,
            'layanans_breakdown'  => $layanansBreakdown,
            'shift_summary'       => $globalShiftSummary,
            'nakers'              => $nakers,
        ];
    }

    /**
     * Analisa perubahan naker (pindah layanan, resign/eliminasi, baru, selisih dengan Acuan Data Naker)
     * menggunakan Master User/Kuota (hasil Upload Data Naker) & Jadwal Final periode sebelumnya.
     *
     * @return array<string, mixed>
     */
    public function analyzeAndSyncScheduleChanges(
        array &$parsed,
        bool $persistChanges = false,
        ?User $actor = null,
        ?CutiFinalSchedule $scheduleRecord = null
    ): array {
        $targetYear = (int)($parsed['tahun'] ?? 0);
        $targetMonth = (int)($parsed['bulan'] ?? 0);
        $curLabel = $this->ruleService->formatMonthYearLabel($targetYear, $targetMonth);
        $nextLabel = $this->ruleService->formatNextMonthLabel($targetYear, $targetMonth);
        $actorName = $actor?->name ?: 'Desk Control';

        $users = User::with('roles')->get();
        $userByNormName = [];
        $userByEmail = [];
        $userBySip = [];
        foreach ($users as $u) {
            $norm = $this->ruleService->normalizeName($u->name);
            if ($norm !== '') {
                $userByNormName[$norm] = $u;
            }
            $emailLower = strtolower(trim((string)$u->email));
            if ($emailLower !== '') {
                $userByEmail[$emailLower] = $u;
                $local = trim(explode('@', $emailLower)[0]);
                if ($local !== '') {
                    $userBySip[$local] = $u;
                }
            }
        }

        $kuotaByNorm = [];
        $kuotaByUserId = [];
        $kuotas = CutiKuota::where('tahun', $targetYear)
            ->orWhere('tahun', $targetYear - 1)
            ->orderByDesc('tahun')
            ->get();
        foreach ($kuotas as $k) {
            if ($k->user_id && !isset($kuotaByUserId[$k->user_id])) {
                $kuotaByUserId[$k->user_id] = $k;
            }
            $kn = $this->ruleService->normalizeName($k->nama);
            if ($kn !== '' && !isset($kuotaByNorm[$kn])) {
                $kuotaByNorm[$kn] = $k;
            }
        }

        // Ambil entri jadwal terbaru sebelumnya (periode < target ATAU upload sebelumnya pada periode yg sama) per naker
        $targetYm = $targetYear * 12 + $targetMonth;
        $prevEntries = CutiFinalScheduleEntry::query()
            ->whereRaw('(tahun * 12 + bulan) <= ?', [$targetYm])
            ->when($scheduleRecord?->id, fn ($q) => $q->where('final_schedule_id', '!=', $scheduleRecord->id))
            ->orderByDesc('tahun')
            ->orderByDesc('bulan')
            ->orderByDesc('final_schedule_id')
            ->get();

        $prevEntryByNorm = [];
        $prevEntryByUserId = [];
        foreach ($prevEntries as $pe) {
            if (($pe->tahun * 12 + $pe->bulan) === $targetYm && $pe->final_schedule_id === ($scheduleRecord?->id)) {
                continue;
            }
            if ($pe->user_id && !isset($prevEntryByUserId[$pe->user_id])) {
                $prevEntryByUserId[$pe->user_id] = $pe;
            }
            if (!empty($pe->norm_nama) && !isset($prevEntryByNorm[$pe->norm_nama])) {
                $prevEntryByNorm[$pe->norm_nama] = $pe;
            }
        }

        $activeNakers = [];
        $eliminatedResignNakers = [];
        $mutatedNakers = [];
        $resignMarkedNakers = [];
        $acuanMismatches = [];
        $baruCount = 0;
        $layananChangedCount = 0;
        $resignCount = 0;
        $matchedActiveUserIds = [];

        foreach ($parsed['nakers'] as $nk) {
            $norm = $nk['norm_nama'];
            $emailLower = strtolower(trim((string)($nk['email_corpo'] ?? '')));
            $sipLower = strtolower(trim((string)($nk['username_sip'] ?? '')));

            /** @var ?User $matchedUser */
            $matchedUser = $userByNormName[$norm]
                ?? ($emailLower !== '' ? ($userByEmail[$emailLower] ?? null) : null)
                ?? ($sipLower !== '' ? ($userBySip[$sipLower] ?? null) : null);

            /** @var ?CutiKuota $matchedKuota */
            $matchedKuota = ($matchedUser ? ($kuotaByUserId[$matchedUser->id] ?? null) : null)
                ?? ($kuotaByNorm[$norm] ?? null);

            /** @var ?CutiFinalScheduleEntry $prevEntry */
            $prevEntry = ($matchedUser ? ($prevEntryByUserId[$matchedUser->id] ?? null) : null)
                ?? ($prevEntryByNorm[$norm] ?? null);

            $resYear = $matchedUser?->resigned_year ?: $matchedKuota?->resigned_year ?: ($prevEntry?->is_resigned ? $prevEntry->tahun : null);
            $resMonth = $matchedUser?->resigned_month ?: $matchedKuota?->resigned_month ?: ($prevEntry?->is_resigned ? $prevEntry->bulan : null);

            $hasResignCodeInFile = in_array('RESIGN', array_values((array)($nk['days'] ?? [])), true)
                || strtoupper(trim((string)($nk['layanan'] ?? ''))) === 'RESIGN';
            $isPreviouslyEliminated = $this->ruleService->isPeriodAfterResign($targetYear, $targetMonth, $resYear, $resMonth);

            // Jika naker sudah tertanda RESIGN di bulan sebelumnya -> tereliminasi otomatis pada bulan berikutnya
            if ($isPreviouslyEliminated) {
                $eliminatedResignNakers[] = [
                    'nama'            => $nk['nama'],
                    'layanan'         => $nk['layanan'] ?: ($matchedUser?->jabatan ?: '-'),
                    'resigned_period' => $this->ruleService->formatMonthYearLabel((int)$resYear, (int)$resMonth),
                    'effective_from'  => $this->ruleService->formatNextMonthLabel((int)$resYear, (int)$resMonth),
                ];
                continue;
            }

            if ($matchedUser) {
                $matchedActiveUserIds[$matchedUser->id] = true;
            }

            $newSchedLayanan = trim((string)($nk['layanan'] ?? ''));
            $masterLayanan = trim((string)($matchedUser?->jabatan ?: $matchedKuota?->layanan ?: ''));
            $prevSchedLayanan = ($prevEntry && (($prevEntry->tahun * 12 + $prevEntry->bulan) < $targetYm))
                ? trim((string)$prevEntry->layanan)
                : '';

            $changeStatus = 'tetap';
            $prevLayananOut = null;
            $changeNotes = null;
            $acuanMismatch = false;
            $isResignedNow = $hasResignCodeInFile;

            if ($isResignedNow) {
                $resignCount++;
                $changeStatus = 'resign';
                $changeNotes = "Tertanda RESIGN di {$curLabel}; tereliminasi otomatis mulai {$nextLabel}.";
                $resignMarkedNakers[] = [
                    'nama'           => $nk['nama'],
                    'layanan'        => $newSchedLayanan ?: ($masterLayanan ?: '-'),
                    'effective_from' => $nextLabel,
                ];

                if ($persistChanges) {
                    $this->ruleService->markNakerResigned(
                        $matchedUser,
                        $nk['nama'],
                        $targetYear,
                        $targetMonth,
                        'jadwal_final',
                        $scheduleRecord?->id,
                        $actorName,
                        $changeNotes
                    );
                }
            } elseif (!$matchedUser && !$matchedKuota && !$prevEntry) {
                $baruCount++;
                $changeStatus = 'baru';
                $changeNotes = "Naker baru terjadwal di {$curLabel} ({$newSchedLayanan}).";
                $mutatedNakers[] = [
                    'nama'          => $nk['nama'],
                    'prev_layanan'  => null,
                    'to_layanan'    => $newSchedLayanan,
                    'change_status' => 'baru',
                    'change_notes'  => $changeNotes,
                ];
            } else {
                $prevLayananChanged = $prevSchedLayanan !== ''
                    && $newSchedLayanan !== ''
                    && !$this->ruleService->areSameLayanan($prevSchedLayanan, $newSchedLayanan);

                $masterDiffersFromSched = $masterLayanan !== ''
                    && $newSchedLayanan !== ''
                    && !$this->ruleService->areSameLayanan($masterLayanan, $newSchedLayanan);

                // Deteksi apakah Acuan Data Naker diubah belakangan daripada jadwal sebelumnya
                if ($prevLayananChanged) {
                    $layananChangedCount++;
                    $changeStatus = 'pindah_layanan';
                    $prevLayananOut = $prevSchedLayanan;
                    $changeNotes = "Pindah layanan dari {$prevSchedLayanan} → {$newSchedLayanan}";
                    $mutatedNakers[] = [
                        'nama'          => $nk['nama'],
                        'prev_layanan'  => $prevSchedLayanan,
                        'to_layanan'    => $newSchedLayanan,
                        'change_status' => 'pindah_layanan',
                        'change_notes'  => $changeNotes,
                    ];

                    if ($masterDiffersFromSched) {
                        $acuanMismatch = true;
                        $acuanMismatches[] = [
                            'nama'             => $nk['nama'],
                            'acuan_layanan'    => $masterLayanan,
                            'schedule_layanan' => $newSchedLayanan,
                        ];
                    }
                } elseif ($masterDiffersFromSched) {
                    $layananChangedCount++;
                    $changeStatus = 'pindah_layanan';
                    $prevLayananOut = $masterLayanan;
                    $changeNotes = "Mutasi layanan (Acuan Data Naker: {$masterLayanan} → Jadwal: {$newSchedLayanan})";
                    $acuanMismatch = true;
                    $acuanMismatches[] = [
                        'nama'             => $nk['nama'],
                        'acuan_layanan'    => $masterLayanan,
                        'schedule_layanan' => $newSchedLayanan,
                    ];
                    $mutatedNakers[] = [
                        'nama'          => $nk['nama'],
                        'prev_layanan'  => $masterLayanan,
                        'to_layanan'    => $newSchedLayanan,
                        'change_status' => 'pindah_layanan',
                        'change_notes'  => $changeNotes,
                    ];
                }

                // Sinkronkan perpindahan layanan & TL ke User/Kuota + ploting_history saat upload Jadwal Final
                // tanpa mengubah kredensial login (email/password), link eskalasi, atau template
                if ($persistChanges && $matchedUser && $newSchedLayanan !== '') {
                    $oldJab = trim((string)$matchedUser->jabatan);
                    $oldRole = $matchedUser->roles->first()?->name ?? 'Agent';
                    $oldTl = trim((string)$matchedUser->team_leader);
                    $newTl = trim((string)($nk['team_leader'] ?? ''));

                    $jabChanged = $oldJab === '' || !$this->ruleService->areSameLayanan($oldJab, $newSchedLayanan);
                    $tlChanged = $newTl !== '' && strcasecmp($oldTl, $newTl) !== 0;

                    if ($jabChanged) {
                        $matchedUser->jabatan = $newSchedLayanan;
                    }
                    if ($tlChanged) {
                        $matchedUser->team_leader = $newTl;
                    }

                    $newRole = $oldRole;
                    if ($jabChanged && $oldRole !== 'Admin' && $oldRole !== 'SPV') {
                        $inferredRole = $this->ruleService->resolveRoleFromLayanan($newSchedLayanan);
                        if ($inferredRole !== $oldRole) {
                            \Spatie\Permission\Models\Role::firstOrCreate(['name' => $inferredRole, 'guard_name' => 'sanctum']);
                            $matchedUser->syncRoles([$inferredRole]);
                            $newRole = $inferredRole;
                        }
                    }

                    if ($jabChanged || $newRole !== $oldRole) {
                        $evType = ($jabChanged && $newRole !== $oldRole)
                            ? 'role_and_layanan_changed'
                            : ($jabChanged ? ($oldJab !== '' ? 'layanan_changed' : 'baru') : 'role_changed');
                        $this->ruleService->appendUserPlotingHistory($matchedUser, [
                            'event_type'   => $evType,
                            'source'       => 'jadwal_final',
                            'from_jabatan' => $oldJab !== '' ? $oldJab : null,
                            'to_jabatan'   => $newSchedLayanan,
                            'from_role'    => $oldRole,
                            'to_role'      => $newRole,
                            'from_tl'      => $oldTl !== '' ? $oldTl : null,
                            'to_tl'        => $newTl !== '' ? $newTl : ($oldTl !== '' ? $oldTl : null),
                            'period_label' => $curLabel,
                            'schedule_id'  => $scheduleRecord?->id,
                            'notes'        => $oldJab !== ''
                                ? "Perubahan layanan {$oldJab} → {$newSchedLayanan} pada Jadwal Final {$curLabel}"
                                : "Terjadwal pada {$newSchedLayanan} ({$curLabel})",
                            'changed_by'   => $actorName,
                        ], false);
                    }

                    if ($jabChanged || $tlChanged) {
                        $matchedUser->save();
                    }

                    if ($matchedKuota && $jabChanged) {
                        CutiKuota::where('user_id', $matchedUser->id)
                            ->where('tahun', '>=', $targetYear)
                            ->update([
                                'layanan'     => $newSchedLayanan,
                                'team_leader' => $newTl !== '' ? $newTl : $matchedKuota->team_leader,
                            ]);
                    }
                }
            }

            $nk['is_resigned'] = $isResignedNow;
            $nk['prev_layanan'] = $prevLayananOut;
            $nk['change_status'] = $changeStatus;
            $nk['change_notes'] = $changeNotes;
            $nk['acuan_layanan'] = $masterLayanan ?: null;
            $nk['acuan_mismatch'] = $acuanMismatch;
            $activeNakers[] = $nk;
        }

        // Deteksi naker aktif dari Acuan Data Naker yang tidak ada di file ALL LAYANAN
        $missingActiveFromSchedule = [];
        if (!empty($parsed['is_combined'])) {
            foreach ($users as $u) {
                $isNaker = $this->ruleService->isOperationalNakerUser($u);
                if (!$isNaker) {
                    continue;
                }
                if ($this->ruleService->isPeriodAfterResign($targetYear, $targetMonth, $u->resigned_year, $u->resigned_month)) {
                    continue;
                }
                if (!isset($matchedActiveUserIds[$u->id])) {
                    $missingActiveFromSchedule[] = [
                        'nama'    => $u->name,
                        'layanan' => $u->jabatan ?: '-',
                    ];
                }
            }
        }

        $parsed['nakers'] = $activeNakers;
        $this->recomputeParsedTotals($parsed);

        $changeSummary = [
            'layanan_changed_count'     => $layananChangedCount,
            'baru_count'                => $baruCount,
            'resign_count'              => $resignCount,
            'eliminated_resign_count'   => count($eliminatedResignNakers),
            'acuan_mismatch_count'      => count($acuanMismatches),
            'missing_schedule_count'    => count($missingActiveFromSchedule),
            'eliminated_resign_nakers'  => array_slice($eliminatedResignNakers, 0, 50),
            'resign_marked_nakers'      => array_slice($resignMarkedNakers, 0, 50),
            'mutated_nakers'            => array_slice($mutatedNakers, 0, 50),
            'acuan_mismatches'          => array_slice($acuanMismatches, 0, 30),
            'missing_from_schedule'     => array_slice($missingActiveFromSchedule, 0, 30),
        ];
        $parsed['change_summary'] = $changeSummary;

        return $changeSummary;
    }

    /**
     * Hitung ulang metrik agregat parsed schedule setelah filtering/eliminasi naker resign.
     */
    private function recomputeParsedTotals(array &$parsed): void
    {
        $layananCounts = [];
        $globalShiftSummary = [];
        $totalCells = 0;

        foreach ($parsed['nakers'] as $nk) {
            $lay = $nk['layanan'] ?: 'Tanpa Layanan';
            $layananCounts[$lay] = ($layananCounts[$lay] ?? 0) + 1;
            $totalCells += count((array)($nk['days'] ?? []));
            foreach ((array)($nk['shift_summary'] ?? []) as $code => $cnt) {
                $globalShiftSummary[$code] = ($globalShiftSummary[$code] ?? 0) + $cnt;
            }
        }

        ksort($layananCounts);
        arsort($globalShiftSummary);

        $layanansBreakdown = [];
        foreach ($layananCounts as $layName => $cnt) {
            $layanansBreakdown[] = [
                'layanan' => $layName,
                'count'   => $cnt,
            ];
        }

        $distinctLayanans = array_keys($layananCounts);
        $parsed['nakers_count'] = count($parsed['nakers']);
        $parsed['entries_count'] = $totalCells;
        $parsed['layanans_count'] = count($distinctLayanans);
        $parsed['layanans'] = $distinctLayanans;
        $parsed['layanans_breakdown'] = $layanansBreakdown;
        $parsed['shift_summary'] = $globalShiftSummary;
    }

    /**
     * Simpan baris-baris jadwal final hasil parse ke tabel cuti_final_schedule_entries.
     */
    public function persistParsedEntries(CutiFinalSchedule $schedule, array $parsed): void
    {
        $users = User::all(['id', 'name', 'email']);
        $userByNormName = [];
        $userByEmail = [];
        $userBySip = [];

        foreach ($users as $u) {
            $norm = $this->ruleService->normalizeName($u->name);
            if ($norm !== '') {
                $userByNormName[$norm] = $u->id;
            }
            $emailLower = strtolower(trim((string)$u->email));
            if ($emailLower !== '') {
                $userByEmail[$emailLower] = $u->id;
                $local = trim(explode('@', $emailLower)[0]);
                if ($local !== '') {
                    $userBySip[$local] = $u->id;
                }
            }
        }

        $now = now()->toDateTimeString();
        $rowsToInsert = [];

        foreach ($parsed['nakers'] as $idx => $nk) {
            $norm = $nk['norm_nama'];
            $emailLower = strtolower(trim((string)($nk['email_corpo'] ?? '')));
            $sipLower = strtolower(trim((string)($nk['username_sip'] ?? '')));

            $matchedUserId = $userByNormName[$norm]
                ?? ($emailLower !== '' ? ($userByEmail[$emailLower] ?? null) : null)
                ?? ($sipLower !== '' ? ($userBySip[$sipLower] ?? null) : null);

            $rowsToInsert[] = [
                'final_schedule_id' => $schedule->id,
                'user_id'           => $matchedUserId,
                'tahun'             => $parsed['tahun'],
                'bulan'             => $parsed['bulan'],
                'row_order'         => $nk['row_order'] ?: ($idx + 1),
                'nama'              => $nk['nama'],
                'norm_nama'         => $norm,
                'email_corpo'       => $nk['email_corpo'],
                'nip'               => $nk['nip'],
                'username_sip'      => $nk['username_sip'],
                'finger_id'         => $nk['finger_id'],
                'gender'            => $nk['gender'],
                'level'             => $nk['level'],
                'layanan'           => $nk['layanan'],
                'norm_layanan'      => $nk['norm_layanan'],
                'team_leader'       => $nk['team_leader'],
                'days'              => json_encode($nk['days'], JSON_UNESCAPED_UNICODE),
                'shift_summary'     => json_encode($nk['shift_summary'], JSON_UNESCAPED_UNICODE),
                'total_hari_kerja'  => $nk['total_hari_kerja'],
                'total_hari'        => $nk['total_hari'],
                'kesesuaian'        => $nk['kesesuaian'],
                'is_resigned'       => (bool)($nk['is_resigned'] ?? false),
                'prev_layanan'      => $nk['prev_layanan'] ?? null,
                'change_status'     => $nk['change_status'] ?? 'tetap',
                'change_notes'      => $nk['change_notes'] ?? null,
                'created_at'        => $now,
                'updated_at'        => $now,
            ];
        }

        foreach (array_chunk($rowsToInsert, 100) as $chunk) {
            CutiFinalScheduleEntry::insert($chunk);
        }
    }

    /**
     * Resolusi entri jadwal final aktif untuk (tahun, bulan) dengan mempertimbangkan upload gabungan & revisi layanan terbaru.
     *
     * @return array{schedule: ?CutiFinalSchedule, entries: Collection<int, CutiFinalScheduleEntry>}
     */
    public function resolveActiveScheduleEntries(int $tahun, int $bulan, ?int $specificScheduleId = null): array
    {
        if ($specificScheduleId !== null) {
            $schedule = CutiFinalSchedule::with('uploader:id,name,email,jabatan')
                ->find($specificScheduleId);
            if (!$schedule) {
                return ['schedule' => null, 'entries' => collect()];
            }
            $entries = CutiFinalScheduleEntry::where('final_schedule_id', $schedule->id)
                ->orderBy('row_order')
                ->orderBy('nama')
                ->get();
            return ['schedule' => $schedule, 'entries' => $entries];
        }

        $schedules = CutiFinalSchedule::with('uploader:id,name,email,jabatan')
            ->where('tahun', $tahun)
            ->where('bulan', $bulan)
            ->where('imported_nakers_count', '>', 0)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        if ($schedules->isEmpty()) {
            return ['schedule' => null, 'entries' => collect()];
        }

        $latestAll = $schedules->first(function (CutiFinalSchedule $s) {
            $lay = strtoupper(trim((string)$s->layanan));
            return $lay === '' || $lay === 'ALL LAYANAN' || count((array)$s->imported_layanans) > 1;
        });

        $effectiveSchedules = collect();
        foreach ($schedules as $s) {
            if ($latestAll && $s->id === $latestAll->id) {
                $effectiveSchedules->push($s);
                break; // Schedule ALL LAYANAN ini menggantikan upload lebih lama
            }
            $effectiveSchedules->push($s);
        }

        // Ambil entri terbaru per layanan dari effectiveSchedules (newest-first)
        $mergedByLayanan = [];
        $entriesBySchedule = CutiFinalScheduleEntry::whereIn('final_schedule_id', $effectiveSchedules->pluck('id'))
            ->orderBy('row_order')
            ->orderBy('nama')
            ->get()
            ->groupBy('final_schedule_id');

        foreach ($effectiveSchedules as $sched) {
            $schedEntries = $entriesBySchedule->get($sched->id, collect());
            $groupedByLay = $schedEntries->groupBy('norm_layanan');
            foreach ($groupedByLay as $normLay => $rows) {
                if (!isset($mergedByLayanan[$normLay])) {
                    $mergedByLayanan[$normLay] = $rows;
                }
            }
        }

        $resignedUsers = User::whereNotNull('resigned_year')
            ->whereNotNull('resigned_month')
            ->get(['id', 'name', 'resigned_year', 'resigned_month']);
        $resignedByUserId = [];
        $resignedByNorm = [];
        foreach ($resignedUsers as $ru) {
            if ($this->ruleService->isPeriodAfterResign($tahun, $bulan, $ru->resigned_year, $ru->resigned_month)) {
                $resignedByUserId[$ru->id] = true;
                $rn = $this->ruleService->normalizeName($ru->name);
                if ($rn !== '') {
                    $resignedByNorm[$rn] = true;
                }
            }
        }

        $allEntries = collect();
        foreach ($mergedByLayanan as $rows) {
            foreach ($rows as $r) {
                $isEliminated = ($r->user_id && isset($resignedByUserId[$r->user_id]))
                    || (!empty($r->norm_nama) && isset($resignedByNorm[$r->norm_nama]));
                if ($isEliminated) {
                    continue;
                }
                $allEntries->push($r);
            }
        }

        return [
            'schedule' => $schedules->first(),
            'entries'  => $allEntries,
        ];
    }

    /**
     * Resolusi layanan target milik user (Agent/TS) pada kumpulan entri jadwal final.
     */
    public function resolveUserMatchedLayanan(User $user, Collection $entries): array
    {
        $normName = $this->ruleService->normalizeName($user->name);
        $emailLower = strtolower(trim((string)$user->email));
        $accountLocal = $emailLower !== '' ? trim(explode('@', $emailLower)[0]) : '';

        // 1. Cocokkan langsung baris user di dalam jadwal final
        $selfEntry = $entries->first(function (CutiFinalScheduleEntry $e) use ($user, $normName, $accountLocal) {
            if ($e->user_id && (int)$e->user_id === (int)$user->id) {
                return true;
            }
            if ($normName !== '' && $e->norm_nama === $normName) {
                return true;
            }
            if ($accountLocal !== '' && strtolower(trim((string)$e->username_sip)) === $accountLocal) {
                return true;
            }
            return false;
        });

        if ($selfEntry) {
            return [
                'norm_layanan' => $selfEntry->norm_layanan,
                'layanan'      => $selfEntry->layanan,
                'self_entry'   => $selfEntry,
            ];
        }

        // 2. Fallback dari jabatan User atau CutiKuota
        $rawJab = trim((string)$user->jabatan);
        if ($rawJab === '') {
            $kuota = CutiKuota::where('user_id', $user->id)
                ->orWhere('nama', $user->name)
                ->orderByDesc('tahun')
                ->first();
            $rawJab = trim((string)($kuota?->layanan ?? ''));
        }

        if ($rawJab === '') {
            return [
                'norm_layanan' => null,
                'layanan'      => '',
                'self_entry'   => null,
            ];
        }

        $targetNorm = $this->normalizeLayananKey($rawJab);
        $directMatch = $entries->first(fn(CutiFinalScheduleEntry $e) => $e->norm_layanan === $targetNorm);
        if ($directMatch) {
            return [
                'norm_layanan' => $directMatch->norm_layanan,
                'layanan'      => $directMatch->layanan,
                'self_entry'   => null,
            ];
        }

        $targetAlias = $this->canonicalLayananAlias($rawJab);
        $aliasMatch = $entries->first(fn(CutiFinalScheduleEntry $e) => $this->canonicalLayananAlias($e->layanan) === $targetAlias);
        if ($aliasMatch) {
            return [
                'norm_layanan' => $aliasMatch->norm_layanan,
                'layanan'      => $aliasMatch->layanan,
                'self_entry'   => null,
            ];
        }

        return [
            'norm_layanan' => $targetNorm,
            'layanan'      => $rawJab,
            'self_entry'   => null,
        ];
    }

    /**
     * Hitung ulang ringkasan kode shift dan total hari kerja pada baris jadwal final.
     *
     * @param array<int|string, string> $days
     * @return array{days: array<string, string>, shift_summary: array<string, int>, total_hari_kerja: int, total_hari: int}
     */
    public function recomputeRowShiftStats(array $days): array
    {
        $cleanDays = [];
        $shiftSummary = [];
        $workingDays = 0;

        foreach ($days as $dayNum => $rawCode) {
            $num = (int)$dayNum;
            $code = strtoupper(trim((string)$rawCode));
            if ($num <= 0 || $code === '') {
                continue;
            }
            $dKey = (string)$num;
            $cleanDays[$dKey] = $code;
            $shiftSummary[$code] = ($shiftSummary[$code] ?? 0) + 1;

            $cat = self::classifyShiftCode($code);
            if ($cat === 'SHIFT' || $cat === 'TRAINING') {
                $workingDays++;
            }
        }
        ksort($cleanDays, SORT_NUMERIC);

        return [
            'days'             => $cleanDays,
            'shift_summary'    => $shiftSummary,
            'total_hari_kerja' => $workingDays,
            'total_hari'       => count($cleanDays),
        ];
    }

    /**
     * Cocokkan entri jadwal final milik seorang naker berdasarkan user_id, nama ternormalisasi, atau SIP.
     */
    private function findMatchingScheduleEntriesForNaker(Collection $entries, string $nama, ?int $userId = null): Collection
    {
        $normNama = $this->ruleService->normalizeName($nama);
        $user = $userId ? User::find($userId) : $this->ruleService->resolveMatchedUser($nama);
        $accountLocal = ($user && !empty($user->email))
            ? strtolower(trim(explode('@', (string)$user->email)[0] ?? ''))
            : '';

        return $entries->filter(function (CutiFinalScheduleEntry $e) use ($userId, $user, $normNama, $accountLocal) {
            $effectiveUserId = $userId ?: $user?->id;
            if ($effectiveUserId && $e->user_id && (int)$e->user_id === (int)$effectiveUserId) {
                return true;
            }
            if ($normNama !== '' && $e->norm_nama === $normNama) {
                return true;
            }
            if ($accountLocal !== '' && strtolower(trim((string)$e->username_sip)) === $accountLocal) {
                return true;
            }
            return false;
        })->values();
    }

    /**
     * Terapkan perubahan kode shift (mis. CTD insidental) langsung ke Jadwal Final Bulanan terunggah.
     *
     * @return array{updated: bool, previous_code: string|null, schedule_id: int|null, schedule_title: string|null}
     */
    public function applyShiftCodeOverrideForNaker(
        string $nama,
        ?int $userId,
        string $tanggal,
        string $newCode = 'CTD'
    ): array {
        $dt = Carbon::parse($tanggal);
        $year = (int)$dt->year;
        $month = (int)$dt->month;
        $dayKey = (string)((int)$dt->day);
        $code = strtoupper(trim($newCode));

        $resolved = $this->resolveActiveScheduleEntries($year, $month);
        $entries = $resolved['entries'] ?? collect();
        if ($entries->isEmpty()) {
            return [
                'updated'        => false,
                'previous_code'  => null,
                'schedule_id'    => null,
                'schedule_title' => null,
            ];
        }

        $matched = $this->findMatchingScheduleEntriesForNaker($entries, $nama, $userId);
        if ($matched->isEmpty()) {
            return [
                'updated'        => false,
                'previous_code'  => null,
                'schedule_id'    => null,
                'schedule_title' => $resolved['schedule']?->title,
            ];
        }

        $previousCode = null;
        $scheduleId = null;
        foreach ($matched as $entry) {
            $days = is_array($entry->days) ? $entry->days : [];
            if ($previousCode === null) {
                $rawPrev = $days[$dayKey] ?? ($days[(int)$dayKey] ?? null);
                $previousCode = $rawPrev !== null ? strtoupper(trim((string)$rawPrev)) : null;
            }
            unset($days[(int)$dayKey]);
            $days[$dayKey] = $code;

            $stats = $this->recomputeRowShiftStats($days);
            $entry->days = $stats['days'];
            $entry->shift_summary = $stats['shift_summary'];
            $entry->total_hari_kerja = $stats['total_hari_kerja'];
            $entry->total_hari = $stats['total_hari'];
            $entry->save();
            $scheduleId = (int)$entry->final_schedule_id;
        }

        return [
            'updated'        => true,
            'previous_code'  => $previousCode,
            'schedule_id'    => $scheduleId,
            'schedule_title' => $resolved['schedule']?->title,
        ];
    }

    /**
     * Kembalikan kode shift semula pada Jadwal Bulanan ketika pencatatan CTD dibatalkan.
     */
    public function revertCtdOnFinalScheduleEntries(
        string $nama,
        ?int $userId,
        string $tanggal,
        ?string $previousCode = null
    ): bool {
        $dt = Carbon::parse($tanggal);
        $year = (int)$dt->year;
        $month = (int)$dt->month;
        $dayKey = (string)((int)$dt->day);

        $resolved = $this->resolveActiveScheduleEntries($year, $month);
        $entries = $resolved['entries'] ?? collect();
        if ($entries->isEmpty()) {
            return false;
        }

        $matched = $this->findMatchingScheduleEntriesForNaker($entries, $nama, $userId);
        if ($matched->isEmpty()) {
            return false;
        }

        $revertedAny = false;
        $prevClean = strtoupper(trim((string)$previousCode));
        foreach ($matched as $entry) {
            $days = is_array($entry->days) ? $entry->days : [];
            $curCode = strtoupper(trim((string)($days[$dayKey] ?? ($days[(int)$dayKey] ?? ''))));
            if ($curCode !== 'CTD') {
                continue;
            }

            unset($days[(int)$dayKey], $days[$dayKey]);
            if ($prevClean !== '' && $prevClean !== 'CTD') {
                $days[$dayKey] = $prevClean;
            }

            $stats = $this->recomputeRowShiftStats($days);
            $entry->days = $stats['days'];
            $entry->shift_summary = $stats['shift_summary'];
            $entry->total_hari_kerja = $stats['total_hari_kerja'];
            $entry->total_hari = $stats['total_hari'];
            $entry->save();
            $revertedAny = true;
        }

        return $revertedAny;
    }

    /**
     * Terapkan jadwal harian (termasuk tukar shift) dari upload Jadwal Break Harian DC terbaru per tanggal
     * ke entri Jadwal Final Bulanan agar tampilan harian Naker otomatis mengikuti jadwal break terbaru.
     */
    public function overlayActiveDailyBreaksOntoEntries(Collection $entries, int $year, int $month): void
    {
        if ($entries->isEmpty()) {
            return;
        }

        $latestIdsByDate = DailyBreakSchedule::query()
            ->where('tahun', $year)
            ->where('bulan', $month)
            ->orderByDesc('id')
            ->get(['id', 'schedule_date'])
            ->unique(fn(DailyBreakSchedule $s) => $s->schedule_date instanceof Carbon
                ? $s->schedule_date->format('Y-m-d')
                : (string)$s->schedule_date)
            ->pluck('id')
            ->values();

        if ($latestIdsByDate->isEmpty()) {
            return;
        }

        $breakEntries = DailyBreakEntry::whereIn('daily_break_schedule_id', $latestIdsByDate)
            ->where(function ($q) {
                $q->where('section', '!=', 'OFF_ROSTER')
                    ->orWhere('is_shift_swapped', true);
            })
            ->get();

        if ($breakEntries->isEmpty()) {
            return;
        }

        foreach ($breakEntries as $be) {
            $dateStr = $be->schedule_date instanceof Carbon
                ? $be->schedule_date->format('Y-m-d')
                : (string)$be->schedule_date;
            if (!$dateStr) {
                continue;
            }
            $dt = Carbon::parse($dateStr);
            if ((int)$dt->year !== $year || (int)$dt->month !== $month) {
                continue;
            }

            $matched = $this->findMatchingScheduleEntriesForNaker($entries, (string)$be->nama, $be->user_id);
            if ($matched->isEmpty() && !empty($be->username_sip)) {
                $sipLower = strtolower(trim((string)$be->username_sip));
                $matched = $entries->filter(
                    fn(CutiFinalScheduleEntry $e) => strtolower(trim((string)$e->username_sip)) === $sipLower
                )->values();
            }
            if ($matched->isEmpty() && !empty($be->finger_id)) {
                $fingerClean = trim((string)$be->finger_id);
                $matched = $entries->filter(
                    fn(CutiFinalScheduleEntry $e) => trim((string)$e->finger_id) === $fingerClean
                )->values();
            }
            if ($matched->isEmpty()) {
                continue;
            }

            $dayKey = (string)((int)$dt->day);
            $newCode = strtoupper(trim((string)($be->shift_code ?? '')));

            foreach ($matched as $entry) {
                $days = is_array($entry->days) ? $entry->days : [];
                $prevFinalCode = strtoupper(trim((string)($days[$dayKey] ?? ($days[(int)$dayKey] ?? ''))));

                if ($newCode !== '') {
                    unset($days[(int)$dayKey]);
                    $days[$dayKey] = $newCode;
                    $stats = $this->recomputeRowShiftStats($days);
                    $entry->days = $stats['days'];
                    $entry->shift_summary = $stats['shift_summary'];
                    $entry->total_hari_kerja = $stats['total_hari_kerja'];
                    $entry->total_hari = $stats['total_hari'];
                }

                $overrides = $entry->getAttribute('break_daily_by_date');
                if (!is_array($overrides)) {
                    $overrides = [];
                }

                $effectiveOrigShift = $be->original_shift_code
                    ? strtoupper(trim((string)$be->original_shift_code))
                    : ($prevFinalCode !== '' ? $prevFinalCode : null);

                $changedFromFinal = ($prevFinalCode !== '' && $newCode !== '' && $prevFinalCode !== $newCode);
                $overrides[$dateStr] = [
                    'date'                  => $dateStr,
                    'shift_code'            => $newCode !== '' ? $newCode : ($prevFinalCode !== '' ? $prevFinalCode : null),
                    'original_shift_code'   => $effectiveOrigShift,
                    'is_shift_swapped'      => (bool)$be->is_shift_swapped || $changedFromFinal,
                    'is_break_swapped'      => (bool)$be->is_break_swapped,
                    'swapped_with'          => $be->swapped_with,
                    'cubicle'               => $be->cubicle,
                    'break1_start'          => $be->break1_start,
                    'break1_end'            => $be->break1_end,
                    'break1_duration'       => $be->break1_duration,
                    'break2_start'          => $be->break2_start,
                    'break2_end'            => $be->break2_end,
                    'break2_duration'       => $be->break2_duration,
                    'forecast_break1_start' => $be->forecast_break1_start,
                    'forecast_break1_end'   => $be->forecast_break1_end,
                    'forecast_break2_start' => $be->forecast_break2_start,
                    'forecast_break2_end'   => $be->forecast_break2_end,
                    'actual_break1_start'   => $be->actual_break1_start,
                    'actual_break1_end'     => $be->actual_break1_end,
                    'actual_break1_status'  => $be->actual_break1_status,
                    'actual_break2_start'   => $be->actual_break2_start,
                    'actual_break2_end'     => $be->actual_break2_end,
                    'actual_break2_status'  => $be->actual_break2_status,
                    'status_category'       => $be->status_category,
                    'keterangan'            => $be->keterangan,
                ];
                $entry->setAttribute('break_daily_by_date', $overrides);
            }
        }
    }

    /**
     * Pastikan CTD insidental aktif pada bulan/tahun target juga tampil di entri Jadwal Bulanan meskipun upload dilakukan belakangan.
     */
    public function overlayActiveCtdOntoEntries(Collection $entries, int $year, int $month): void
    {
        if ($entries->isEmpty()) {
            return;
        }

        $dtStart = Carbon::createFromDate($year, $month, 1)->startOfMonth()->format('Y-m-d');
        $dtEnd = Carbon::createFromDate($year, $month, 1)->endOfMonth()->format('Y-m-d');

        $ctdRows = CutiRequest::where('request_type', 'CTD')
            ->whereIn('status', ['APPROVED_SESUAI', 'APPROVED_SWITCH'])
            ->whereDate('start_date', '<=', $dtEnd)
            ->whereDate('end_date', '>=', $dtStart)
            ->get();

        if ($ctdRows->isEmpty()) {
            return;
        }

        foreach ($ctdRows as $ctdReq) {
            $matched = $this->findMatchingScheduleEntriesForNaker($entries, (string)$ctdReq->nama, $ctdReq->user_id);
            if ($matched->isEmpty()) {
                continue;
            }

            $dates = !empty($ctdReq->dates_approved)
                ? (array)$ctdReq->dates_approved
                : (!empty($ctdReq->dates_requested) ? (array)$ctdReq->dates_requested : [$ctdReq->start_date?->format('Y-m-d')]);

            foreach ($dates as $dStr) {
                if (!$dStr) continue;
                $dt = Carbon::parse($dStr);
                if ((int)$dt->year !== $year || (int)$dt->month !== $month) {
                    continue;
                }
                $dayKey = (string)((int)$dt->day);
                foreach ($matched as $entry) {
                    $days = is_array($entry->days) ? $entry->days : [];
                    unset($days[(int)$dayKey]);
                    $days[$dayKey] = 'CTD';
                    $stats = $this->recomputeRowShiftStats($days);
                    $entry->days = $stats['days'];
                    $entry->shift_summary = $stats['shift_summary'];
                    $entry->total_hari_kerja = $stats['total_hari_kerja'];
                    $entry->total_hari = $stats['total_hari'];
                }
            }
        }
    }

    /**
     * Bangun struktur tanggal dan kelompok minggu (Senin–Minggu) untuk bulan kalender.
     *
     * @return array{dates: array<int, array<string, mixed>>, weeks: array<int, array<string, mixed>>, default_week_index: int}
     */
    public function buildMonthCalendarAndWeeks(int $year, int $month): array
    {
        $dtStart = Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $daysInMonth = $dtStart->daysInMonth;
        $nowWib = Carbon::now('Asia/Jakarta');
        $isCurrentMonth = ((int)$nowWib->year === $year && (int)$nowWib->month === $month);
        $todayDay = (int)$nowWib->day;
        $shortMonth = self::MONTH_SHORT_ID[$month] ?? (string)$month;

        $dates = [];
        $weeks = [];
        $weekIdx = 1;
        $currentWeekDays = [];
        $defaultWeekIndex = 1;

        for ($d = 1; $d <= $daysInMonth; $d++) {
            $cur = Carbon::createFromDate($year, $month, $d);
            $dayNameEn = $cur->format('l');

            // Mulai minggu baru setiap Senin (kecuali tanggal 1 yang langsung masuk Minggu 1)
            if ($d > 1 && $dayNameEn === 'Monday') {
                $weeks[] = $this->formatWeekBucket($weekIdx, $currentWeekDays, $shortMonth, $isCurrentMonth, $todayDay, $year, $month);
                if ($isCurrentMonth && in_array($todayDay, $currentWeekDays, true)) {
                    $defaultWeekIndex = $weekIdx;
                }
                $weekIdx++;
                $currentWeekDays = [];
            }

            $currentWeekDays[] = $d;
            $dates[] = [
                'day'         => $d,
                'month'       => $month,
                'year'        => $year,
                'date'        => $cur->format('Y-m-d'),
                'day_name'    => self::DAY_NAMES_ID[$dayNameEn] ?? substr($dayNameEn, 0, 3),
                'day_name_en' => $dayNameEn,
                'is_weekend'  => in_array($dayNameEn, ['Saturday', 'Sunday'], true),
                'is_today'    => $isCurrentMonth && $d === $todayDay,
                'week_index'  => $weekIdx,
                'week_key'    => "{$year}-{$month}-w{$weekIdx}",
            ];
        }

        if (!empty($currentWeekDays)) {
            $weeks[] = $this->formatWeekBucket($weekIdx, $currentWeekDays, $shortMonth, $isCurrentMonth, $todayDay, $year, $month);
            if ($isCurrentMonth && in_array($todayDay, $currentWeekDays, true)) {
                $defaultWeekIndex = $weekIdx;
            }
        }

        return [
            'dates'              => $dates,
            'weeks'              => $weeks,
            'default_week_index' => $defaultWeekIndex,
        ];
    }

    private function formatWeekBucket(
        int $weekIdx,
        array $days,
        string $shortMonth,
        bool $isCurrentMonth,
        int $todayDay,
        ?int $year = null,
        ?int $month = null
    ): array {
        $startDay = $days[0];
        $endDay = end($days);
        $rangeLabel = ($startDay === $endDay)
            ? "{$startDay} {$shortMonth}"
            : "{$startDay}–{$endDay} {$shortMonth}";

        return [
            'week_index'      => $weekIdx,
            'week_key'        => ($year && $month) ? "{$year}-{$month}-w{$weekIdx}" : "w{$weekIdx}",
            'year'            => $year,
            'month'           => $month,
            'month_short'     => $shortMonth,
            'label'           => "Minggu {$weekIdx}",
            'range_label'     => $rangeLabel,
            'start_day'       => $startDay,
            'end_day'         => $endDay,
            'days'            => $days,
            'is_current_week' => $isCurrentMonth && in_array($todayDay, $days, true),
            'is_next_month'   => false,
            'has_schedule'    => true,
        ];
    }

    /**
     * Visibilitas jadwal per minggu KHUSUS role Agent:
     * - Minggu yang sudah berjalan dan sedang berjalan TETAP ditampilkan secara kumulatif (Minggu 1 s/d Minggu berjalan).
     * - Minggu selanjutnya baru terbuka saat minggu berjalan mencapai H-2 sebelum berakhir (sisa <= 2 hari).
     * - Saat akhir bulan H-2 (sisa <= 2 hari sebelum akhir bulan), Minggu 1 bulan berikutnya ikut tampil.
     */
    public function computeAgentWeekVisibility(?Carbon $nowWib = null): array
    {
        $now = ($nowWib ?? Carbon::now('Asia/Jakarta'))->copy()->timezone('Asia/Jakarta');
        $curY = (int)$now->year;
        $curM = (int)$now->month;
        $curD = (int)$now->day;

        $curCal = $this->buildMonthCalendarAndWeeks($curY, $curM);
        $curWeeks = $curCal['weeks'];
        $runningIdx = (int)$curCal['default_week_index'];
        $runningWeek = collect($curWeeks)->firstWhere('week_index', $runningIdx) ?? $curWeeks[0];

        $daysRemainingInWeek = (int)$runningWeek['end_day'] - $curD;
        $daysInMonth = count($curCal['dates']);
        $daysRemainingInMonth = $daysInMonth - $curD;

        $isH2Window = $daysRemainingInWeek <= 2;
        $isLastWeekOfMonth = $runningIdx >= count($curWeeks);
        $isMonthEndH2 = $daysRemainingInMonth <= 2;

        // Kumulatif: Minggu 1..runningIdx selalu tetap tampil (+1 jika H-2 dan bukan minggu terakhir bulan ini)
        $maxVisibleWeekIndex = ($isH2Window && !$isLastWeekOfMonth) ? ($runningIdx + 1) : $runningIdx;
        $allowedWeeks = array_values(array_filter(
            $curWeeks,
            fn($wk) => (int)$wk['week_index'] <= $maxVisibleWeekIndex
        ));

        $nextDt = Carbon::createFromDate($curY, $curM, 1)->addMonth();
        $nextY = (int)$nextDt->year;
        $nextM = (int)$nextDt->month;
        $nextWeekMeta = null;

        if ($isMonthEndH2) {
            $nextCal = $this->buildMonthCalendarAndWeeks($nextY, $nextM);
            if (!empty($nextCal['weeks'])) {
                $w1 = $nextCal['weeks'][0];
                $nextShort = self::MONTH_SHORT_ID[$nextM] ?? (string)$nextM;
                $w1['label'] = "Minggu 1 {$nextShort}";
                $w1['is_current_week'] = false;
                $w1['is_next_month'] = true;
                $allowedWeeks[] = $w1;
                $nextWeekMeta = $w1;
            }
        }

        return [
            'current_year'           => $curY,
            'current_month'          => $curM,
            'current_day'            => $curD,
            'running_week_index'     => $runningIdx,
            'running_week_key'       => $runningWeek['week_key'],
            'max_visible_week_index' => $maxVisibleWeekIndex,
            'days_remaining_in_week' => max(0, $daysRemainingInWeek),
            'is_h2_window'           => $isH2Window,
            'is_month_end_h2'        => $isMonthEndH2,
            'next_year'              => $nextY,
            'next_month'             => $nextM,
            'next_month_week'        => $nextWeekMeta,
            'allowed_weeks'          => $allowedWeeks,
            'cur_calendar'           => $curCal,
        ];
    }

    /**
     * Pembaca sheet Excel/CSV lintas format (digunakan juga oleh LabulImportService).
     *
     * @return array<int, array{name: string, rows: array<int, array<int, mixed>>}>
     */
    public function readRawSheets(string $filePath, string $ext = 'xlsx'): array
    {
        if (strtolower($ext) === 'csv') {
            return [['name' => 'CSV', 'rows' => $this->readCsvSheet($filePath)]];
        }
        return $this->readSpreadsheetSheets($filePath, $ext);
    }

    /**
     * Baca workbook Excel dengan memprioritaskan sheet GABUNGAN bila ada dan membatasi kolom/baris.
     * Jika PhpOffice\PhpSpreadsheet tidak tersedia di server, gunakan native reader ZIP+XML untuk .xlsx.
     *
     * @return array<int, array{name: string, rows: array<int, array<int, mixed>>}>
     */
    private function readSpreadsheetSheets(string $filePath, string $ext = 'xlsx'): array
    {
        if (!class_exists(IOFactory::class)) {
            if ($ext === 'xls') {
                throw new \InvalidArgumentException(
                    'Format .xls lawas membutuhkan pustaka PhpSpreadsheet di server. Silakan simpan ulang sebagai .xlsx atau .csv.'
                );
            }
            return $this->readXlsxSheetsNative($filePath);
        }

        if ($ext === 'xlsx' && class_exists(\ZipArchive::class)) {
            try {
                $reader = IOFactory::createReaderForFile($filePath);
            } catch (\Throwable) {
                return $this->readXlsxSheetsNative($filePath);
            }
        } else {
            $reader = IOFactory::createReaderForFile($filePath);
        }

        $reader->setReadDataOnly(true);

        $targetSheetNames = [];
        if (method_exists($reader, 'listWorksheetNames')) {
            $allNames = $reader->listWorksheetNames($filePath);
            $targetSheetNames = $this->selectPrioritySheetNames($allNames);

            if (!empty($targetSheetNames) && method_exists($reader, 'setLoadSheetsOnly')) {
                $reader->setLoadSheetsOnly($targetSheetNames);
            }
        }

        // Batasi pembacaan hingga 80 kolom dan 2500 baris untuk mencegah bottleneck memori akibat format sel kosong hingga kolom XFD
        if (method_exists($reader, 'setReadFilter') && interface_exists(IReadFilter::class)) {
            $reader->setReadFilter(new class implements IReadFilter {
                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    if ($row > 2500) {
                        return false;
                    }
                    return Coordinate::columnIndexFromString($columnAddress) <= 80;
                }
            });
        }

        $spreadsheet = $reader->load($filePath);
        $result = [];

        foreach ($spreadsheet->getAllSheets() as $ws) {
            $sheetName = $ws->getTitle();
            $hRow = min(2500, $ws->getHighestDataRow());
            $hColIdx = min(79, Coordinate::columnIndexFromString($ws->getHighestDataColumn()) - 1);
            if ($hRow < 2 || $hColIdx < 2) {
                continue;
            }

            $rows = [];
            for ($r = 1; $r <= $hRow; $r++) {
                $rowArr = [];
                $formulaOverrideCols = [];
                for ($c = 0; $c <= $hColIdx; $c++) {
                    $cell = $ws->getCell([$c + 1, $r]);
                    $rawVal = $cell->getValue();
                    if ($r <= 15 && is_string($rawVal) && str_starts_with($rawVal, '=')) {
                        $calc = $cell->getOldCalculatedValue();
                        $rowArr[] = $this->resolveCellRawOrFormulaValue($rawVal, $calc, $formulaOverrideCols, $c);
                    } elseif (is_string($rawVal) && str_starts_with($rawVal, '=')) {
                        $calc = $cell->getOldCalculatedValue();
                        $rowArr[] = ($calc !== null && $calc !== '') ? $calc : $rawVal;
                    } else {
                        $rowArr[] = $rawVal;
                    }
                }
                $rows[] = $rowArr;
            }

            $result[] = [
                'name' => $sheetName,
                'rows' => $rows,
            ];
        }

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        return $result;
    }

    /**
     * Tentukan daftar nama sheet prioritas (dahulukan sheet GABUNGAN bila ada).
     *
     * @param string[] $allNames
     * @return string[]
     */
    private function selectPrioritySheetNames(array $allNames): array
    {
        foreach ($allNames as $name) {
            $upper = strtoupper(trim($name));
            if ($upper === 'GABUNGAN' || preg_match('/^JADWAL\s*GABUNGAN|ALL\s*LAYANAN/i', $upper)) {
                return [$name];
            }
        }

        $targets = [];
        foreach ($allNames as $name) {
            $skip = false;
            foreach (self::SKIP_SHEET_PATTERNS as $pat) {
                if (preg_match($pat, trim($name))) {
                    $skip = true;
                    break;
                }
            }
            if (!$skip) {
                $targets[] = $name;
            }
        }

        return $targets;
    }

    /**
     * Buka arsip .xlsx memakai ZipArchive atau fallback Pure-PHP ZIP.
     *
     * @return array{get: \Closure(string): ?string, list: \Closure(): array<int, string>, close: ?\Closure(): void}
     */
    public function openXlsxZipReader(string $filePath, bool $forcePurePhpZip = false): array
    {
        if (!$forcePurePhpZip && class_exists(\ZipArchive::class)) {
            $za = new \ZipArchive();
            if ($za->open($filePath) !== true) {
                throw new \RuntimeException('File .xlsx tidak dapat dibuka sebagai arsip ZIP yang valid.');
            }
            return [
                'get' => function (string $name) use ($za): ?string {
                    $content = $za->getFromName($name);
                    if ($content !== false) {
                        return $content;
                    }
                    $idx = $za->locateName($name, \ZipArchive::FL_NOCASE);
                    if ($idx !== false) {
                        $c2 = $za->getFromIndex($idx);
                        return $c2 !== false ? $c2 : null;
                    }
                    return null;
                },
                'list' => function () use ($za): array {
                    $names = [];
                    for ($i = 0; $i < $za->numFiles; $i++) {
                        $names[] = (string)$za->getNameIndex($i);
                    }
                    return $names;
                },
                'close' => fn() => $za->close(),
            ];
        }

        $pure = $this->openPurePhpZipArchive($filePath);
        return [
            'get'   => $pure['get'],
            'list'  => $pure['list'],
            'close' => null,
        ];
    }

    /**
     * Reader .xlsx native berbasis ZipArchive + SimpleXML, dengan fallback Pure-PHP ZIP (PKZIP + gzinflate) bila ekstensi php-zip tidak terpasang.
     *
     * @return array<int, array{name: string, rows: array<int, array<int, mixed>>}>
     */
    public function readXlsxSheetsNative(string $filePath, bool $forcePurePhpZip = false): array
    {
        $reader = $this->openXlsxZipReader($filePath, $forcePurePhpZip);
        $getEntry = $reader['get'];
        $listNames = $reader['list'];
        $closer = $reader['close'];

        try {
            // 1. Baca Shared Strings
            $sharedStrings = [];
            $sstContent = $getEntry('xl/sharedStrings.xml');
            if ($sstContent !== null) {
                $sstXml = @simplexml_load_string($sstContent, 'SimpleXMLElement', LIBXML_NOCDATA);
                if ($sstXml !== false) {
                    foreach ($sstXml->si as $si) {
                        if (isset($si->t)) {
                            $sharedStrings[] = (string)$si->t;
                        } elseif (isset($si->r)) {
                            $buf = '';
                            foreach ($si->r as $run) {
                                $buf .= (string)($run->t ?? '');
                            }
                            $sharedStrings[] = $buf;
                        } else {
                            $sharedStrings[] = '';
                        }
                    }
                }
            }

            // 2. Peta nama & lokasi sheet dari workbook.xml + workbook.xml.rels
            $sheetEntries = [];
            $wbContent = $getEntry('xl/workbook.xml');
            $relsContent = $getEntry('xl/_rels/workbook.xml.rels');
            if ($wbContent !== null && $relsContent !== null) {
                $wbXml = @simplexml_load_string($wbContent, 'SimpleXMLElement', LIBXML_NOCDATA);
                $relsXml = @simplexml_load_string($relsContent, 'SimpleXMLElement', LIBXML_NOCDATA);
                if ($wbXml !== false && $relsXml !== false) {
                    $relTargets = [];
                    foreach ($relsXml->Relationship as $rel) {
                        $id = (string)($rel['Id'] ?? '');
                        $target = ltrim(str_replace('\\', '/', (string)($rel['Target'] ?? '')), '/');
                        $target = preg_replace('#^(\.\./|\./)+#', '', $target);
                        if ($id !== '' && $target !== '') {
                            $relTargets[$id] = str_starts_with($target, 'xl/') ? $target : ('xl/' . $target);
                        }
                    }
                    if (isset($wbXml->sheets->sheet)) {
                        foreach ($wbXml->sheets->sheet as $sheetNode) {
                            $sheetTitle = (string)($sheetNode['name'] ?? '');
                            $rAttrs = $sheetNode->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                            $rId = (string)($rAttrs['id'] ?? '');
                            if ($rId !== '' && isset($relTargets[$rId])) {
                                $sheetEntries[] = [
                                    'name' => $sheetTitle ?: basename($relTargets[$rId]),
                                    'path' => $relTargets[$rId],
                                ];
                            }
                        }
                    }
                }
            }

            if (empty($sheetEntries)) {
                $paths = [];
                foreach ($listNames() as $name) {
                    if (preg_match('#^xl/worksheets/sheet\d+\.xml$#i', $name)) {
                        $paths[] = $name;
                    }
                }
                natsort($paths);
                foreach ($paths as $idx => $p) {
                    $sheetEntries[] = ['name' => 'Sheet ' . ($idx + 1), 'path' => $p];
                }
            } else {
                $priorityNames = $this->selectPrioritySheetNames(array_column($sheetEntries, 'name'));
                if (!empty($priorityNames)) {
                    $allowed = array_flip($priorityNames);
                    $filtered = array_values(array_filter(
                        $sheetEntries,
                        fn($e) => isset($allowed[$e['name']])
                    ));
                    if (!empty($filtered)) {
                        $sheetEntries = $filtered;
                    }
                }
            }

            // 3. Parse worksheet target (maks 2500 baris & 80 kolom)
            $result = [];
            foreach ($sheetEntries as $entry) {
                $wsContent = $getEntry($entry['path']);
                if ($wsContent === null) {
                    continue;
                }
                $wsXml = @simplexml_load_string($wsContent, 'SimpleXMLElement', LIBXML_NOCDATA);
                if ($wsXml === false || !isset($wsXml->sheetData->row)) {
                    continue;
                }

                $rows = [];
                foreach ($wsXml->sheetData->row as $rowNode) {
                    $rIdx = isset($rowNode['r']) ? max(0, ((int)$rowNode['r']) - 1) : count($rows);
                    if ($rIdx >= 2500) {
                        break;
                    }
                    while (count($rows) < $rIdx) {
                        $rows[] = [];
                    }

                    $rowArr = [];
                    $cursor = 0;
                    $formulaOverrideCols = [];
                    foreach ($rowNode->c as $cellNode) {
                        $ref = (string)($cellNode['r'] ?? '');
                        if ($ref !== '' && preg_match('/^([A-Z]+)\d+$/i', $ref, $m)) {
                            $cIdx = $this->excelColLettersToIndex($m[1]);
                        } else {
                            $cIdx = $cursor;
                        }
                        $cursor = $cIdx + 1;
                        if ($cIdx >= 80) {
                            continue;
                        }

                        $type = (string)($cellNode['t'] ?? '');
                        $formulaStr = isset($cellNode->f) ? ('=' . (string)$cellNode->f) : null;
                        $cachedText = (isset($cellNode->v) && (string)$cellNode->v !== '') ? (string)$cellNode->v : null;
                        if ($type === 's') {
                            $val = $sharedStrings[(int)$cellNode->v] ?? '';
                        } elseif ($type === 'inlineStr') {
                            if (isset($cellNode->is->t)) {
                                $val = (string)$cellNode->is->t;
                            } elseif (isset($cellNode->is->r)) {
                                $val = '';
                                foreach ($cellNode->is->r as $run) {
                                    $val .= (string)($run->t ?? '');
                                }
                            } else {
                                $val = '';
                            }
                        } elseif ($type === 'b') {
                            $val = ((string)($cellNode->v ?? '') === '1') ? 'TRUE' : 'FALSE';
                        } elseif ($type === 'e') {
                            $val = '';
                        } elseif ($rIdx < 15 && $formulaStr !== null) {
                            $val = $this->resolveCellRawOrFormulaValue($formulaStr, $cachedText, $formulaOverrideCols, $cIdx);
                        } elseif ($cachedText !== null) {
                            $val = $cachedText;
                        } elseif ($formulaStr !== null) {
                            $val = $formulaStr;
                        } else {
                            $val = '';
                        }

                        $rowArr[$cIdx] = $val;
                    }

                    if (!empty($rowArr)) {
                        $lastKey = max(array_keys($rowArr));
                        $dense = [];
                        for ($k = 0; $k <= $lastKey; $k++) {
                            $dense[] = $rowArr[$k] ?? '';
                        }
                        $rows[$rIdx] = $dense;
                    } else {
                        $rows[$rIdx] = [];
                    }
                }

                if (count($rows) >= 2) {
                    $result[] = [
                        'name' => $entry['name'],
                        'rows' => array_values($rows),
                    ];
                }
            }

            return $result;
        } finally {
            if ($closer !== null) {
                $closer();
            }
        }
    }

    /**
     * Pembaca arsip ZIP murni berbasis Central Directory + gzinflate tanpa memerlukan ekstensi php-zip.
     *
     * @return array{get: \Closure(string): ?string, list: \Closure(): array<int, string>}
     */
    private function openPurePhpZipArchive(string $filePath): array
    {
        if (!function_exists('gzinflate')) {
            throw new \RuntimeException('Ekstensi PHP zip dan zlib tidak tersedia di server untuk membaca file .xlsx.');
        }

        $bin = @file_get_contents($filePath);
        if ($bin === false || strlen($bin) < 22) {
            throw new \RuntimeException('File .xlsx tidak dapat dibaca.');
        }

        $len = strlen($bin);
        $minSearch = max(0, $len - 65557);
        $eocdPos = strrpos($bin, "\x50\x4b\x05\x06", $minSearch);
        if ($eocdPos === false) {
            throw new \RuntimeException('File .xlsx bukan arsip PKZIP yang valid (EOCD tidak ditemukan).');
        }

        $eocd = unpack('vtotalEntries/VcdSize/VcdOffset', substr($bin, $eocdPos + 10, 10));
        $totalEntries = (int)($eocd['totalEntries'] ?? 0);
        $cdOffset = (int)($eocd['cdOffset'] ?? 0);

        $index = [];
        $indexLower = [];
        $pos = $cdOffset;

        for ($i = 0; $i < $totalEntries && ($pos + 46) <= $eocdPos; $i++) {
            if (substr($bin, $pos, 4) !== "\x50\x4b\x01\x02") {
                break;
            }
            // Offset header Central Directory: method at +10, compSize at +20, nameLen at +28, extraLen at +30, commentLen at +32, localHeaderOffset at +42
            $methodHdr = unpack('vmethod', substr($bin, $pos + 10, 2));
            $sizesHdr = unpack('VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen', substr($bin, $pos + 20, 14));
            $localHdr = unpack('VlocalOffset', substr($bin, $pos + 42, 4));

            $nameLen = (int)$sizesHdr['nameLen'];
            $extraLen = (int)$sizesHdr['extraLen'];
            $commentLen = (int)$sizesHdr['commentLen'];
            $entryName = str_replace('\\', '/', substr($bin, $pos + 46, $nameLen));

            $meta = [
                'method'      => (int)$methodHdr['method'],
                'compSize'    => (int)$sizesHdr['compSize'],
                'localOffset' => (int)$localHdr['localOffset'],
            ];
            $index[$entryName] = $meta;
            $indexLower[strtolower($entryName)] = $meta;

            $pos += 46 + $nameLen + $extraLen + $commentLen;
        }

        if (empty($index)) {
            throw new \RuntimeException('Struktur arsip file .xlsx kosong atau tidak valid.');
        }

        $getEntry = function (string $name) use (&$bin, $index, $indexLower, $len): ?string {
            $norm = ltrim(str_replace('\\', '/', $name), '/');
            $meta = $index[$norm] ?? ($indexLower[strtolower($norm)] ?? null);
            if ($meta === null) {
                return null;
            }
            $lo = $meta['localOffset'];
            if ($lo + 30 > $len || substr($bin, $lo, 4) !== "\x50\x4b\x03\x04") {
                return null;
            }
            $lSizes = unpack('vnameLen/vextraLen', substr($bin, $lo + 26, 4));
            $dataOffset = $lo + 30 + (int)$lSizes['nameLen'] + (int)$lSizes['extraLen'];
            $compSize = $meta['compSize'];
            if ($dataOffset + $compSize > $len) {
                return null;
            }
            $raw = substr($bin, $dataOffset, $compSize);
            if ($meta['method'] === 0) {
                return $raw;
            }
            if ($meta['method'] === 8) {
                $inflated = @gzinflate($raw);
                return $inflated !== false ? $inflated : null;
            }
            return null;
        };

        $listNames = fn(): array => array_keys($index);

        return [
            'get'  => $getEntry,
            'list' => $listNames,
        ];
    }

    public function colLettersToIndex(string $letters): int
    {
        $letters = strtoupper($letters);
        $num = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $num = $num * 26 + (ord($letters[$i]) - ord('A') + 1);
        }
        return max(0, $num - 1);
    }

    private function excelColLettersToIndex(string $letters): int
    {
        return $this->colLettersToIndex($letters);
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function readCsvSheet(string $filePath): array
    {
        $content = @file_get_contents($filePath);
        if ($content === false) {
            return [];
        }

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $firstLine = fgets($handle);
        if ($firstLine === false) {
            fclose($handle);
            return [];
        }

        $delimiter = ',';
        $commaCount = substr_count($firstLine, ',');
        $semicolonCount = substr_count($firstLine, ';');
        $tabCount = substr_count($firstLine, "\t");

        if ($semicolonCount > $commaCount && $semicolonCount > $tabCount) {
            $delimiter = ';';
        } elseif ($tabCount > $commaCount && $tabCount > $semicolonCount) {
            $delimiter = "\t";
        }

        rewind($handle);
        $bom = fread($handle, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        $rows = [];
        while (($row = fgetcsv($handle, 10000, $delimiter)) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    /**
     * Ekstrak posisi kolom identitas, kolom tanggal, dan baris data mentah dari satu sheet.
     *
     * @param array<int, array<int, mixed>> $rows
     * @return ?array<string, mixed>
     */
    private function extractDateHeaderAndRows(array $rows, string $sheetName, ?int $hintYear = null): ?array
    {
        $rowCount = count($rows);
        if ($rowCount < 2) {
            return null;
        }

        // 1. Cari baris header identitas (NO / NAMA / LAYANAN)
        $headerRowIdx = null;
        $colMap = [
            'no'               => null,
            'nama'             => null,
            'email_corpo'      => null,
            'nip'              => null,
            'username_sip'     => null,
            'finger_id'        => null,
            'gender'           => null,
            'level'            => null,
            'layanan'          => null,
            'team_leader'      => null,
            'kesesuaian'       => null,
        ];

        $scanLimit = min(15, $rowCount);
        for ($r = 0; $r < $scanLimit; $r++) {
            $foundNama = null;
            $tempMap = $colMap;

            foreach ($rows[$r] as $cIdx => $rawCell) {
                $val = strtoupper(preg_replace('/\s+/', ' ', trim((string)$rawCell)));
                if ($val === '') {
                    continue;
                }
                if ($val === 'NO') $tempMap['no'] = $cIdx;
                elseif ($val === 'NAMA' || $val === 'NAME' || $val === 'NAMA NAKER') $foundNama = $cIdx;
                elseif (in_array($val, ['EMAIL CORPO', 'EMAIL'], true)) $tempMap['email_corpo'] = $cIdx;
                elseif ($val === 'NIP') $tempMap['nip'] = $cIdx;
                elseif (in_array($val, ['USERNAME SIP', 'SIP', 'ACCOUNT', 'USERNAME'], true)) $tempMap['username_sip'] = $cIdx;
                elseif (in_array($val, ['NO AKUN FINGER', 'NO FINGER', 'FINGER', 'FINGER ID', 'ID FINGER'], true)) $tempMap['finger_id'] = $cIdx;
                elseif (in_array($val, ['JENIS KELAMIN', 'JK', 'GENDER'], true)) $tempMap['gender'] = $cIdx;
                elseif ($val === 'LEVEL') $tempMap['level'] = $cIdx;
                elseif (in_array($val, ['LAYANAN', 'JABATAN', 'KANAL'], true)) $tempMap['layanan'] = $cIdx;
                elseif (in_array($val, ['TEAM LEADER', 'TL', 'TEAM_LEADER'], true)) $tempMap['team_leader'] = $cIdx;
                elseif (str_contains($val, 'KESESUAIAN')) $tempMap['kesesuaian'] = $cIdx;
            }

            if ($foundNama !== null && ($tempMap['layanan'] !== null || $tempMap['no'] !== null || $tempMap['username_sip'] !== null)) {
                $headerRowIdx = $r;
                $colMap = $tempMap;
                $colMap['nama'] = $foundNama;
                break;
            }
        }

        if ($headerRowIdx === null || $colMap['nama'] === null) {
            return null;
        }

        // Batas kanan metadata agar pencarian kolom tanggal tidak salah mengira kolom NO atau FINGER sebagai tanggal
        $metaIndices = array_values(array_filter($colMap, fn($v) => $v !== null));
        $lastLeftMetaIdx = max(array_filter($metaIndices, fn($idx) => $idx < 15) ?: [1]);
        $dateScanStartCol = max($lastLeftMetaIdx + 1, $colMap['nama'] + 1);

        $bannerHints = $this->extractBannerPeriodHints($rows, $sheetName, $headerRowIdx);
        $dateContextYear = $bannerHints['year'] ?? $hintYear;

        // 2. Cari baris tanggal (di headerRowIdx .. headerRowIdx + 3)
        $dateRowIdx = null;
        $dateColumnsByYm = [];
        $plainDayColumns = [];
        $periodCounts = [];

        $maxDateScanRow = min($rowCount - 1, $headerRowIdx + 3);
        for ($r = $headerRowIdx; $r <= $maxDateScanRow; $r++) {
            $parsedDateCols = [];
            $plainCols = [];
            $lastResolvedCarbon = null;

            $rowCells = $rows[$r];
            $maxC = count($rowCells);
            for ($c = $dateScanStartCol; $c < $maxC; $c++) {
                $cellVal = $rowCells[$c] ?? null;

                // Stop saat mencapai blok ringkasan shift di sisi kanan
                $upperHeaderAtC = strtoupper(trim((string)($rows[$headerRowIdx][$c] ?? '')));
                if ($upperHeaderAtC === 'JUMLAH SHIFT' || $upperHeaderAtC === 'TOTAL HARI KERJA') {
                    break;
                }

                $dt = $this->parseHeaderDateValue($cellVal, $lastResolvedCarbon, $dateContextYear);
                if ($dt !== null) {
                    $parsedDateCols[$c] = $dt;
                    $lastResolvedCarbon = $dt;
                } elseif (is_numeric($cellVal) && (int)$cellVal >= 1 && (int)$cellVal <= 31 && (string)(int)$cellVal === trim((string)$cellVal)) {
                    $plainCols[$c] = (int)$cellVal;
                }
            }

            if (count($parsedDateCols) >= 7) {
                $dateRowIdx = $r;
                foreach ($parsedDateCols as $cIdx => $dt) {
                    $ym = $dt->format('Y-m');
                    $dateColumnsByYm[$ym][$cIdx] = (int)$dt->day;
                    $periodCounts[$ym] = ($periodCounts[$ym] ?? 0) + 1;
                }
                break;
            }

            if (count($plainCols) >= 7 && $dateRowIdx === null) {
                $dateRowIdx = $r;
                $plainDayColumns = $plainCols;
            }
        }

        if ($dateRowIdx === null || (empty($dateColumnsByYm) && empty($plainDayColumns))) {
            return null;
        }

        // 3. Ekstrak baris data naker dimulai setelah $dateRowIdx
        $rawRows = [];
        for ($r = $dateRowIdx + 1; $r < $rowCount; $r++) {
            $row = $rows[$r];
            $col0Upper = strtoupper(trim((string)($row[0] ?? '')));
            $col1Raw = trim((string)($row[$colMap['nama']] ?? ''));
            $col1Upper = strtoupper($col1Raw);

            // Hentikan pembacaan saat memasuki tabel ringkasan bawah Excel (TOTAL SHIFTING AGENT / TARGET FSS / TOLERANSI)
            if (
                str_contains($col0Upper, 'TOTAL SHIFTING')
                || str_contains($col0Upper, 'TARGET FSS')
                || str_contains($col0Upper, 'TOLERANSI')
                || $col0Upper === 'ON DUTY'
                || $col0Upper === 'OFF DUTY'
            ) {
                break;
            }

            if ($col1Raw === '' || $col1Raw === '0' || $col1Upper === 'NAMA' || $col1Upper === 'NAME') {
                continue;
            }

            if (in_array($col1Upper, ['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY'], true)) {
                continue;
            }

            $noRaw = $colMap['no'] !== null ? trim((string)($row[$colMap['no']] ?? '')) : '';
            if ($noRaw !== '' && !is_numeric($noRaw)) {
                continue;
            }

            $layananRaw = $colMap['layanan'] !== null ? trim((string)($row[$colMap['layanan']] ?? '')) : '';
            if ($layananRaw === '0' || in_array(strtoupper($layananRaw), ['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY'], true)) {
                $layananRaw = '';
            }

            $tlRaw = $colMap['team_leader'] !== null ? trim((string)($row[$colMap['team_leader']] ?? '')) : '';
            if ($tlRaw === '0' || $tlRaw === '-') {
                $tlRaw = '';
            }

            $fingerRaw = $colMap['finger_id'] !== null ? trim((string)($row[$colMap['finger_id']] ?? '')) : '';
            if ($fingerRaw === '0' || $fingerRaw === '-') {
                $fingerRaw = '';
            }

            $genderRaw = $colMap['gender'] !== null
                ? ($this->ruleService->normalizeGender((string)($row[$colMap['gender']] ?? '')) ?? '')
                : '';

            $levelRaw = $colMap['level'] !== null ? trim((string)($row[$colMap['level']] ?? '')) : '';
            if ($levelRaw === '0') $levelRaw = '';

            $sipRaw = $colMap['username_sip'] !== null ? trim((string)($row[$colMap['username_sip']] ?? '')) : '';
            if ($sipRaw === '0' || str_starts_with($sipRaw, '=')) $sipRaw = '';

            $emailRaw = $colMap['email_corpo'] !== null ? trim((string)($row[$colMap['email_corpo']] ?? '')) : '';
            if ($emailRaw === '0' || str_starts_with($emailRaw, '=')) $emailRaw = '';

            $nipRaw = $colMap['nip'] !== null ? trim((string)($row[$colMap['nip']] ?? '')) : '';
            if ($nipRaw === '0' || str_starts_with($nipRaw, '=')) $nipRaw = '';

            $kesesuaianRaw = $colMap['kesesuaian'] !== null ? trim((string)($row[$colMap['kesesuaian']] ?? '')) : '';
            if ($kesesuaianRaw === '0' || str_starts_with($kesesuaianRaw, '=')) $kesesuaianRaw = '';

            $rawRows[] = [
                'no'           => is_numeric($noRaw) ? (int)$noRaw : null,
                'nama'         => preg_replace('/\s+/', ' ', $col1Raw),
                'email_corpo'  => $emailRaw,
                'nip'          => $nipRaw,
                'username_sip' => $sipRaw,
                'finger_id'    => $fingerRaw,
                'gender'       => $genderRaw,
                'level'        => $levelRaw,
                'layanan'      => preg_replace('/\s+/', ' ', $layananRaw),
                'team_leader'  => preg_replace('/\s+/', ' ', $tlRaw),
                'kesesuaian'   => $kesesuaianRaw,
                'cells'        => $row,
            ];
        }

        if (empty($rawRows)) {
            return null;
        }

        return [
            'sheet_name'          => $sheetName,
            'banner_hints'        => $bannerHints,
            'date_columns_by_ym'  => $dateColumnsByYm,
            'plain_day_columns'   => $plainDayColumns,
            'period_counts'       => $periodCounts,
            'raw_rows'            => $rawRows,
        ];
    }

    /**
     * Memilih formula DATE(...) atau chain =REF+N secara prioritas apabila cache XML kosong atau tidak sinkron.
     */
    private function resolveCellRawOrFormulaValue(
        string $formulaStr,
        mixed $cachedVal,
        array &$formulaOverrideCols,
        int $cIdx
    ): mixed {
        $formulaDt = $this->parseExplicitDateFormula($formulaStr);
        if ($formulaDt !== null) {
            $cachedDt = ($cachedVal !== null && $cachedVal !== '')
                ? $this->parseHeaderDateValue($cachedVal)
                : null;
            if ($cachedDt === null || $cachedDt->format('Y-m-d') !== $formulaDt->format('Y-m-d')) {
                $formulaOverrideCols[$cIdx] = true;
                return $formulaStr;
            }
            return ($cachedVal !== null && $cachedVal !== '') ? $cachedVal : $formulaStr;
        }

        if (!empty($formulaOverrideCols) && preg_match('/^=\$?([A-Z]+)\$?\d+\s*\+\s*(\d+)$/i', trim($formulaStr), $m)) {
            $refIdx = $this->excelColLettersToIndex($m[1]);
            if (isset($formulaOverrideCols[$refIdx])) {
                $formulaOverrideCols[$cIdx] = true;
                return $formulaStr;
            }
        }

        return ($cachedVal !== null && $cachedVal !== '') ? $cachedVal : $formulaStr;
    }

    private function parseExplicitDateFormula(string $str): ?Carbon
    {
        $trimmed = trim($str);
        if (preg_match('/^=DATE\(\s*(\d{4})\s*[,;]\s*(\d{1,2})\s*[,;]\s*(\d{1,2})\s*\)$/i', $trimmed, $m)) {
            $y = (int)$m[1];
            $mo = (int)$m[2];
            $d = (int)$m[3];
            if ($y >= 2000 && $y <= 2099 && checkdate($mo, $d, $y)) {
                return Carbon::createFromDate($y, $mo, $d);
            }
        }
        return null;
    }

    /**
     * Ekstrak sinyal bulan/tahun dari teks judul banner, nama sheet, atau nama file.
     *
     * @return array{ym: ?string, month: ?int, year: ?int}
     */
    private function extractPeriodHintFromText(string $text): array
    {
        $cleaned = preg_replace('/[_\-\.\(\)\[\]\/|:]+/', ' ', strtoupper(trim($text)));
        $cleaned = preg_replace('/\s+/', ' ', (string)$cleaned);
        if ($cleaned === '') {
            return ['ym' => null, 'month' => null, 'year' => null];
        }

        $monthKeys = array_keys(self::MONTH_LOOKUP);
        usort($monthKeys, fn($a, $b) => strlen($b) <=> strlen($a));
        $monthPattern = implode('|', array_map(fn($k) => preg_quote($k, '/'), $monthKeys));

        // 1. Pasangan eksplisit BULAN + TAHUN 4 digit dalam satu string (mis. "JANUARI 2027", "DESEMBER TAHUN 2026", "2027 JAN")
        if (preg_match('/\b(' . $monthPattern . ')\b(?:\s+TAHUN)?\s*(20[2-4]\d)\b/u', $cleaned, $m)) {
            $month = self::MONTH_LOOKUP[$m[1]] ?? null;
            $year = (int)$m[2];
            if ($month !== null) {
                return [
                    'ym'    => sprintf('%04d-%02d', $year, $month),
                    'month' => $month,
                    'year'  => $year,
                ];
            }
        }
        if (preg_match('/\b(20[2-4]\d)\s*\b(' . $monthPattern . ')\b/u', $cleaned, $m)) {
            $month = self::MONTH_LOOKUP[$m[2]] ?? null;
            $year = (int)$m[1];
            if ($month !== null) {
                return [
                    'ym'    => sprintf('%04d-%02d', $year, $month),
                    'month' => $month,
                    'year'  => $year,
                ];
            }
        }

        // 2. Pasangan bulan + tahun 2 digit (khusus 24..39, mis. "JAN 27", "JANUARI 27")
        if (preg_match('/\b(' . $monthPattern . ')\s+(2[4-9]|3[0-9])\b/u', $cleaned, $m)) {
            $month = self::MONTH_LOOKUP[$m[1]] ?? null;
            $year = 2000 + (int)$m[2];
            if ($month !== null) {
                return [
                    'ym'    => sprintf('%04d-%02d', $year, $month),
                    'month' => $month,
                    'year'  => $year,
                ];
            }
        }

        $month = null;
        if (preg_match('/\b(' . $monthPattern . ')\b/u', $cleaned, $m)) {
            $month = self::MONTH_LOOKUP[$m[1]] ?? null;
        }
        $year = null;
        if (preg_match('/\b(20[2-4]\d)\b/', $cleaned, $ymMatch)) {
            $year = (int)$ymMatch[1];
        }

        return [
            'ym'    => ($month !== null && $year !== null) ? sprintf('%04d-%02d', $year, $month) : null,
            'month' => $month,
            'year'  => $year,
        ];
    }

    /**
     * Memindai baris judul di atas tabel dan nama sheet untuk mendeteksi periode dokumen.
     *
     * @return array{ym: ?string, month: ?int, year: ?int, month_only: ?int, sheet_ym: ?string, sheet_month_only: ?int}
     */
    private function extractBannerPeriodHints(array $rows, string $sheetName, int $headerRowIdx): array
    {
        $priorityTexts = [];
        $secondaryTexts = [];
        $rowLimit = min(count($rows) - 1, $headerRowIdx);

        for ($r = 0; $r <= $rowLimit; $r++) {
            $colLimit = ($r === $headerRowIdx) ? min(15, count($rows[$r])) : min(45, count($rows[$r]));
            $rowTokens = [];
            for ($c = 0; $c < $colLimit; $c++) {
                $raw = $rows[$r][$c] ?? null;
                if (!is_string($raw) && !is_numeric($raw)) {
                    continue;
                }
                $txt = trim((string)$raw);
                if ($txt === '' || is_numeric($txt)) {
                    continue;
                }
                $upper = strtoupper($txt);
                if (str_starts_with($upper, 'PRINT') || str_starts_with($upper, 'DICETAK') || str_starts_with($upper, 'CETAK')) {
                    continue;
                }
                $rowTokens[] = $txt;
                if (str_contains($upper, 'PERIODE') || str_contains($upper, 'BULAN') || str_contains($upper, 'JADWAL')) {
                    $priorityTexts[] = $txt;
                } else {
                    $secondaryTexts[] = $txt;
                }
            }
            if (count($rowTokens) > 1) {
                $joined = implode(' ', $rowTokens);
                $joinedUpper = strtoupper($joined);
                if (str_contains($joinedUpper, 'PERIODE') || str_contains($joinedUpper, 'BULAN') || str_contains($joinedUpper, 'JADWAL')) {
                    $priorityTexts[] = $joined;
                } else {
                    $secondaryTexts[] = $joined;
                }
            }
        }

        $bannerYm = null;
        $bannerMonth = null;
        $bannerYear = null;

        foreach (array_merge($priorityTexts, $secondaryTexts) as $txt) {
            $hint = $this->extractPeriodHintFromText($txt);
            if ($hint['ym'] !== null && $bannerYm === null) {
                $bannerYm = $hint['ym'];
                $bannerMonth = $hint['month'];
                $bannerYear = $hint['year'];
                break;
            }
            if ($bannerMonth === null && $hint['month'] !== null) {
                $bannerMonth = $hint['month'];
            }
            if ($bannerYear === null && $hint['year'] !== null) {
                $bannerYear = $hint['year'];
            }
        }

        if ($bannerYm === null && $bannerMonth !== null && $bannerYear !== null) {
            $bannerYm = sprintf('%04d-%02d', $bannerYear, $bannerMonth);
        }

        $sheetHint = $this->extractPeriodHintFromText($sheetName);

        return [
            'ym'               => $bannerYm,
            'month'            => $bannerMonth,
            'year'             => $bannerYear,
            'month_only'       => ($bannerYm === null) ? $bannerMonth : null,
            'sheet_ym'         => $sheetHint['ym'],
            'sheet_month_only' => ($sheetHint['ym'] === null) ? $sheetHint['month'] : null,
        ];
    }

    /**
     * Menentukan petunjuk periode paling kuat di luar sel tanggal (judul sheet -> nama sheet -> nama file).
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveBestExplicitPeriodHint(
        array $parsedCandidates,
        array $filenameHint,
        ?string $headerYm,
        ?int $preferredYear,
        ?int $preferredMonth
    ): array {
        $bannerYm = null;
        $bannerMonthOnly = null;
        $bannerYearOnly = null;
        $sheetYm = null;
        $sheetMonthOnly = null;

        foreach ($parsedCandidates as $cand) {
            $bh = $cand['banner_hints'] ?? [];
            if ($bannerYm === null && !empty($bh['ym'])) {
                $bannerYm = $bh['ym'];
            }
            if ($bannerMonthOnly === null && !empty($bh['month_only'])) {
                $bannerMonthOnly = (int)$bh['month_only'];
            }
            if ($bannerYearOnly === null && !empty($bh['year'])) {
                $bannerYearOnly = (int)$bh['year'];
            }
            if ($sheetYm === null && !empty($bh['sheet_ym'])) {
                $sheetYm = $bh['sheet_ym'];
            }
            if ($sheetMonthOnly === null && !empty($bh['sheet_month_only'])) {
                $sheetMonthOnly = (int)$bh['sheet_month_only'];
            }
        }

        if ($bannerYm !== null) {
            return [$bannerYm, 'judul sheet'];
        }

        if ($bannerMonthOnly !== null) {
            $yr = $bannerYearOnly
                ?? $filenameHint['year']
                ?? (($preferredYear && $preferredMonth === $bannerMonthOnly) ? $preferredYear : null)
                ?? $this->inferYearForStandaloneMonth($bannerMonthOnly, $headerYm, $preferredYear);
            if ($yr !== null) {
                return [sprintf('%04d-%02d', $yr, $bannerMonthOnly), 'judul kolom bulan di sheet'];
            }
        }

        if ($sheetYm !== null) {
            return [$sheetYm, 'nama sheet'];
        }

        if (!empty($filenameHint['ym'])) {
            return [$filenameHint['ym'], 'nama file'];
        }

        $standaloneMonth = $sheetMonthOnly ?? $filenameHint['month'];
        if ($standaloneMonth !== null) {
            $yr = $this->inferYearForStandaloneMonth($standaloneMonth, $headerYm, $preferredYear);
            if ($yr !== null) {
                $src = $sheetMonthOnly !== null ? 'nama sheet' : 'nama file';
                return [sprintf('%04d-%02d', $yr, $standaloneMonth), $src];
            }
        }

        return [null, null];
    }

    private function inferYearForStandaloneMonth(int $month, ?string $headerYm, ?int $preferredYear): ?int
    {
        if ($headerYm !== null && preg_match('/^(\d{4})-(\d{2})$/', $headerYm, $m)) {
            $hYear = (int)$m[1];
            $hMonth = (int)$m[2];
            if ($hMonth === 12 && $month === 1) {
                return $hYear + 1;
            }
            if ($hMonth === 1 && $month === 12) {
                return $hYear - 1;
            }
            return $hYear;
        }
        if ($preferredYear) {
            return $preferredYear;
        }
        $nowWib = Carbon::now('Asia/Jakarta');
        if ((int)$nowWib->month === 12 && $month === 1) {
            return (int)$nowWib->year + 1;
        }
        if ((int)$nowWib->month === 1 && $month === 12) {
            return (int)$nowWib->year - 1;
        }
        return (int)$nowWib->year;
    }

    private function formatYmLabel(string $ym): string
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) {
            $y = (int)$m[1];
            $mo = (int)$m[2];
            return (self::MONTH_NAMES_ID[$mo] ?? (string)$mo) . ' ' . $y;
        }
        return $ym;
    }

    private function parseHeaderDateValue(mixed $val, ?Carbon $prevDate = null, ?int $defaultYear = null): ?Carbon
    {
        if ($val === null || $val === '') {
            return null;
        }

        if ($val instanceof \DateTimeInterface) {
            return Carbon::instance($val);
        }

        $str = trim((string)$val);
        if ($str === '') {
            return null;
        }

        // Formula =DATE(YYYY,M,D) atau fallback =REF+N bila nilai cache kosong/stale
        if (str_starts_with($str, '=')) {
            $explicitFormula = $this->parseExplicitDateFormula($str);
            if ($explicitFormula !== null) {
                return $explicitFormula;
            }
            if ($prevDate !== null && preg_match('/^=\$?[A-Z]+\$?\d+\s*\+\s*(\d+)$/i', $str, $m)) {
                return $prevDate->copy()->addDays((int)$m[1]);
            }
            return null;
        }

        // Excel serial date number (e.g. 46357 -> 2026-12-01)
        if (is_numeric($val)) {
            $num = (float)$val;
            if ($num >= 35000 && $num <= 80000) {
                try {
                    if (class_exists(ExcelDate::class)) {
                        return Carbon::instance(ExcelDate::excelToDateTimeObject($num));
                    }
                    // Fallback tanpa PhpSpreadsheet (Excel 1900 date system: serial 25569 = 1970-01-01)
                    $unixTs = (int)round(($num - 25569) * 86400);
                    return Carbon::createFromTimestampUTC($unixTs);
                } catch (\Throwable) {
                    return null;
                }
            }
            return null;
        }

        // Tanggal teks dengan nama bulan Indonesia/Inggris (mis. 01-Jan-27, 1 Jan 2027, 1 Januari 2027)
        if (preg_match('/^(\d{1,2})[\s\-\/\.]+([A-Za-z]+)[\s\-\/\.,]+(\d{2}|\d{4})$/', $str, $m)) {
            $day = (int)$m[1];
            $mo = self::MONTH_LOOKUP[strtoupper($m[2])] ?? null;
            $yr = strlen($m[3]) === 2 ? (2000 + (int)$m[3]) : (int)$m[3];
            if ($mo !== null && $yr >= 2000 && $yr <= 2099 && checkdate($mo, $day, $yr)) {
                return Carbon::createFromDate($yr, $mo, $day);
            }
        }

        // Tanggal teks tanpa tahun (mis. 1-Jan, 01 Jan) dipasangkan dengan tahun konteks header/nama file
        if ($defaultYear !== null && preg_match('/^(\d{1,2})[\s\-\/\.]+([A-Za-z]+)$/', $str, $m)) {
            $day = (int)$m[1];
            $mo = self::MONTH_LOOKUP[strtoupper($m[2])] ?? null;
            if ($mo !== null && $defaultYear >= 2000 && $defaultYear <= 2099 && checkdate($mo, $day, $defaultYear)) {
                return Carbon::createFromDate($defaultYear, $mo, $day);
            }
        }

        foreach (['!Y-m-d', '!d/m/Y', '!d-m-Y', '!Y/m/d', '!d/m/y', '!d-m-y'] as $fmt) {
            try {
                $dt = Carbon::createFromFormat($fmt, $str);
                if ($dt !== false && $dt->year >= 2000 && $dt->year <= 2099) {
                    return $dt;
                }
            } catch (\Throwable) {
                // next
            }
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $str)) {
            try {
                return Carbon::parse($str);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    private function normalizeShiftCell(mixed $val): string
    {
        if ($val === null) {
            return '';
        }
        $str = strtoupper(trim((string)$val));
        if ($str === '' || $str === '-' || $str === '0' || str_starts_with($str, '=')) {
            return '';
        }
        return $str;
    }

    private function inferLayananFromSheetName(string $sheetName): string
    {
        $upper = strtoupper(trim($sheetName));
        if ($upper === '' || $upper === 'GABUNGAN' || $upper === 'CSV') {
            return 'Tanpa Layanan';
        }
        return match ($upper) {
            'INBOUND'                         => 'CSO INBOUND',
            'OUTBOUND'                        => 'CSO OUTBOUND',
            'EMAIL'                           => 'CSO EMAIL',
            'BACK OFFICE'                     => 'CSO BACK OFFICE',
            'DIGILIVE CHAT - DM'              => 'CSO DIGILIVE CHAT - DM',
            'DIGILIVE CHAT - MYICON+ (ICHAT)' => 'CSO DIGILIVE CHAT - MYICON+ (ICHAT)',
            'TECHNICAL SUPPORT'               => 'NON CSO - TECHNICAL SUPPORT',
            'DESK CONTROL'                    => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL',
            'TEAM LEADER'                     => 'NON CSO - MIDDLE MANAGEMENT TEAM LEADER',
            'QUALITY ASSURANCE'               => 'NON CSO - MIDDLE MANAGEMENT QUALITY ASSURANCE',
            'TRAINER'                         => 'NON CSO - MIDDLE MANAGEMENT TRAINER',
            default                           => trim($sheetName),
        };
    }
}
