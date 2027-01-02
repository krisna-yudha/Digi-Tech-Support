<?php

namespace App\Services;

use App\Models\CutiFinalScheduleEntry;
use App\Models\DailyBreakEntry;
use App\Models\DailyBreakSchedule;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class DailyBreakImportService
{
    public const MONTH_NAMES_ID = FinalScheduleImportService::MONTH_NAMES_ID;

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

    private const SUMMARY_ROW_NAMES = [
        'NAMA', 'NAMA LENGKAP', 'NAMA PEGAWAI', 'NAMA NAKER', 'NAMA AGENT',
        'TOTAL', 'TOTAL SDM', 'RATA-RATA', 'AVERAGE', 'GRAND TOTAL',
    ];

    private const EXCLUDED_AUX_SHEET_KEYWORDS = [
        'GRANDQUIZ',
        'CLOCK IN',
        'CLOCK_IN',
        'LOG IN',
        'LOGIN UNPAUSE',
        'LOGIN SYSSCA',
        'F&A',
        'BOOB',
        'AKUN SIP',
        'DATA BASE',
        'DATABASE',
        'DB ALL NAKER',
    ];

    public function __construct(
        private CutiRuleService $ruleService,
        private FinalScheduleImportService $finalScheduleImportService,
    ) {}

    /**
     * Tentukan apakah nama sheet termasuk sheet bantu yang tidak diperlukan untuk Jadwal Break.
     */
    private function isExcludedAuxiliarySheetName(string $name): bool
    {
        $upper = strtoupper(preg_replace('/\s+/', ' ', trim($name)));
        if ($upper === '') {
            return true;
        }
        foreach (self::EXCLUDED_AUX_SHEET_KEYWORDS as $kw) {
            if (str_contains($upper, $kw)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Identifikasi nama sheet tanggal (mis. "31") dan sheet ACTUAL dari daftar sheet workbook.
     *
     * @return array<int, string>
     */
    public function selectTargetBreakSheetNames(array $allSheetNames, ?int $targetDay = null): array
    {
        $actualCandidates = [];
        $exactDayCandidates = [];
        $numericDayCandidates = [];
        $namedDateCandidates = [];
        $fallbackCandidates = [];

        foreach ($allSheetNames as $idx => $rawName) {
            $name = (string)$rawName;
            $trim = trim($name);
            if ($trim === '' || $this->isExcludedAuxiliarySheetName($trim)) {
                continue;
            }

            $upper = strtoupper(preg_replace('/\s+/', ' ', $trim));

            if ($upper === 'ACTUAL' || $upper === 'AKTUAL') {
                $actualCandidates[] = ['idx' => $idx, 'name' => $name, 'priority' => 1];
                continue;
            }
            if (str_contains($upper, 'ACTUAL') || str_contains($upper, 'AKTUAL')) {
                $actualCandidates[] = ['idx' => $idx, 'name' => $name, 'priority' => 2];
                continue;
            }

            if (preg_match('/^0?([1-9]|[12]\d|3[01])$/', $trim, $dm)) {
                $day = (int)$dm[1];
                if ($targetDay !== null && $day === $targetDay) {
                    $exactDayCandidates[] = ['idx' => $idx, 'name' => $name];
                } else {
                    $numericDayCandidates[] = ['idx' => $idx, 'name' => $name];
                }
                continue;
            }

            if (
                preg_match('/^(?:TGL|TANGGAL)\s*0?([1-9]|[12]\d|3[01])\b/i', $trim, $dm)
                || preg_match('/^0?([1-9]|[12]\d|3[01])[\s_\-\/]+(?:JAN|FEB|MAR|APR|MEI|MAY|JUN|JUL|AGU|AUG|SEP|OCT|OKT|NOV|DEC|DES)/i', $trim, $dm)
            ) {
                $day = (int)$dm[1];
                if ($targetDay !== null && $day === $targetDay) {
                    $exactDayCandidates[] = ['idx' => $idx, 'name' => $name];
                } else {
                    $namedDateCandidates[] = ['idx' => $idx, 'name' => $name];
                }
                continue;
            }

            $fallbackCandidates[] = ['idx' => $idx, 'name' => $name];
        }

        usort($actualCandidates, fn($a, $b) => $a['priority'] <=> $b['priority'] ?: $a['idx'] <=> $b['idx']);
        $chosenActual = $actualCandidates[0] ?? null;

        $chosenDate = $exactDayCandidates[0]
            ?? $numericDayCandidates[0]
            ?? $namedDateCandidates[0]
            ?? null;

        $pickedByIdx = [];
        if ($chosenDate !== null) {
            $pickedByIdx[$chosenDate['idx']] = $chosenDate['name'];
        }
        if ($chosenActual !== null) {
            $pickedByIdx[$chosenActual['idx']] = $chosenActual['name'];
        }

        // Jika nama sheet tidak memakai format "31"/"ACTUAL", izinkan kandidat non-bantu saja (mis. workbook 1-2 sheet custom)
        if (empty($pickedByIdx)) {
            foreach ($fallbackCandidates as $cand) {
                $pickedByIdx[$cand['idx']] = $cand['name'];
            }
        } elseif ($chosenDate === null && $chosenActual !== null && count($fallbackCandidates) <= 2) {
            foreach ($fallbackCandidates as $cand) {
                $pickedByIdx[$cand['idx']] = $cand['name'];
            }
        }

        ksort($pickedByIdx);
        return array_values($pickedByIdx);
    }

    /**
     * Saring array sheet tersimpan agar hanya menyisakan sheet tanggal (forecast) dan sheet ACTUAL.
     *
     * @return array<int, array<string, mixed>>
     */
    public function filterDateAndActualSheets(array $sheets, ?int $targetDay = null): array
    {
        if (empty($sheets)) {
            return [];
        }

        $names = array_map(fn($s) => (string)($s['name'] ?? ''), $sheets);
        $selectedNames = $this->selectTargetBreakSheetNames($names, $targetDay);
        $selectedLookup = array_flip($selectedNames);

        $filtered = [];
        foreach ($sheets as $sh) {
            $name = (string)($sh['name'] ?? '');
            if (isset($selectedLookup[$name])) {
                $filtered[] = $sh;
            }
        }

        if (empty($filtered)) {
            return array_values(array_filter(
                $sheets,
                fn($sh) => !$this->isExcludedAuxiliarySheetName((string)($sh['name'] ?? ''))
            ));
        }

        // Jika fallback non-bantu menghasilkan lebih dari 2 sheet, pilih hanya forecast + actual
        if (count($filtered) > 2) {
            $pickedForecast = null;
            $pickedActual = null;
            foreach ($filtered as $sh) {
                $hdr = $this->detectBreakSheetHeader($sh['rows'] ?? []);
                if ($hdr === null) {
                    continue;
                }
                if ($hdr['is_actual_layout'] && $pickedActual === null) {
                    $pickedActual = $sh;
                } elseif (!$hdr['is_actual_layout'] && $pickedForecast === null) {
                    $pickedForecast = $sh;
                }
            }
            $pair = [];
            foreach ($filtered as $sh) {
                if (($pickedForecast && $sh['name'] === $pickedForecast['name'])
                    || ($pickedActual && $sh['name'] === $pickedActual['name'])) {
                    $pair[] = $sh;
                }
            }
            if (!empty($pair)) {
                return $pair;
            }
        }

        return array_values($filtered);
    }

    /**
     * Baca sheet tanggal & ACTUAL dari workbook jadwal break (.xlsx/.xls/.csv) beserta merges,
     * formula, dan pemformatan jam (HH:MM) / tanggal (Y-m-d) untuk preview yang akurat.
     *
     * @return array{sheets: array<int, array<string, mixed>>, circular_formulas: array<int, array<string, string>>}
     */
    public function readBreakWorkbook(string $filePath, string $ext = 'xlsx', ?int $targetDay = null): array
    {
        $ext = strtolower(trim($ext));
        if ($ext === 'csv' || $ext === 'txt') {
            $rawSheets = $this->finalScheduleImportService->readRawSheets($filePath, 'csv');
            $sheets = [];
            foreach ($rawSheets as $s) {
                $rows = $s['rows'] ?? [];
                $maxCol = 0;
                foreach ($rows as $row) {
                    $maxCol = max($maxCol, count((array)$row));
                }
                $sheets[] = [
                    'name'                => $s['name'] ?? 'CSV',
                    'row_count'           => count($rows),
                    'col_count'           => $maxCol,
                    'merges'              => [],
                    'percent_cols'        => [],
                    'percent_rows'        => [],
                    'extra_percent_cells' => [],
                    'formula_count'       => 0,
                    'formulas'            => [],
                    'rows'                => $rows,
                ];
            }
            return ['sheets' => $sheets, 'circular_formulas' => []];
        }

        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(false);

        if (method_exists($reader, 'listWorksheetNames')) {
            try {
                $allNames = $reader->listWorksheetNames($filePath);
                $targetSheetNames = $this->selectTargetBreakSheetNames($allNames, $targetDay);
                if (!empty($targetSheetNames) && method_exists($reader, 'setLoadSheetsOnly')) {
                    $reader->setLoadSheetsOnly($targetSheetNames);
                }
            } catch (\Throwable) {
                // Fallback ke load seluruh sheet bila reader tidak mendukung listWorksheetNames
            }
        }

        $spreadsheet = $reader->load($filePath);

        $sheets = [];
        $circularFormulas = [];

        try {
            $loadedSheets = $spreadsheet->getAllSheets();
            $loadedSheetLookup = [];
            foreach ($loadedSheets as $ls) {
                $loadedSheetLookup[strtolower(trim($ls->getTitle()))] = true;
            }

            foreach ($loadedSheets as $ws) {
                $sheetName = $ws->getTitle();
                $hRow = min(2500, max(1, (int)$ws->getHighestDataRow()));
                $hCol = min(50, max(1, (int)Coordinate::columnIndexFromString($ws->getHighestDataColumn())));

                $merges = [];
                foreach ($ws->getMergeCells() as $mergeRange) {
                    try {
                        [$startCoord, $endCoord] = Coordinate::splitRange($mergeRange)[0] ?? [null, null];
                        if (!$startCoord || !$endCoord) {
                            continue;
                        }
                        [$sc, $sr] = Coordinate::coordinateFromString($startCoord);
                        [$ec, $er] = Coordinate::coordinateFromString($endCoord);
                        $sColIdx = Coordinate::columnIndexFromString($sc) - 1;
                        $eColIdx = Coordinate::columnIndexFromString($ec) - 1;
                        $sRowIdx = (int)$sr - 1;
                        $eRowIdx = (int)$er - 1;
                        if ($sRowIdx < $hRow && $sColIdx < $hCol) {
                            $merges[] = [
                                'range'     => $mergeRange,
                                'start_row' => $sRowIdx,
                                'start_col' => $sColIdx,
                                'end_row'   => min($hRow - 1, $eRowIdx),
                                'end_col'   => min($hCol - 1, $eColIdx),
                            ];
                        }
                    } catch (\Throwable) {
                        // Abaikan range merge yang tidak valid
                    }
                }

                $rows = [];
                $formulas = [];
                $percentCellsByCol = [];
                $percentCellsByRow = [];
                $numericCountByCol = [];
                $numericCountByRow = [];
                $allPercentCoords = [];

                for ($r = 1; $r <= $hRow; $r++) {
                    $rowArr = [];
                    $rIdx = $r - 1;
                    for ($c = 1; $c <= $hCol; $c++) {
                        $cIdx = $c - 1;
                        $colLetter = Coordinate::stringFromColumnIndex($c);
                        $coord = $colLetter . $r;
                        $cell = $ws->getCell($coord);

                        $eval = $this->evaluateCellValue($cell, $coord, $sheetName, $circularFormulas, $loadedSheetLookup);
                        $val = $eval['value'];
                        if ($eval['formula'] !== null) {
                            $formulas["{$rIdx}:{$cIdx}"] = $eval['formula'];
                        }

                        $numFmt = (string)$cell->getStyle()->getNumberFormat()->getFormatCode();
                        if ($val instanceof \DateTimeInterface) {
                            $val = $this->isTimeOnlyNumberFormat($numFmt)
                                ? $val->format('H:i')
                                : $val->format('Y-m-d');
                        } elseif (is_numeric($val)) {
                            if ($this->isTimeOnlyNumberFormat($numFmt)) {
                                $val = $this->formatExcelTimeSerial((float)$val, str_contains(strtolower($numFmt), 's'));
                            } elseif ($this->isDateNumberFormat($numFmt)) {
                                try {
                                    $val = ExcelDate::excelToDateTimeObject((float)$val)->format('Y-m-d');
                                } catch (\Throwable) {
                                    // Pertahankan numerik jika gagal konversi
                                }
                            }
                        }

                        if (is_numeric($val)) {
                            $numericCountByCol[$cIdx] = ($numericCountByCol[$cIdx] ?? 0) + 1;
                            $numericCountByRow[$rIdx] = ($numericCountByRow[$rIdx] ?? 0) + 1;
                            if (str_contains($numFmt, '%')) {
                                $percentCellsByCol[$cIdx] = ($percentCellsByCol[$cIdx] ?? 0) + 1;
                                $percentCellsByRow[$rIdx] = ($percentCellsByRow[$rIdx] ?? 0) + 1;
                                $allPercentCoords["{$rIdx}:{$cIdx}"] = true;
                            }
                        }

                        $rowArr[] = $val;
                    }
                    $rows[] = $rowArr;
                }

                // Pangkas baris kosong di bagian paling bawah kecuali ada merge
                while (count($rows) > 1) {
                    $last = end($rows);
                    $hasVal = false;
                    foreach ($last as $cellVal) {
                        if ($cellVal !== null && $cellVal !== '') {
                            $hasVal = true;
                            break;
                        }
                    }
                    if ($hasVal) {
                        break;
                    }
                    array_pop($rows);
                }

                $pctMeta = $this->buildPercentMeta(
                    $percentCellsByCol,
                    $numericCountByCol,
                    $percentCellsByRow,
                    $numericCountByRow,
                    $allPercentCoords
                );

                $sheets[] = [
                    'name'                => $sheetName,
                    'row_count'           => count($rows),
                    'col_count'           => $hCol,
                    'merges'              => $merges,
                    'percent_cols'        => $pctMeta['percent_cols'],
                    'percent_rows'        => $pctMeta['percent_rows'],
                    'extra_percent_cells' => $pctMeta['extra_percent_cells'],
                    'formula_count'       => count($formulas),
                    'formulas'            => $formulas,
                    'rows'                => $rows,
                ];
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
            gc_collect_cycles();
        }

        return [
            'sheets'            => $sheets,
            'circular_formulas' => $circularFormulas,
        ];
    }

    /**
     * Parse workbook Jadwal Break Harian menjadi struktur terdeteksi untuk preview & penyimpanan.
     *
     * @return array<string, mixed>
     */
    public function parseSpreadsheet(
        string $filePath,
        string $ext = 'xlsx',
        ?string $overrideDate = null,
        ?string $originalFilename = null
    ): array {
        $hintDay = null;
        if ($overrideDate && preg_match('/^\d{4}-\d{2}-(\d{2})$/', $overrideDate, $dm)) {
            $hintDay = (int)$dm[1];
        } elseif ($originalFilename) {
            $fnDate = $this->parseDateFromText(strtoupper(str_replace(['_', '|'], ' ', pathinfo($originalFilename, PATHINFO_FILENAME) ?: $originalFilename)));
            if ($fnDate && preg_match('/^\d{4}-\d{2}-(\d{2})$/', $fnDate, $dm)) {
                $hintDay = (int)$dm[1];
            }
        }

        $workbook = $this->readBreakWorkbook($filePath, $ext, $hintDay);
        $rawSheets = $workbook['sheets'] ?? [];
        if (empty($rawSheets)) {
            throw new \InvalidArgumentException('Tidak ada sheet tanggal atau ACTUAL yang terbaca dari file Jadwal Break.');
        }

        $detected = $this->detectScheduleDateAndSite($rawSheets, $originalFilename);
        $scheduleDate = ($overrideDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $overrideDate))
            ? $overrideDate
            : $detected['date'];

        if (!$scheduleDate) {
            throw new \InvalidArgumentException(
                'Tanggal jadwal break tidak terdeteksi otomatis. Harap pilih tanggal jadwal secara manual sebelum upload.'
            );
        }

        $dt = Carbon::parse($scheduleDate);
        $tahun = (int)$dt->year;
        $bulan = (int)$dt->month;
        $dayNum = (int)$dt->day;

        $sheets = $this->filterDateAndActualSheets($rawSheets, $dayNum);

        // Identifikasi hanya sheet tanggal forecast (mis. "31") dan sheet ACTUAL ("ACTUAL")
        $forecastSheet = null;
        $actualSheet = null;

        foreach ($sheets as $sh) {
            $sName = trim((string)($sh['name'] ?? ''));
            $upperName = strtoupper($sName);
            $rows = $sh['rows'] ?? [];

            if ($upperName === 'ACTUAL' || $upperName === 'AKTUAL') {
                $actualSheet = $sh;
                continue;
            }

            $hdr = $this->detectBreakSheetHeader($rows);
            if ($hdr !== null) {
                if ($hdr['is_actual_layout'] && $actualSheet === null) {
                    $actualSheet = $sh;
                } elseif (!$hdr['is_actual_layout']) {
                    if ($forecastSheet === null || $sName === (string)$dayNum || (ctype_digit($sName) && (int)$sName === $dayNum)) {
                        $forecastSheet = $sh;
                    }
                }
            }
        }

        if ($actualSheet === null && $forecastSheet === null) {
            throw new \InvalidArgumentException(
                'Struktur kolom jadwal break tidak ditemukan pada sheet tanggal maupun ACTUAL. Pastikan terdapat kolom NAMA, SHIFT, serta Break 1 / Break 2.'
            );
        }

        // Pastikan daftar sheet untuk preview & penyimpanan hanya berisi sheet tanggal & ACTUAL (urutan Excel)
        $sheets = array_values(array_filter(
            $sheets,
            fn($sh) => ($forecastSheet && $sh['name'] === $forecastSheet['name'])
                || ($actualSheet && $sh['name'] === $actualSheet['name'])
        ));

        $userLookup = $this->buildUserLookupMaps();
        $finalShiftMap = $this->loadFinalScheduleShiftMap($tahun, $bulan, $dayNum);

        $forecastParsed = $forecastSheet ? $this->extractRowsFromSheet($forecastSheet, $userLookup) : [
            'by_row'       => [],
            'by_slot'      => [],
            'by_norm_nama' => [],
            'by_clean_key' => [],
            'rows'         => [],
        ];

        $sourceSheetsUsed = [];
        if ($forecastSheet) {
            $sourceSheetsUsed[] = $forecastSheet['name'];
        }
        if ($actualSheet && (!$forecastSheet || $actualSheet['name'] !== $forecastSheet['name'])) {
            $sourceSheetsUsed[] = $actualSheet['name'];
        }

        $activeSheetData = $actualSheet
            ? $this->extractRowsFromSheet($actualSheet, $userLookup)
            : $forecastParsed;

        $entries = [];
        $seenNormNamas = [];
        $seenUserIds = [];
        $orderCounter = 0;

        foreach ($activeSheetData['rows'] as $rowItem) {
            $orderCounter++;
            $normNama = $this->ruleService->normalizeName($rowItem['nama']);
            $cleanNamaKey = $this->ruleService->normalizeNameKey($rowItem['nama']);
            if ($normNama === '') {
                continue;
            }
            $seenNormNamas[$normNama] = true;
            if ($cleanNamaKey !== '') {
                $seenNormNamas[$cleanNamaKey] = true;
            }

            $matchedUser = $this->resolveMatchedUser($rowItem['nama'], $rowItem['username_sip'], $rowItem['finger_id'], $userLookup);
            if ($matchedUser) {
                $seenUserIds[$matchedUser->id] = true;
                $userNorm = $this->ruleService->normalizeName($matchedUser->name);
                if ($userNorm !== '') {
                    $seenNormNamas[$userNorm] = true;
                }
            }

            $resolvedNama = $matchedUser?->name ?: $rowItem['nama'];
            $resolvedSip = $rowItem['username_sip'] !== ''
                ? strtolower($rowItem['username_sip'])
                : $this->ruleService->resolveUsernameSip($matchedUser, $resolvedNama);
            $resolvedChannel = $this->resolveSheetRowChannel($rowItem, $matchedUser);
            $resolvedFinger = $rowItem['finger_id'] !== ''
                ? $rowItem['finger_id']
                : ($matchedUser?->finger_id ?: null);

            $nakerForecast = $forecastParsed['by_norm_nama'][$normNama]
                ?? ($cleanNamaKey !== '' ? ($forecastParsed['by_clean_key'][$cleanNamaKey] ?? null) : null);

            $shiftCode = strtoupper(trim($rowItem['shift_code']));
            $statusCategory = $this->classifyStatusCategory($shiftCode);
            $finalShift = $finalShiftMap[$normNama] ?? null;

            $ketText = trim($rowItem['keterangan']);
            $ketUpper = strtoupper($ketText);
            $swapPartner = $this->extractSwapPartnerFromNote($ketText);
            $explicitShiftSwapNote = str_contains($ketUpper, 'TUKAR SHIFT')
                || str_contains($ketUpper, 'SWAP SHIFT')
                || str_contains($ketUpper, 'GANTI SHIFT')
                || str_contains($ketUpper, 'TUKAR OFF')
                || str_contains($ketUpper, 'SWAP OFF')
                || str_contains($ketUpper, 'GANTI OFF');

            $ownForecastShift = ($nakerForecast && $nakerForecast['shift_code'] !== '')
                ? strtoupper(trim((string)$nakerForecast['shift_code']))
                : null;
            $nakerShiftChangedVsForecast = $ownForecastShift !== null
                && $shiftCode !== ''
                && $ownForecastShift !== $shiftCode;
            $nakerShiftChangedVsFinal = $finalShift !== null
                && $shiftCode !== ''
                && $this->isActiveShiftCode($finalShift)
                && $this->isActiveShiftCode($shiftCode)
                && strtoupper($finalShift) !== $shiftCode;

            // Jika shift aktual identik dengan forecast (mis. A -> A, B -> B, G -> G, P -> P) & tanpa catatan tukar,
            // pergeseran nomor baris Excel antara sheet tanggal dan ACTUAL TIDAK boleh dianggap Tukar Shift.
            $shiftUnchanged = $ownForecastShift !== null
                && $shiftCode !== ''
                && $ownForecastShift === $shiftCode
                && (!$finalShift || !$this->isActiveShiftCode($finalShift) || strtoupper($finalShift) === $shiftCode);

            // Cari slot forecast yang kompatibel (WAJIB dalam Layanan / Jabatan yang sama, dilarang lintas jabatan seperti TS <-> DC/Trainer/Security)
            $compatibleSlot = $this->findCompatibleForecastSlot(
                $rowItem,
                $resolvedChannel,
                $normNama,
                $forecastParsed
            );

            $slotChangedName = !$shiftUnchanged
                && $compatibleSlot !== null
                && $this->isActiveShiftCode($shiftCode)
                && strtoupper(trim((string)$compatibleSlot['shift_code'])) === $shiftCode;

            $isShiftSwapped = $explicitShiftSwapNote
                || $slotChangedName
                || $nakerShiftChangedVsForecast
                || $nakerShiftChangedVsFinal;

            $originalShiftCode = null;
            if ($ownForecastShift !== null) {
                $originalShiftCode = $ownForecastShift;
            } elseif ($finalShift !== null) {
                $originalShiftCode = strtoupper($finalShift);
            }

            if ($swapPartner === null && $isShiftSwapped) {
                if ($compatibleSlot !== null) {
                    $swapPartner = $compatibleSlot['nama'];
                } else {
                    $swapPartner = $this->findReciprocalSameChannelPartner(
                        $normNama,
                        $resolvedChannel,
                        $originalShiftCode,
                        $shiftCode,
                        $forecastParsed,
                        $activeSheetData
                    );
                }
            }

            // Jika benar-benar tukar shift ke slot satu layanan, ikuti cubicle slot tukar tsb; jika tidak tukar, ikuti cubicle milik naker sendiri di Forecast
            $cubicle = $rowItem['cubicle'] !== ''
                ? $rowItem['cubicle']
                : ($isShiftSwapped && $compatibleSlot !== null && !empty($compatibleSlot['cubicle'])
                    ? $compatibleSlot['cubicle']
                    : ($nakerForecast['cubicle'] ?? null));

            $forecastB1Start = $nakerForecast['break1_start'] ?? ($rowItem['break1_start'] ?: null);
            $forecastB1End   = $nakerForecast['break1_end'] ?? ($rowItem['break1_end'] ?: null);
            $forecastB2Start = $nakerForecast['break2_start'] ?? ($rowItem['break2_start'] ?: null);
            $forecastB2End   = $nakerForecast['break2_end'] ?? ($rowItem['break2_end'] ?: null);

            $break1Start = $rowItem['break1_start'] ?: null;
            $break1End   = $rowItem['break1_end'] ?: null;
            $break1Dur   = $rowItem['break1_duration'] ?: $this->computeDurationString($break1Start, $break1End);
            $break2Start = $rowItem['break2_start'] ?: null;
            $break2End   = $rowItem['break2_end'] ?: null;
            $break2Dur   = $rowItem['break2_duration'] ?: $this->computeDurationString($break2Start, $break2End);

            $actualB1Start = $rowItem['actual_break1_start'] ?: null;
            $actualB1End   = $rowItem['actual_break1_end'] ?: null;
            $actualB1Dur   = ($actualB1Start || $actualB1End)
                ? ($rowItem['actual_break1_duration'] ?: $this->computeDurationString($actualB1Start, $actualB1End))
                : null;
            $actualB1Status = ($actualB1Start || $actualB1End) ? ($rowItem['actual_break1_status'] ?: null) : null;
            $actualB1Reason = $rowItem['actual_break1_reason'] ?: null;

            $actualB2Start = $rowItem['actual_break2_start'] ?: null;
            $actualB2End   = $rowItem['actual_break2_end'] ?: null;
            $actualB2Dur   = ($actualB2Start || $actualB2End)
                ? ($rowItem['actual_break2_duration'] ?: $this->computeDurationString($actualB2Start, $actualB2End))
                : null;
            $actualB2Status = ($actualB2Start || $actualB2End) ? ($rowItem['actual_break2_status'] ?: null) : null;
            $actualB2Reason = $rowItem['actual_break2_reason'] ?: null;

            $reasonsCombined = strtoupper(trim("{$ketText} {$actualB1Reason} {$actualB2Reason}"));
            $explicitBreakSwapNote = str_contains($reasonsCombined, 'TUKAR BREAK')
                || str_contains($reasonsCombined, 'GANTI BREAK')
                || str_contains($reasonsCombined, 'GESER BREAK')
                || str_contains($reasonsCombined, 'PINDAH BREAK')
                || str_contains($reasonsCombined, 'SWAP BREAK');

            $forecastBreakChangedSameShift = !$isShiftSwapped
                && $nakerForecast !== null
                && (
                    ($nakerForecast['break1_start'] && $break1Start && $nakerForecast['break1_start'] !== $break1Start)
                    || ($nakerForecast['break2_start'] && $break2Start && $nakerForecast['break2_start'] !== $break2Start)
                );

            $actualBreakChangedSignificantly = (
                $actualB1Start && $break1Start && $this->diffMinutesAbs($actualB1Start, $break1Start) >= 15
            ) || (
                $actualB2Start && $break2Start && $this->diffMinutesAbs($actualB2Start, $break2Start) >= 15
            );

            $isBreakSwapped = $explicitBreakSwapNote || $forecastBreakChangedSameShift || $actualBreakChangedSignificantly;

            $entries[] = [
                'user_id'                => $matchedUser?->id,
                'row_order'              => $orderCounter,
                'section'                => $rowItem['section'],
                'nama'                   => $resolvedNama,
                'norm_nama'              => $normNama,
                'original_nama'          => $forecastSlot['nama'] ?? null,
                'username_sip'           => $resolvedSip,
                'finger_id'              => $resolvedFinger ? (string)$resolvedFinger : null,
                'nip'                    => $rowItem['nip'] ?: null,
                'channel'                => $resolvedChannel ?: null,
                'shift_code'             => $shiftCode !== '' ? $shiftCode : null,
                'original_shift_code'    => $originalShiftCode,
                'final_schedule_shift'   => $finalShift,
                'cubicle'                => $cubicle ? strtoupper(trim($cubicle)) : null,
                'break1_start'           => $break1Start,
                'break1_end'             => $break1End,
                'break1_duration'        => $break1Dur,
                'break2_start'           => $break2Start,
                'break2_end'             => $break2End,
                'break2_duration'        => $break2Dur,
                'forecast_break1_start'  => $forecastB1Start,
                'forecast_break1_end'    => $forecastB1End,
                'forecast_break2_start'  => $forecastB2Start,
                'forecast_break2_end'    => $forecastB2End,
                'actual_break1_start'    => $actualB1Start,
                'actual_break1_end'      => $actualB1End,
                'actual_break1_duration' => $actualB1Dur,
                'actual_break1_status'   => $actualB1Status,
                'actual_break1_reason'   => $actualB1Reason,
                'actual_break2_start'    => $actualB2Start,
                'actual_break2_end'      => $actualB2End,
                'actual_break2_duration' => $actualB2Dur,
                'actual_break2_status'   => $actualB2Status,
                'actual_break2_reason'   => $actualB2Reason,
                'status_category'        => $statusCategory,
                'is_shift_swapped'       => $isShiftSwapped,
                'is_break_swapped'       => $isBreakSwapped,
                'swapped_with'           => $swapPartner,
                'keterangan'             => $ketText !== '' ? $ketText : null,
                'clock_in'               => $rowItem['clock_in'] ?: null,
                'clock_out'              => $rowItem['clock_out'] ?: null,
                'status_kehadiran'       => $rowItem['status_kehadiran'] ?: null,
            ];
        }

        // Kumpulkan info partner yang disebut pada entri Tukar Shift / Tukar OFF aktif
        // (agar naker yang menjadi OFF karena tukar ikut tercatat OFF (L) & Tukar OFF pada monitoring & dashboard).
        $incomingSwaps = [];
        foreach ($entries as $activeEntry) {
            if (empty($activeEntry['is_shift_swapped']) || empty($activeEntry['swapped_with'])) {
                continue;
            }
            $partnerNorm = $this->ruleService->normalizeName((string)$activeEntry['swapped_with']);
            $partnerClean = $this->ruleService->normalizeNameKey((string)$activeEntry['swapped_with']);
            $ketUp = strtoupper((string)($activeEntry['keterangan'] ?? ''));
            $isOffSwap = str_contains($ketUp, 'TUKAR OFF')
                || str_contains($ketUp, 'GANTI OFF')
                || str_contains($ketUp, 'SWAP OFF')
                || strtoupper(trim((string)($activeEntry['original_shift_code'] ?? ''))) === 'L'
                || strtoupper(trim((string)($activeEntry['final_schedule_shift'] ?? ''))) === 'L';

            $swapMeta = [
                'partner_nama'    => $activeEntry['nama'],
                'partner_channel' => $activeEntry['channel'] ?? '',
                'partner_orig'    => $activeEntry['original_shift_code'] ?? null,
                'partner_curr'    => $activeEntry['shift_code'] ?? null,
                'is_tukar_off'    => $isOffSwap,
                'keterangan'      => $activeEntry['keterangan'] ?? null,
            ];
            if ($partnerNorm !== '' && !isset($incomingSwaps[$partnerNorm])) {
                $incomingSwaps[$partnerNorm] = $swapMeta;
            }
            if ($partnerClean !== '' && !isset($incomingSwaps[$partnerClean])) {
                $incomingSwaps[$partnerClean] = $swapMeta;
            }
        }

        // Tambahkan naker yang OFF / tidak ada di sheet tanggal & ACTUAL (dari Jadwal Final & Database Naker Aktif)
        $offRosterCandidates = $this->collectOffRosterCandidates($finalShiftMap, $tahun, $bulan, $seenNormNamas, $seenUserIds, $userLookup);
        foreach ($offRosterCandidates as $cand) {
            $orderCounter++;
            $candNorm = (string)($cand['norm_nama'] ?? '');
            $candClean = $this->ruleService->normalizeNameKey((string)($cand['nama'] ?? ''));
            $finalCode = strtoupper(trim((string)($cand['final_shift'] ?? '')));
            $rawShift = $finalCode !== '' ? $finalCode : 'L';
            $cat = $this->classifyStatusCategory($rawShift);

            $incoming = $incomingSwaps[$candNorm] ?? ($candClean !== '' ? ($incomingSwaps[$candClean] ?? null) : null);
            $sameChannelIncoming = $incoming !== null && (
                empty($cand['channel'])
                || empty($incoming['partner_channel'])
                || $this->ruleService->areSameLayanan($cand['channel'], $incoming['partner_channel'])
            );

            $effectiveShift = $rawShift;
            $originalShift = $finalCode !== '' ? $finalCode : null;
            $isSwappedOff = false;
            $swappedWith = null;

            if ($sameChannelIncoming) {
                $cat = 'OFF';
                $effectiveShift = 'L';
                $originalShift = $finalCode !== '' ? $finalCode : null;
                $isSwappedOff = true;
                $swappedWith = $incoming['partner_nama'];
                $note = $finalCode !== ''
                    ? "Tukar OFF dengan {$swappedWith} (Awal: {$finalCode} → L)"
                    : "Tukar OFF dengan {$swappedWith}";
            } elseif ($cat === 'ON_DUTY') {
                // Terjadwal shift di Jadwal Final tapi tidak muncul di sheet Break harian -> tampilkan L (OFF) agar selaras dgn badge OFF (L)
                $cat = 'OFF';
                $effectiveShift = 'L';
                $originalShift = $finalCode;
                $note = "Terjadwal {$finalCode} di Jadwal Final namun tidak tercantum di sheet Break harian";
            } else {
                $note = match ($cat) {
                    'CUTI' => 'Cuti (sesuai Jadwal Final / Roster)',
                    'CTSK' => 'CTSK (sesuai Jadwal Final / Roster)',
                    'CTD'  => 'CTD (sesuai Jadwal Final / Roster)',
                    'RESIGN' => 'Resign',
                    default => 'OFF (L) / Tidak ada di daftar hadir harian',
                };
            }

            $entries[] = [
                'user_id'                => $cand['user_id'],
                'row_order'              => $orderCounter,
                'section'                => 'OFF_ROSTER',
                'nama'                   => $cand['nama'],
                'norm_nama'              => $cand['norm_nama'],
                'original_nama'          => null,
                'username_sip'           => $cand['username_sip'],
                'finger_id'              => $cand['finger_id'],
                'nip'                    => $cand['nip'],
                'channel'                => $cand['channel'],
                'shift_code'             => $effectiveShift,
                'original_shift_code'    => $originalShift,
                'final_schedule_shift'   => $finalCode !== '' ? $finalCode : null,
                'cubicle'                => null,
                'break1_start'           => null,
                'break1_end'             => null,
                'break1_duration'        => null,
                'break2_start'           => null,
                'break2_end'             => null,
                'break2_duration'        => null,
                'forecast_break1_start'  => null,
                'forecast_break1_end'    => null,
                'forecast_break2_start'  => null,
                'forecast_break2_end'    => null,
                'actual_break1_start'    => null,
                'actual_break1_end'      => null,
                'actual_break1_duration' => null,
                'actual_break1_status'   => null,
                'actual_break1_reason'   => null,
                'actual_break2_start'    => null,
                'actual_break2_end'      => null,
                'actual_break2_duration' => null,
                'actual_break2_status'   => null,
                'actual_break2_reason'   => null,
                'status_category'        => $cat,
                'is_shift_swapped'       => $isSwappedOff,
                'is_break_swapped'       => false,
                'swapped_with'           => $swappedWith,
                'keterangan'             => $note,
                'clock_in'               => null,
                'clock_out'              => null,
                'status_kehadiran'       => null,
            ];
        }

        if (empty($entries)) {
            throw new \InvalidArgumentException('Tidak ada baris naker valid yang berhasil diekstrak dari file Jadwal Break.');
        }

        $summaryMeta = $this->buildSummaryMeta($entries, $sheets, $scheduleDate, $detected['site']);

        return [
            'schedule_date'       => $scheduleDate,
            'detected_date'       => $detected['date'],
            'date_label'          => $dt->locale('id')->translatedFormat('l, d F Y'),
            'tahun'               => $tahun,
            'bulan'               => $bulan,
            'day_num'             => $dayNum,
            'site'                => $detected['site'],
            'source_sheet'        => implode(', ', $sourceSheetsUsed),
            'total_nakers_count'  => $summaryMeta['total_nakers_count'],
            'on_duty_count'       => $summaryMeta['on_duty_count'],
            'tukar_shift_count'   => $summaryMeta['tukar_shift_count'],
            'tukar_break_count'   => $summaryMeta['tukar_break_count'],
            'off_leave_count'     => $summaryMeta['off_leave_count'],
            'summary_meta'        => $summaryMeta,
            'sheets'              => $sheets,
            'entries'             => $entries,
        ];
    }

    public function persistEntries(DailyBreakSchedule $schedule, array $entries): void
    {
        DB::transaction(function () use ($schedule, $entries) {
            $schedule->entries()->delete();

            $now = now();
            $dateStr = $schedule->schedule_date instanceof Carbon
                ? $schedule->schedule_date->format('Y-m-d')
                : (string)$schedule->schedule_date;

            $batch = [];
            foreach ($entries as $item) {
                $batch[] = array_merge($item, [
                    'daily_break_schedule_id' => $schedule->id,
                    'schedule_date'           => $dateStr,
                    'created_at'              => $now,
                    'updated_at'              => $now,
                ]);
                if (count($batch) >= 150) {
                    DailyBreakEntry::insert($batch);
                    $batch = [];
                }
            }
            if (!empty($batch)) {
                DailyBreakEntry::insert($batch);
            }
        });
    }

    /**
     * Ambil koleksi jadwal break harian aktif (upload terbaru per tanggal) dalam bulan tertentu.
     *
     * @return Collection<string, Collection<int, DailyBreakEntry>> keyed by YYYY-MM-DD
     */
    public function getActiveDailyEntriesForMonth(int $year, int $month): Collection
    {
        app(DailyBreakRetentionService::class)->runRetentionSweepIfDue();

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
            return collect();
        }

        return DailyBreakEntry::whereIn('daily_break_schedule_id', $latestIdsByDate)
            ->where(function ($q) {
                $q->where('section', '!=', 'OFF_ROSTER')
                    ->orWhere('is_shift_swapped', true);
            })
            ->get()
            ->groupBy(fn(DailyBreakEntry $e) => $e->schedule_date instanceof Carbon
                ? $e->schedule_date->format('Y-m-d')
                : (string)$e->schedule_date);
    }

    /**
     * Proses ulang seluruh jadwal break aktif tersimpan (atau bersihkan flag false-positive bila file arsip tidak ada).
     */
    public function reparseStoredSchedules(): void
    {
        $schedules = DailyBreakSchedule::orderBy('id')->get();
        foreach ($schedules as $schedule) {
            $dateStr = $schedule->schedule_date instanceof Carbon
                ? $schedule->schedule_date->format('Y-m-d')
                : trim((string)$schedule->schedule_date);

            if ($schedule->file_path && \Illuminate\Support\Facades\Storage::disk('local')->exists($schedule->file_path)) {
                try {
                    $fullPath = \Illuminate\Support\Facades\Storage::disk('local')->path($schedule->file_path);
                    $ext = strtolower(pathinfo((string)($schedule->original_filename ?: $schedule->file_path), PATHINFO_EXTENSION) ?: 'xlsx');
                    if ($ext === 'txt') {
                        $ext = 'csv';
                    }

                    $parsed = $this->parseSpreadsheet(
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

                    $this->persistEntries($schedule, $parsed['entries']);
                    continue;
                } catch (\Throwable) {
                    // Lanjut ke pembersihan fallback
                }
            }

            $entries = DailyBreakEntry::where('daily_break_schedule_id', $schedule->id)->get();
            $changed = false;
            foreach ($entries as $entry) {
                $orig = strtoupper(trim((string)($entry->original_shift_code ?? '')));
                $curr = strtoupper(trim((string)($entry->shift_code ?? '')));
                $ketUpper = strtoupper((string)($entry->keterangan ?? ''));
                $hasNote = str_contains($ketUpper, 'TUKAR SHIFT')
                    || str_contains($ketUpper, 'SWAP SHIFT')
                    || str_contains($ketUpper, 'GANTI SHIFT')
                    || str_contains($ketUpper, 'TUKAR OFF');

                if ($entry->is_shift_swapped && !$hasNote && $orig !== '' && $curr !== '' && $orig === $curr) {
                    $entry->is_shift_swapped = false;
                    $entry->swapped_with = null;
                    $entry->save();
                    $changed = true;
                } elseif ($entry->section === 'OFF_ROSTER' && $entry->status_category === 'OFF' && $curr !== 'L') {
                    if ($orig === '') {
                        $entry->original_shift_code = $curr;
                    }
                    $entry->shift_code = 'L';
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

    /**
     * Deteksi tanggal jadwal (YYYY-MM-DD) dan site dari banner sheet & nama file.
     *
     * @return array{date: ?string, site: ?string}
     */
    private function detectScheduleDateAndSite(array $sheets, ?string $originalFilename = null): array
    {
        $candidates = [];
        foreach ($sheets as $sh) {
            $rows = $sh['rows'] ?? [];
            $limit = min(5, count($rows));
            for ($r = 0; $r < $limit; $r++) {
                foreach ($rows[$r] ?? [] as $cell) {
                    if (is_string($cell) && trim($cell) !== '') {
                        $candidates[] = trim($cell);
                    }
                }
            }
        }
        if ($originalFilename) {
            $candidates[] = pathinfo($originalFilename, PATHINFO_FILENAME) ?: $originalFilename;
        }

        $detectedDate = null;
        $site = null;

        foreach ($candidates as $text) {
            $upper = strtoupper(str_replace(['_', '|'], ' ', $text));
            if ($site === null && preg_match('/\bSITE\s+([A-Z0-9]+)\b|\bBREAK\s+([A-Z]{2,5})\b/', $upper, $sm)) {
                $site = $sm[1] ?: ($sm[2] ?? null);
            }
            if ($detectedDate === null) {
                $detectedDate = $this->parseDateFromText($upper);
            }
        }

        return ['date' => $detectedDate, 'site' => $site];
    }

    private function parseDateFromText(string $upper): ?string
    {
        // Format: 31 DESEMBER 2026 atau KAMIS, 31 DESEMBER 2026
        $monthPattern = implode('|', array_keys(self::MONTH_LOOKUP));
        if (preg_match('/\b(\d{1,2})\s+(' . $monthPattern . ')\s+(20[2-4]\d)\b/u', $upper, $m)) {
            $day = (int)$m[1];
            $month = self::MONTH_LOOKUP[$m[2]] ?? 0;
            $year = (int)$m[3];
            if ($month >= 1 && $month <= 12 && checkdate($month, $day, $year)) {
                return sprintf('%04d-%02d-%02d', $year, $month, $day);
            }
        }

        // Format: YYYY-MM-DD
        if (preg_match('/\b(20[2-4]\d)[-\/](\d{1,2})[-\/](\d{1,2})\b/', $upper, $m)) {
            $year = (int)$m[1];
            $month = (int)$m[2];
            $day = (int)$m[3];
            if (checkdate($month, $day, $year)) {
                return sprintf('%04d-%02d-%02d', $year, $month, $day);
            }
        }

        // Format: DD/MM/YYYY atau DD-MM-YYYY
        if (preg_match('/\b(\d{1,2})[-\/](\d{1,2})[-\/](20[2-4]\d)\b/', $upper, $m)) {
            $day = (int)$m[1];
            $month = (int)$m[2];
            $year = (int)$m[3];
            if (checkdate($month, $day, $year)) {
                return sprintf('%04d-%02d-%02d', $year, $month, $day);
            }
        }

        return null;
    }

    /**
     * Deteksi baris header dan indeks kolom dari sheet harian / ACTUAL.
     *
     * @return array<string, mixed>|null
     */
    private function detectBreakSheetHeader(array $rows): ?array
    {
        $maxScan = min(10, count($rows));
        for ($r = 0; $r < $maxScan; $r++) {
            $row = $rows[$r] ?? [];
            $colNama = null;
            $colShift = null;
            $hasBreakSignal = false;

            foreach ($row as $cIdx => $val) {
                $txt = strtoupper(preg_replace('/\s+/', ' ', trim((string)$val)));
                if ($txt === 'NAMA' || $txt === 'NAMA LENGKAP' || $txt === 'NAMA NAKER') {
                    $colNama = (int)$cIdx;
                } elseif ($txt === 'SHIFT') {
                    $colShift = (int)$cIdx;
                } elseif (str_contains($txt, 'BREAK')) {
                    $hasBreakSignal = true;
                }
            }

            if ($colNama === null || ($colShift === null && !$hasBreakSignal)) {
                continue;
            }

            $subRow = $rows[$r + 1] ?? [];
            $hasSubStart = false;
            foreach ($subRow as $sv) {
                $st = strtoupper(trim((string)$sv));
                if ($st === 'START' || $st === 'END' || $st === 'DURATION') {
                    $hasSubStart = true;
                    break;
                }
            }

            $colCount = max(count($row), count($subRow));
            $map = [
                'header_row'       => $r,
                'data_start_row'   => $r + ($hasSubStart ? 2 : 1),
                'is_actual_layout' => false,
                'col_no'           => null,
                'col_nama'         => $colNama,
                'col_sip'          => null,
                'col_finger'       => null,
                'col_nip'          => null,
                'col_channel'      => null,
                'col_shift'        => $colShift,
                'col_cubicle'      => null,
                'col_fb1_start'    => null,
                'col_fb1_end'      => null,
                'col_fb1_dur'      => null,
                'col_fb2_start'    => null,
                'col_fb2_end'      => null,
                'col_fb2_dur'      => null,
                'col_ab1_start'    => null,
                'col_ab1_end'      => null,
                'col_ab1_dur'      => null,
                'col_ab1_status'   => null,
                'col_ab1_reason'   => null,
                'col_ab2_start'    => null,
                'col_ab2_end'      => null,
                'col_ab2_dur'      => null,
                'col_ab2_status'   => null,
                'col_ab2_reason'   => null,
                'col_clock_in'     => null,
                'col_clock_out'    => null,
                'col_status'       => null,
                'col_keterangan'   => null,
            ];

            $activeGroup = '';
            for ($c = 0; $c < $colCount; $c++) {
                $top = strtoupper(preg_replace('/\s+/', ' ', trim((string)($row[$c] ?? ''))));
                $sub = $hasSubStart ? strtoupper(preg_replace('/\s+/', ' ', trim((string)($subRow[$c] ?? '')))) : '';

                if ($top !== '') {
                    $activeGroup = $top;
                }

                if ($top === 'NO' && $map['col_no'] === null) {
                    $map['col_no'] = $c;
                } elseif (str_contains($top, 'USER NAME SIP') || $top === 'USERNAME SIP' || $top === 'USER SIP') {
                    $map['col_sip'] = $c;
                } elseif (str_contains($top, 'FINGER')) {
                    $map['col_finger'] = $c;
                } elseif ($top === 'NIP') {
                    $map['col_nip'] = $c;
                } elseif (in_array($top, ['CHANNEL', 'LAYANAN', 'JABATAN', 'KANAL'], true)) {
                    $map['col_channel'] = $c;
                } elseif ($top === 'SHIFT') {
                    $map['col_shift'] = $c;
                } elseif ($top === 'CUBICLE' || $top === 'KUBIKAL') {
                    $map['col_cubicle'] = $c;
                } elseif ($top === 'STATUS') {
                    $map['col_status'] = $c;
                } elseif (str_contains($top, 'KETERANGAN') || $top === 'KET') {
                    $map['col_keterangan'] = $c;
                } elseif ($activeGroup === 'CLOCK') {
                    if ($sub === 'IN') $map['col_clock_in'] = $c;
                    elseif ($sub === 'OUT') $map['col_clock_out'] = $c;
                } elseif (str_contains($activeGroup, 'ACTUAL BREAK 1')) {
                    $map['is_actual_layout'] = true;
                    if ($sub === 'START') $map['col_ab1_start'] = $c;
                    elseif ($sub === 'END') $map['col_ab1_end'] = $c;
                    elseif ($sub === 'DURATION') $map['col_ab1_dur'] = $c;
                    elseif (str_contains($sub, 'KETEPATAN')) $map['col_ab1_status'] = $c;
                    elseif ($sub === 'REASON') $map['col_ab1_reason'] = $c;
                } elseif (str_contains($activeGroup, 'ACTUAL BREAK 2')) {
                    $map['is_actual_layout'] = true;
                    if ($sub === 'START') $map['col_ab2_start'] = $c;
                    elseif ($sub === 'END') $map['col_ab2_end'] = $c;
                    elseif ($sub === 'DURATION') $map['col_ab2_dur'] = $c;
                    elseif (str_contains($sub, 'KETEPATAN')) $map['col_ab2_status'] = $c;
                    elseif ($sub === 'REASON') $map['col_ab2_reason'] = $c;
                } elseif (str_contains($activeGroup, 'BREAK 1')) {
                    if (str_contains($activeGroup, 'FORECAST')) {
                        $map['is_actual_layout'] = true;
                    }
                    if ($sub === 'START') $map['col_fb1_start'] = $c;
                    elseif ($sub === 'END') $map['col_fb1_end'] = $c;
                    elseif ($sub === 'DURATION') $map['col_fb1_dur'] = $c;
                } elseif (str_contains($activeGroup, 'BREAK 2')) {
                    if (str_contains($activeGroup, 'FORECAST')) {
                        $map['is_actual_layout'] = true;
                    }
                    if ($sub === 'START') $map['col_fb2_start'] = $c;
                    elseif ($sub === 'END') $map['col_fb2_end'] = $c;
                    elseif ($sub === 'DURATION') $map['col_fb2_dur'] = $c;
                }
            }

            if ($map['col_keterangan'] !== null || $map['col_ab1_start'] !== null) {
                $map['is_actual_layout'] = true;
            }

            return $map;
        }

        return null;
    }

    /**
     * Ekstrak seluruh baris naker (CSO + Non-CSO) dari satu sheet break.
     *
     * @return array{by_row: array<int, array<string, mixed>>, by_slot: array<string, array<string, mixed>>, by_norm_nama: array<string, array<string, mixed>>, by_clean_key: array<string, array<string, mixed>>, rows: array<int, array<string, mixed>>}
     */
    private function extractRowsFromSheet(array $sheet, array $userLookup = []): array
    {
        $rows = $sheet['rows'] ?? [];
        $hdr = $this->detectBreakSheetHeader($rows);
        if ($hdr === null) {
            return ['by_row' => [], 'by_slot' => [], 'by_norm_nama' => [], 'by_clean_key' => [], 'rows' => []];
        }

        $parsedRows = [];
        $byRow = [];
        $bySlot = [];
        $byNormNama = [];
        $byCleanKey = [];

        $count = count($rows);
        for ($r = $hdr['data_start_row']; $r < $count; $r++) {
            $row = $rows[$r] ?? [];
            $nama = trim((string)($row[$hdr['col_nama']] ?? ''));
            if ($nama === '' || strlen($nama) < 2) {
                continue;
            }
            $upperNama = strtoupper(preg_replace('/\s+/', ' ', $nama));
            if (in_array($upperNama, self::SUMMARY_ROW_NAMES, true)) {
                continue;
            }
            $normNama = $this->ruleService->normalizeName($nama);
            $cleanKey = $this->ruleService->normalizeNameKey($nama);
            if ($normNama === '') {
                continue;
            }

            $noVal = $hdr['col_no'] !== null ? trim((string)($row[$hdr['col_no']] ?? '')) : '';
            $sipVal = $hdr['col_sip'] !== null ? $this->cleanFormulaCell($row[$hdr['col_sip']] ?? '') : '';
            $fingerVal = $hdr['col_finger'] !== null ? $this->cleanFormulaCell($row[$hdr['col_finger']] ?? '') : '';
            $nipVal = $hdr['col_nip'] !== null ? $this->cleanFormulaCell($row[$hdr['col_nip']] ?? '') : '';
            $channelVal = $hdr['col_channel'] !== null ? $this->cleanFormulaCell($row[$hdr['col_channel']] ?? '') : '';
            if ($channelVal === '-') {
                $channelVal = '';
            }
            $shiftVal = $hdr['col_shift'] !== null ? strtoupper(trim((string)($row[$hdr['col_shift']] ?? ''))) : '';
            $cubicleVal = $hdr['col_cubicle'] !== null ? trim((string)($row[$hdr['col_cubicle']] ?? '')) : '';

            $matchedRowUser = !empty($userLookup)
                ? $this->resolveMatchedUser($nama, $sipVal, $fingerVal, $userLookup)
                : null;
            $effectiveChannel = $this->resolveSheetRowChannel(['channel' => $channelVal], $matchedRowUser);
            $canonChannelKey = $this->ruleService->canonicalLayananKey($effectiveChannel);

            $b1s = $hdr['col_fb1_start'] !== null ? $this->normalizeTimeString($row[$hdr['col_fb1_start']] ?? null) : '';
            $b1e = $hdr['col_fb1_end'] !== null ? $this->normalizeTimeString($row[$hdr['col_fb1_end']] ?? null) : '';
            $b1d = $hdr['col_fb1_dur'] !== null ? $this->normalizeTimeString($row[$hdr['col_fb1_dur']] ?? null) : '';
            $b2s = $hdr['col_fb2_start'] !== null ? $this->normalizeTimeString($row[$hdr['col_fb2_start']] ?? null) : '';
            $b2e = $hdr['col_fb2_end'] !== null ? $this->normalizeTimeString($row[$hdr['col_fb2_end']] ?? null) : '';
            $b2d = $hdr['col_fb2_dur'] !== null ? $this->normalizeTimeString($row[$hdr['col_fb2_dur']] ?? null) : '';

            $ab1s = $hdr['col_ab1_start'] !== null ? $this->normalizeTimeString($row[$hdr['col_ab1_start']] ?? null) : '';
            $ab1e = $hdr['col_ab1_end'] !== null ? $this->normalizeTimeString($row[$hdr['col_ab1_end']] ?? null) : '';
            $ab1d = $hdr['col_ab1_dur'] !== null ? $this->normalizeTimeString($row[$hdr['col_ab1_dur']] ?? null) : '';
            $ab1St = $hdr['col_ab1_status'] !== null ? $this->cleanFormulaCell($row[$hdr['col_ab1_status']] ?? '') : '';
            $ab1Rs = $hdr['col_ab1_reason'] !== null ? $this->cleanFormulaCell($row[$hdr['col_ab1_reason']] ?? '') : '';

            $ab2s = $hdr['col_ab2_start'] !== null ? $this->normalizeTimeString($row[$hdr['col_ab2_start']] ?? null) : '';
            $ab2e = $hdr['col_ab2_end'] !== null ? $this->normalizeTimeString($row[$hdr['col_ab2_end']] ?? null) : '';
            $ab2d = $hdr['col_ab2_dur'] !== null ? $this->normalizeTimeString($row[$hdr['col_ab2_dur']] ?? null) : '';
            $ab2St = $hdr['col_ab2_status'] !== null ? $this->cleanFormulaCell($row[$hdr['col_ab2_status']] ?? '') : '';
            $ab2Rs = $hdr['col_ab2_reason'] !== null ? $this->cleanFormulaCell($row[$hdr['col_ab2_reason']] ?? '') : '';

            $clockIn = $hdr['col_clock_in'] !== null ? $this->normalizeTimeString($row[$hdr['col_clock_in']] ?? null) : '';
            $clockOut = $hdr['col_clock_out'] !== null ? $this->normalizeTimeString($row[$hdr['col_clock_out']] ?? null) : '';
            $statusKehadiran = $hdr['col_status'] !== null ? $this->cleanFormulaCell($row[$hdr['col_status']] ?? '') : '';
            $keterangan = $hdr['col_keterangan'] !== null ? $this->cleanFormulaCell($row[$hdr['col_keterangan']] ?? '') : '';

            $section = $this->inferSection($effectiveChannel !== '' ? $effectiveChannel : $channelVal);
            $excelRow = $r + 1;
            $slotPrefix = $canonChannelKey !== '' ? $canonChannelKey : $section;
            $slotKey = "{$slotPrefix}|{$noVal}|{$shiftVal}|{$b1s}|{$b2s}";

            $item = [
                'excel_row'              => $excelRow,
                'slot_key'               => $slotKey,
                'no'                     => $noVal,
                'section'                => $section,
                'nama'                   => $nama,
                'norm_nama'              => $normNama,
                'clean_nama_key'         => $cleanKey,
                'username_sip'           => $sipVal,
                'finger_id'              => $fingerVal,
                'nip'                    => $nipVal,
                'channel'                => $channelVal,
                'resolved_channel'       => $effectiveChannel,
                'canon_channel'          => $canonChannelKey,
                'shift_code'             => $shiftVal,
                'cubicle'                => $cubicleVal,
                'break1_start'           => $b1s,
                'break1_end'             => $b1e,
                'break1_duration'        => $b1d,
                'break2_start'           => $b2s,
                'break2_end'             => $b2e,
                'break2_duration'        => $b2d,
                'actual_break1_start'    => $ab1s,
                'actual_break1_end'      => $ab1e,
                'actual_break1_duration' => $ab1d,
                'actual_break1_status'   => $ab1St,
                'actual_break1_reason'   => $ab1Rs,
                'actual_break2_start'    => $ab2s,
                'actual_break2_end'      => $ab2e,
                'actual_break2_duration' => $ab2d,
                'actual_break2_status'   => $ab2St,
                'actual_break2_reason'   => $ab2Rs,
                'clock_in'               => $clockIn,
                'clock_out'              => $clockOut,
                'status_kehadiran'       => $statusKehadiran,
                'keterangan'             => $keterangan,
            ];

            $parsedRows[] = $item;
            $byRow[$excelRow] = $item;
            if (!isset($bySlot[$slotKey])) {
                $bySlot[$slotKey] = $item;
            }
            if (!isset($byNormNama[$normNama])) {
                $byNormNama[$normNama] = $item;
            }
            if ($cleanKey !== '' && !isset($byCleanKey[$cleanKey])) {
                $byCleanKey[$cleanKey] = $item;
            }
        }

        return [
            'by_row'       => $byRow,
            'by_slot'      => $bySlot,
            'by_norm_nama' => $byNormNama,
            'by_clean_key' => $byCleanKey,
            'rows'         => $parsedRows,
        ];
    }

    private function resolveSheetRowChannel(array $rowItem, ?User $matchedUser): string
    {
        $raw = trim((string)($rowItem['channel'] ?? ''));
        if ($raw !== '' && $raw !== '-') {
            return $raw;
        }
        return $this->ruleService->resolveUserLayanan($matchedUser, null);
    }

    private function isSameSwapChannel(?string $channelA, ?string $channelB): bool
    {
        $keyA = $this->ruleService->canonicalLayananKey($channelA);
        $keyB = $this->ruleService->canonicalLayananKey($channelB);
        if ($keyA === '' || $keyB === '') {
            return false;
        }
        return $keyA === $keyB;
    }

    private function findCompatibleForecastSlot(
        array $rowItem,
        string $resolvedChannel,
        string $normNama,
        array $forecastParsed
    ): ?array {
        $candidates = [];
        if (isset($forecastParsed['by_row'][$rowItem['excel_row']])) {
            $candidates[] = $forecastParsed['by_row'][$rowItem['excel_row']];
        }
        if ($rowItem['slot_key'] !== '' && isset($forecastParsed['by_slot'][$rowItem['slot_key']])) {
            $candidates[] = $forecastParsed['by_slot'][$rowItem['slot_key']];
        }

        foreach ($candidates as $cand) {
            if (($cand['norm_nama'] ?? '') === '' || $cand['norm_nama'] === $normNama) {
                continue;
            }
            $candChannel = (string)($cand['resolved_channel'] ?? $cand['channel'] ?? '');
            if ($this->isSameSwapChannel($candChannel, $resolvedChannel)) {
                return $cand;
            }
        }

        return null;
    }

    private function findReciprocalSameChannelPartner(
        string $normNama,
        string $resolvedChannel,
        ?string $originalShiftCode,
        string $actualShiftCode,
        array $forecastParsed,
        array $activeSheetData
    ): ?string {
        if (
            $originalShiftCode === null
            || $originalShiftCode === ''
            || $actualShiftCode === ''
            || $originalShiftCode === $actualShiftCode
            || !$this->isActiveShiftCode($originalShiftCode)
            || !$this->isActiveShiftCode($actualShiftCode)
        ) {
            return null;
        }

        $matches = [];
        foreach ($forecastParsed['rows'] ?? [] as $fcRow) {
            $fcNorm = (string)($fcRow['norm_nama'] ?? '');
            if ($fcNorm === '' || $fcNorm === $normNama) {
                continue;
            }
            $fcChannel = (string)($fcRow['resolved_channel'] ?? $fcRow['channel'] ?? '');
            if (!$this->isSameSwapChannel($fcChannel, $resolvedChannel)) {
                continue;
            }
            if (strtoupper(trim((string)($fcRow['shift_code'] ?? ''))) !== $actualShiftCode) {
                continue;
            }
            $partnerActual = $activeSheetData['by_norm_nama'][$fcNorm] ?? null;
            if ($partnerActual && strtoupper(trim((string)($partnerActual['shift_code'] ?? ''))) === $originalShiftCode) {
                $matches[] = $fcRow['nama'];
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * Ambil peta shift harian (norm_nama => shiftCode) dari Jadwal Final bulanan aktif.
     *
     * @return array<string, string>
     */
    private function loadFinalScheduleShiftMap(int $year, int $month, int $dayNum): array
    {
        $resolved = $this->finalScheduleImportService->resolveActiveScheduleEntries($year, $month);
        $entries = $resolved['entries'] ?? collect();
        if ($entries->isEmpty()) {
            return [];
        }

        $this->finalScheduleImportService->overlayActiveCtdOntoEntries($entries, $year, $month);

        $map = [];
        $dayKey = (string)$dayNum;
        foreach ($entries as $entry) {
            $days = is_array($entry->days) ? $entry->days : [];
            $code = strtoupper(trim((string)($days[$dayKey] ?? ($days[$dayNum] ?? ''))));
            if ($code !== '' && $entry->norm_nama !== '') {
                $map[$entry->norm_nama] = $code;
            }
        }

        return $map;
    }

    /**
     * Gabungkan naker OFF dari Jadwal Final dan akun Naker operasional aktif yang tidak tercantum di sheet tanggal / ACTUAL.
     *
     * @return array<int, array<string, mixed>>
     */
    private function collectOffRosterCandidates(
        array $finalShiftMap,
        int $tahun,
        int $bulan,
        array $seenNormNamas,
        array $seenUserIds,
        array $userLookup
    ): array {
        $resolvedFinal = $this->finalScheduleImportService->resolveActiveScheduleEntries($tahun, $bulan);
        $finalEntries = $resolvedFinal['entries'] ?? collect();

        $candidates = [];
        foreach ($finalEntries as $fe) {
            $norm = (string)$fe->norm_nama;
            $cleanKey = $this->ruleService->normalizeNameKey($fe->nama);
            if (
                $norm === ''
                || isset($seenNormNamas[$norm])
                || ($cleanKey !== '' && isset($seenNormNamas[$cleanKey]))
                || ($fe->user_id && isset($seenUserIds[(int)$fe->user_id]))
                || isset($candidates[$norm])
            ) {
                continue;
            }
            $u = $fe->user_id ? ($userLookup['by_id'][$fe->user_id] ?? null) : null;
            if ($u && $u->isResignedForPeriod($tahun, $bulan)) {
                continue;
            }
            $candidates[$norm] = [
                'user_id'      => $fe->user_id,
                'nama'         => $fe->nama,
                'norm_nama'    => $norm,
                'username_sip' => $fe->username_sip,
                'finger_id'    => $fe->finger_id,
                'nip'          => null,
                'channel'      => $fe->layanan,
                'final_shift'  => $finalShiftMap[$norm] ?? '',
            ];
        }

        // Lengkapi juga dari akun User operasional site aktif apabila belum tercatat di Jadwal Final
        foreach ($userLookup['by_id'] as $u) {
            if (!$this->ruleService->isOperationalNakerUser($u) || $u->isResignedForPeriod($tahun, $bulan)) {
                continue;
            }
            $norm = $this->ruleService->normalizeName($u->name);
            $cleanKey = $this->ruleService->normalizeNameKey($u->name);
            if (
                $norm === ''
                || isset($seenUserIds[$u->id])
                || isset($seenNormNamas[$norm])
                || ($cleanKey !== '' && isset($seenNormNamas[$cleanKey]))
                || isset($candidates[$norm])
            ) {
                continue;
            }
            $candidates[$norm] = [
                'user_id'      => $u->id,
                'nama'         => $u->name,
                'norm_nama'    => $norm,
                'username_sip' => $this->ruleService->resolveUsernameSip($u, $u->name),
                'finger_id'    => $u->finger_id ? (string)$u->finger_id : null,
                'nip'          => null,
                'channel'      => $this->ruleService->resolveUserLayanan($u, null),
                'final_shift'  => $finalShiftMap[$norm] ?? '',
            ];
        }

        return array_values($candidates);
    }

    private function buildSummaryMeta(array $entries, array $sheets, string $scheduleDate, ?string $site): array
    {
        $onDuty = 0;
        $tukarShift = 0;
        $tukarBreak = 0;
        $offLeave = 0;
        $byStatus = [];
        $byShift = [];

        foreach ($entries as $e) {
            $cat = $e['status_category'] ?? 'ON_DUTY';
            $byStatus[$cat] = ($byStatus[$cat] ?? 0) + 1;
            if ($cat === 'ON_DUTY') {
                $onDuty++;
            } else {
                $offLeave++;
            }
            if (!empty($e['is_shift_swapped'])) {
                $tukarShift++;
            }
            if (!empty($e['is_break_swapped'])) {
                $tukarBreak++;
            }
            $sh = strtoupper(trim((string)($e['shift_code'] ?? '')));
            if ($sh !== '') {
                $byShift[$sh] = ($byShift[$sh] ?? 0) + 1;
            }
        }

        ksort($byShift);

        return [
            'schedule_date'      => $scheduleDate,
            'site'               => $site,
            'total_nakers_count' => count($entries),
            'on_duty_count'      => $onDuty,
            'tukar_shift_count'  => $tukarShift,
            'tukar_break_count'  => $tukarBreak,
            'off_leave_count'    => $offLeave,
            'status_breakdown'   => $byStatus,
            'shift_breakdown'    => $byShift,
            'sheets_overview'    => array_map(fn($s) => [
                'name'          => $s['name'],
                'row_count'     => $s['row_count'],
                'col_count'     => $s['col_count'],
                'formula_count' => $s['formula_count'] ?? 0,
            ], $sheets),
        ];
    }

    private function buildUserLookupMaps(): array
    {
        $users = User::with('roles')->get();
        $byId = [];
        $byNormName = [];
        $bySip = [];
        $byFinger = [];

        foreach ($users as $u) {
            $byId[$u->id] = $u;
            $norm = $this->ruleService->normalizeName($u->name);
            if ($norm !== '') {
                $byNormName[$norm] = $u;
            }
            $local = strtolower(trim(explode('@', (string)$u->email)[0] ?? ''));
            if ($local !== '') {
                $bySip[$local] = $u;
            }
            if (!empty($u->finger_id)) {
                $byFinger[trim((string)$u->finger_id)] = $u;
            }
        }

        return [
            'by_id'        => $byId,
            'by_norm_name' => $byNormName,
            'by_sip'       => $bySip,
            'by_finger'    => $byFinger,
        ];
    }

    private function resolveMatchedUser(string $nama, string $sip, string $finger, array $lookup): ?User
    {
        $norm = $this->ruleService->normalizeName($nama);
        if ($norm !== '' && isset($lookup['by_norm_name'][$norm])) {
            return $lookup['by_norm_name'][$norm];
        }
        $cleanKey = $this->ruleService->normalizeNameKey($nama);
        if ($cleanKey !== '') {
            foreach ($lookup['by_id'] ?? [] as $u) {
                if ($this->ruleService->normalizeNameKey($u->name) === $cleanKey) {
                    return $u;
                }
            }
        }
        $sipLower = strtolower(trim($sip));
        if ($sipLower !== '' && isset($lookup['by_sip'][$sipLower])) {
            return $lookup['by_sip'][$sipLower];
        }
        $fingerClean = trim($finger);
        if ($fingerClean !== '' && isset($lookup['by_finger'][$fingerClean])) {
            return $lookup['by_finger'][$fingerClean];
        }
        return null;
    }

    private function classifyStatusCategory(string $shiftCode): string
    {
        $c = strtoupper(trim($shiftCode));
        if ($c === '' || $c === 'L' || $c === 'OFF' || $c === 'LIBUR') {
            return 'OFF';
        }
        if ($c === 'CUTI') return 'CUTI';
        if ($c === 'CTSK') return 'CTSK';
        if ($c === 'CTD') return 'CTD';
        if ($c === 'RESIGN') return 'RESIGN';
        if (in_array($c, ['SAKIT', 'SK', 'IZIN', 'IZ', 'ALPHA', 'AL', 'IK'], true)) {
            return 'ABSENT';
        }
        return 'ON_DUTY';
    }

    private function isActiveShiftCode(string $code): bool
    {
        return $this->classifyStatusCategory($code) === 'ON_DUTY';
    }

    private function inferSection(string $channel): string
    {
        $u = strtoupper(trim($channel));
        if (
            str_starts_with($u, 'NON CSO')
            || str_contains($u, 'SECURITY')
            || str_contains($u, 'PRAMULAYAN')
            || str_contains($u, 'MIDDLE MANAGEMENT')
            || str_contains($u, 'HEAD OF SITE')
            || str_contains($u, 'ADMIN SITE')
            || str_contains($u, 'KOORDINATOR')
            || str_contains($u, 'TECHNICAL SUPPORT')
        ) {
            return 'NON_CSO';
        }
        return 'CSO';
    }

    private function extractSwapPartnerFromNote(string $note): ?string
    {
        if (trim($note) === '') {
            return null;
        }
        if (preg_match('/(?:TUKAR|GANTI|SWAP)\s+(?:SHIFT|BREAK|OFF)\s+(?:DENGAN|DGN|DG|SAMA|SM|KE|:)\s*(.+)$/i', $note, $m)) {
            $partner = trim((string)preg_replace('/\s+/', ' ', $m[1]));
            return $partner !== '' ? $partner : null;
        }
        return null;
    }

    private function cleanFormulaCell(mixed $val): string
    {
        $s = trim((string)$val);
        if ($s === '' || $s === '0' || str_starts_with($s, '#')) {
            return '';
        }
        return $s;
    }

    private function normalizeTimeString(mixed $val): string
    {
        if ($val === null || $val === '') {
            return '';
        }
        if (is_numeric($val)) {
            $num = (float)$val;
            if ($num >= 0 && $num < 1.5) {
                return $this->formatExcelTimeSerial($num, false);
            }
            return '';
        }
        $s = trim((string)$val);
        if ($s === '' || str_starts_with($s, '#')) {
            return '';
        }
        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?/', $s, $m)) {
            $hh = str_pad((string)((int)$m[1]), 2, '0', STR_PAD_LEFT);
            $mm = $m[2];
            if ($hh === '00' && $mm === '00' && (isset($m[3]) ? $m[3] === '00' : true)) {
                return '';
            }
            return "{$hh}:{$mm}";
        }
        return $s;
    }

    private function computeDurationString(?string $start, ?string $end): ?string
    {
        if (!$start || !$end) {
            return null;
        }
        if (!preg_match('/^(\d{2}):(\d{2})$/', $start, $sm) || !preg_match('/^(\d{2}):(\d{2})$/', $end, $em)) {
            return null;
        }
        $sMin = ((int)$sm[1]) * 60 + (int)$sm[2];
        $eMin = ((int)$em[1]) * 60 + (int)$em[2];
        $diff = $eMin - $sMin;
        if ($diff < 0) {
            $diff += 1440;
        }
        if ($diff <= 0 || $diff > 720) {
            return null;
        }
        return sprintf('%02d:%02d', intdiv($diff, 60), $diff % 60);
    }

    private function diffMinutesAbs(string $t1, string $t2): int
    {
        if (!preg_match('/^(\d{2}):(\d{2})$/', $t1, $m1) || !preg_match('/^(\d{2}):(\d{2})$/', $t2, $m2)) {
            return 0;
        }
        $a = ((int)$m1[1]) * 60 + (int)$m1[2];
        $b = ((int)$m2[1]) * 60 + (int)$m2[2];
        return abs($a - $b);
    }

    private function evaluateCellValue(
        mixed $cell,
        string $coord,
        string $sheetName,
        array &$circularFormulas,
        array $loadedSheetLookup = []
    ): array {
        $rawVal = $cell->getValue();
        if (!is_string($rawVal) || !str_starts_with($rawVal, '=')) {
            return ['value' => $rawVal, 'formula' => null];
        }

        if (strtoupper(preg_replace('/\s+/', '', $rawVal)) === '=' . strtoupper($coord)) {
            $circularFormulas[] = [
                'sheet'   => $sheetName,
                'cell'    => $coord,
                'formula' => $rawVal,
            ];
            return ['value' => null, 'formula' => $rawVal];
        }

        // Jika formula merujuk ke sheet bantu di luar sheet tanggal & ACTUAL (tidak dimuat), pakai cached value Excel
        if (!empty($loadedSheetLookup)) {
            $withoutLiterals = preg_replace('/"(?:[^"]|"")*"/', '', $rawVal);
            if (preg_match_all("/(?:'([^']+)'|([A-Za-z0-9_.\\-]+))!/u", (string)$withoutLiterals, $extMatches, PREG_SET_ORDER)) {
                foreach ($extMatches as $m) {
                    $refSheet = strtolower(trim((string)($m[1] !== '' ? $m[1] : ($m[2] ?? ''))));
                    if ($refSheet !== '' && !isset($loadedSheetLookup[$refSheet])) {
                        $old = $cell->getOldCalculatedValue();
                        return ['value' => $old, 'formula' => $rawVal];
                    }
                }
            }
        }

        try {
            $calc = $cell->getCalculatedValue();
            return ['value' => $calc, 'formula' => $rawVal];
        } catch (\Throwable $e) {
            if (stripos($e->getMessage(), 'cyclic') !== false) {
                $circularFormulas[] = [
                    'sheet'   => $sheetName,
                    'cell'    => $coord,
                    'formula' => $rawVal,
                ];
            }
            $old = $cell->getOldCalculatedValue();
            return ['value' => $old, 'formula' => $rawVal];
        }
    }

    private function isTimeOnlyNumberFormat(string $fmt): bool
    {
        if ($fmt === '' || strtoupper($fmt) === 'GENERAL') {
            return false;
        }
        $hasElapsedHour = (bool)preg_match('/\[h+\]/i', $fmt);
        $clean = preg_replace('/\[[^\]]*\]|"[^"]*"/', '', $fmt);
        $hasTimeToken = $hasElapsedHour || (bool)preg_match('/[hs]/i', $clean) || stripos($fmt, 'AM/PM') !== false;
        $hasDateToken = (bool)preg_match('/[yd]/i', $clean);
        return $hasTimeToken && !$hasDateToken && !str_contains($fmt, '%');
    }

    private function isDateNumberFormat(string $fmt): bool
    {
        if ($fmt === '' || strtoupper($fmt) === 'GENERAL') {
            return false;
        }
        $clean = preg_replace('/\[[^\]]*\]|"[^"]*"/', '', $fmt);
        return (bool)preg_match('/[ymd]/i', $clean) && !str_contains($fmt, '%');
    }

    private function formatExcelTimeSerial(float $serial, bool $includeSeconds = false): string
    {
        $totalSeconds = (int)round($serial * 86400);
        if ($totalSeconds < 0) {
            return '';
        }
        $totalSeconds = $totalSeconds % 86400;
        $hours = intdiv($totalSeconds, 3600);
        $mins = intdiv($totalSeconds % 3600, 60);
        $secs = $totalSeconds % 60;
        if ($includeSeconds && $secs > 0) {
            return sprintf('%02d:%02d:%02d', $hours, $mins, $secs);
        }
        return sprintf('%02d:%02d', $hours, $mins);
    }

    private function buildPercentMeta(
        array $percentCellsByCol,
        array $numericCountByCol,
        array $percentCellsByRow,
        array $numericCountByRow,
        array $allPercentCoords
    ): array {
        $percentCols = [];
        foreach ($percentCellsByCol as $cIdx => $cnt) {
            $tot = $numericCountByCol[$cIdx] ?? 0;
            if ($tot > 0 && ($cnt / $tot) >= 0.5) {
                $percentCols[] = (int)$cIdx;
            }
        }
        sort($percentCols);
        $percentColSet = array_flip($percentCols);

        $percentRows = [];
        foreach ($percentCellsByRow as $rIdx => $cnt) {
            $tot = $numericCountByRow[$rIdx] ?? 0;
            if ($tot > 0 && ($cnt / $tot) >= 0.5 && $cnt >= 4) {
                $percentRows[] = (int)$rIdx;
            }
        }
        sort($percentRows);
        $percentRowSet = array_flip($percentRows);

        $extraPercentCells = [];
        foreach (array_keys($allPercentCoords) as $key) {
            [$rStr, $cStr] = explode(':', $key);
            if (!isset($percentColSet[(int)$cStr]) && !isset($percentRowSet[(int)$rStr])) {
                $extraPercentCells[] = $key;
            }
        }

        return [
            'percent_cols'        => $percentCols,
            'percent_rows'        => $percentRows,
            'extra_percent_cells' => $extraPercentCells,
        ];
    }
}
