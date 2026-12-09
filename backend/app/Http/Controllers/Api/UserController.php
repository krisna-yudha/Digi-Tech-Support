<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\CutiRuleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public function __construct(private CutiRuleService $ruleService)
    {
    }
    public function index(Request $request): JsonResponse
    {
        $query = User::query()->with('roles');

        if ($request->filled('role')) {
            $query->role($request->input('role'));
        }

        if ($request->filled('layanan')) {
            $query->where('jabatan', $request->input('layanan'));
        }

        if ($request->filled('search')) {
            $q = '%' . $request->input('search') . '%';
            $query->where(function ($w) use ($q) {
                $w->where('name', 'like', $q)
                  ->orWhere('email', 'like', $q)
                  ->orWhere('jabatan', 'like', $q);
            });
        }

        $users = $query->orderBy('name')->get();

        return response()->json($users);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:5',
            'gender' => 'nullable|string|in:PRIA,WANITA,LAKI-LAKI,PEREMPUAN',
            'jabatan' => 'nullable|string|max:255',
            'join_date' => 'nullable|date',
            'finger_id' => 'nullable|string|max:50',
            'team_leader' => 'nullable|string|max:255',
            'role' => 'required|string|in:Admin,SPV,DC,TS,Agent'
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'gender' => $validated['gender'] ?? null,
            'jabatan' => $validated['jabatan'] ?? null,
            'join_date' => $this->ruleService->parseJoinDate($validated['join_date'] ?? null),
            'finger_id' => isset($validated['finger_id']) ? trim((string)$validated['finger_id']) ?: null : null,
            'team_leader' => isset($validated['team_leader']) ? trim((string)$validated['team_leader']) ?: null : null,
        ]);

        $user->assignRole($validated['role']);
        $this->syncUserCutiKuota($user);

        return response()->json([
            'message' => "Akun {$user->name} berhasil ditambahkan."
        ], 201);
    }

    /**
     * Sinkronkan data kuota cuti tahunan naker berdasarkan rules & TMT masa kerja aktif.
     */
    private function syncUserCutiKuota(User $user): void
    {
        $isNaker = $user->hasAnyRole(['DC', 'TS', 'Agent', 'SPV']) || !empty(trim((string)$user->jabatan));
        if (!$isNaker) {
            return;
        }

        $currentYear = (int)\Carbon\Carbon::now('Asia/Jakarta')->year;
        $kuota = $this->ruleService->ensureKuotaForNaker($user->name, $user, $user->jabatan, $currentYear);
        if (!empty(trim((string)$user->gender)) && $kuota->gender !== trim((string)$user->gender)) {
            $kuota->gender = trim((string)$user->gender);
            $kuota->save();
        }
    }

    /**
     * Generate standard SIP format from person's name (e.g. "GUSTIAN VICKY HERNANDY" -> "GUSTIAN.HERNANDY")
     */
    private function generateSipFromName(string $name): string
    {
        $parts = preg_split('/[\s\.\'\-]+/', trim($name));
        $parts = array_values(array_filter($parts));
        if (empty($parts)) return 'USER';
        if (count($parts) === 1) return strtoupper($parts[0]);
        return strtoupper($parts[0] . '.' . $parts[count($parts) - 1]);
    }

    /**
     * Parse Excel (.xlsx, .xls) file using PhpSpreadsheet.
     * Supports multi-sheet template with 'DATA CA' SIP scorecard mapping & main plotting sheet.
     */
    private function parseExcelFile(string $filePath): array
    {
        $spreadsheet = IOFactory::load($filePath);

        // 1. Build SIP lookup map from any sheet that contains SIP & NAMA (e.g. 'DATA CA')
        $sipMap = [];
        foreach ($spreadsheet->getAllSheets() as $ws) {
            $hRow = $ws->getHighestDataRow();
            $hCol = $ws->getHighestDataColumn();
            $namaCol = null;
            $sipCol = null;

            for ($r = 1; $r <= min(3, $hRow); $r++) {
                for ($c = 'A'; $c <= $hCol; $c++) {
                    $val = strtoupper(trim((string)$ws->getCell($c . $r)->getValue()));
                    if ($val === 'NAMA' || $val === 'NAME') $namaCol = $c;
                    if ($val === 'SIP' || $val === 'ACCOUNT' || $val === 'AKUN') $sipCol = $c;
                }
                if ($namaCol && $sipCol) break;
            }

            if ($namaCol && $sipCol) {
                for ($r = 2; $r <= $hRow; $r++) {
                    $n = trim((string)$ws->getCell($namaCol . $r)->getValue());
                    $s = trim((string)$ws->getCell($sipCol . $r)->getValue());
                    if (!empty($n) && !empty($s)) {
                        $sipMap[strtoupper($n)] = $s;
                    }
                }
            }
        }

        // 2. Locate main plotting sheet (sheet containing NAMA and LAYANAN/JABATAN, e.g. 'SEMARANG-NOVEMBER 2026')
        $targetSheet = null;
        foreach ($spreadsheet->getAllSheets() as $ws) {
            for ($r = 1; $r <= min(3, $ws->getHighestDataRow()); $r++) {
                $headers = [];
                for ($c = 'A'; $c <= $ws->getHighestDataColumn(); $c++) {
                    $val = strtoupper(trim((string)$ws->getCell($c . $r)->getValue()));
                    if ($val) $headers[$c] = $val;
                }
                if (in_array('NAMA', $headers) && (in_array('LAYANAN', $headers) || in_array('JABATAN', $headers))) {
                    $targetSheet = $ws;
                    break 2;
                }
            }
        }
        if (!$targetSheet) {
            $targetSheet = $spreadsheet->getActiveSheet();
        }

        $hRow = $targetSheet->getHighestDataRow();
        $hCol = $targetSheet->getHighestDataColumn();

        // 3. Detect column indices in the target sheet
        $colMap = ['nama' => null, 'jk' => null, 'layanan' => null, 'account' => null, 'password' => null, 'join_date' => null, 'finger_id' => null, 'team_leader' => null];
        $headerRowIdx = 1;
        for ($r = 1; $r <= min(5, $hRow); $r++) {
            for ($c = 'A'; $c <= $hCol; $c++) {
                $val = strtoupper(trim((string)$targetSheet->getCell($c . $r)->getValue()));
                if ($val === 'NAMA' || $val === 'NAME') { $colMap['nama'] = $c; $headerRowIdx = $r; }
                if (in_array($val, ['JK', 'GENDER', 'JENIS KELAMIN'])) $colMap['jk'] = $c;
                if (in_array($val, ['LAYANAN', 'JABATAN', 'KANAL'])) $colMap['layanan'] = $c;
                if (in_array($val, ['SIP', 'ACCOUNT', 'AKUN', 'EMAIL', 'USERNAME', 'USERNAME SIP'])) $colMap['account'] = $c;
                if (in_array($val, ['PASSWORD', 'PASS'])) $colMap['password'] = $c;
                if (in_array($val, ['TMT', 'TANGGAL MASUK', 'TGL MASUK', 'JOIN DATE', 'JOIN_DATE', 'MULAI KERJA', 'TANGGAL BERGABUNG'])) $colMap['join_date'] = $c;
                if (in_array($val, ['FINGER', 'NO AKUN FINGER', 'NO FINGER', 'FINGER ID', 'ID FINGER'])) $colMap['finger_id'] = $c;
                if (in_array($val, ['TEAM LEADER', 'TL', 'TEAM_LEADER'])) $colMap['team_leader'] = $c;
            }
            if ($colMap['nama']) break;
        }

        // Fallbacks
        if (!$colMap['nama']) $colMap['nama'] = 'B';
        if (!$colMap['jk']) $colMap['jk'] = 'C';
        if (!$colMap['layanan']) $colMap['layanan'] = 'D';

        $parsed = [];
        for ($r = $headerRowIdx + 1; $r <= $hRow; $r++) {
            $nama = trim((string)$targetSheet->getCell($colMap['nama'] . $r)->getValue());
            if (empty($nama) || strtoupper($nama) === 'NAMA') continue;

            $gender = $colMap['jk'] ? trim((string)$targetSheet->getCell($colMap['jk'] . $r)->getValue()) : '';
            $layanan = $colMap['layanan'] ? trim((string)$targetSheet->getCell($colMap['layanan'] . $r)->getValue()) : '';
            $customAccount = $colMap['account'] ? trim((string)$targetSheet->getCell($colMap['account'] . $r)->getValue()) : '';
            $customPassword = $colMap['password'] ? trim((string)$targetSheet->getCell($colMap['password'] . $r)->getValue()) : '';
            $rawJoinDate = $colMap['join_date'] ? $targetSheet->getCell($colMap['join_date'] . $r)->getValue() : null;
            $joinDate = $this->ruleService->parseJoinDate($rawJoinDate);
            $fingerId = $colMap['finger_id'] ? trim((string)($targetSheet->getCell($colMap['finger_id'] . $r)->getOldCalculatedValue() ?: $targetSheet->getCell($colMap['finger_id'] . $r)->getValue())) : '';
            $teamLeader = $colMap['team_leader'] ? trim((string)($targetSheet->getCell($colMap['team_leader'] . $r)->getOldCalculatedValue() ?: $targetSheet->getCell($colMap['team_leader'] . $r)->getValue())) : '';

            $upperNama = strtoupper($nama);
            if (!empty($customAccount)) {
                $rawAccount = $customAccount;
            } elseif (isset($sipMap[$upperNama])) {
                $rawAccount = $sipMap[$upperNama];
            } else {
                $rawAccount = $this->generateSipFromName($nama);
            }

            // Sanitize account / email
            $cleanAccount = trim($rawAccount);
            if (str_contains($cleanAccount, '@')) {
                $parts = explode('@', $cleanAccount, 2);
                $localPart = preg_replace('/[^a-zA-Z0-9._\-]/', '', str_replace(' ', '_', $parts[0]));
                $email = strtolower($localPart) . '@' . trim($parts[1]);
            } else {
                $localPart = preg_replace('/[^a-zA-Z0-9._\-]/', '', str_replace(' ', '.', $cleanAccount));
                $email = strtolower($localPart) . '@ts.internal';
            }

            if (empty($email) || strlen($email) < 3) continue;

            // Role assignment rule:
            // "untuk ts mengacu pada NON CSO - TECHNICAL SUPPORT pada row LAYANAN"
            // "tambahkan role khusus untuk midle management desk kontrol"
            $upperLay = strtoupper($layanan);
            if (str_contains($upperLay, 'DESK CONTROL')) {
                $role = 'DC';
            } elseif (str_contains($upperLay, 'TECHNICAL SUPPORT')) {
                $role = 'TS';
            } else {
                $role = 'Agent';
            }

            $parsed[] = [
                'name'        => $nama,
                'gender'      => $gender,
                'jabatan'     => $layanan,
                'account'     => $localPart,
                'email'       => $email,
                'role'        => $role,
                'join_date'   => $joinDate,
                'finger_id'   => $fingerId ?: null,
                'team_leader' => $teamLeader ?: null,
                'password'    => !empty($customPassword) ? $customPassword : '12345',
            ];
        }

        return $parsed;
    }

    /**
     * Parse CSV file content and return structured user data.
     */
    private function parseCsvContent(string $content): array|\Illuminate\Http\JsonResponse
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $firstLine = fgets($handle);
        if ($firstLine === false) {
            fclose($handle);
            return response()->json(['message' => 'File kosong atau tidak valid.'], 422);
        }

        // Deteksi delimiter dari baris pertama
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
        // Lewati BOM (Byte Order Mark) jika ada
        $bom = fread($handle, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        $parsedUsers = [];
        $isFirstLine = true;
        $map = ['name' => -1, 'gender' => -1, 'jabatan' => -1, 'account' => -1, 'password' => -1, 'join_date' => -1, 'finger_id' => -1, 'team_leader' => -1];

        while (($row = fgetcsv($handle, 10000, $delimiter)) !== false) {
            if (empty(array_filter($row))) continue;

            if ($isFirstLine) {
                $isFirstLine = false;
                $firstCell = strtoupper(trim($row[0] ?? ''));
                if ($firstCell === 'NO' || !is_numeric($firstCell)) {
                    foreach ($row as $idx => $colName) {
                        $col = strtoupper(trim($colName));
                        if ($col === 'NAMA' || $col === 'NAME') $map['name'] = $idx;
                        elseif (in_array($col, ['JK', 'GENDER', 'JENIS KELAMIN'])) $map['gender'] = $idx;
                        elseif (in_array($col, ['LAYANAN', 'JABATAN', 'ROLE', 'KANAL'])) $map['jabatan'] = $idx;
                        elseif (in_array($col, ['SIP', 'ACCOUNT', 'AKUN', 'EMAIL', 'USERNAME', 'USER', 'USERNAME SIP'])) $map['account'] = $idx;
                        elseif (in_array($col, ['PASSWORD', 'PASS'])) $map['password'] = $idx;
                        elseif (in_array($col, ['TMT', 'TANGGAL MASUK', 'TGL MASUK', 'JOIN DATE', 'JOIN_DATE', 'MULAI KERJA', 'TANGGAL BERGABUNG'])) $map['join_date'] = $idx;
                        elseif (in_array($col, ['FINGER', 'NO AKUN FINGER', 'NO FINGER', 'FINGER ID', 'ID FINGER'])) $map['finger_id'] = $idx;
                        elseif (in_array($col, ['TEAM LEADER', 'TL', 'TEAM_LEADER'])) $map['team_leader'] = $idx;
                    }
                    continue;
                }
            }

            $name = ''; $gender = ''; $jabatan = ''; $account = ''; $password = ''; $rawJoinDate = null; $fingerId = ''; $teamLeader = '';

            if ($map['name'] !== -1 && $map['account'] !== -1) {
                $name        = trim($row[$map['name']] ?? '');
                $gender      = $map['gender'] !== -1 ? trim($row[$map['gender']] ?? '') : '';
                $jabatan     = $map['jabatan'] !== -1 ? trim($row[$map['jabatan']] ?? '') : '';
                $account     = trim($row[$map['account']] ?? '');
                $password    = $map['password'] !== -1 && !empty(trim($row[$map['password']] ?? ''))
                    ? trim($row[$map['password']]) : '12345';
                $rawJoinDate = $map['join_date'] !== -1 ? trim($row[$map['join_date']] ?? '') : null;
                $fingerId    = $map['finger_id'] !== -1 ? trim($row[$map['finger_id']] ?? '') : '';
                $teamLeader  = $map['team_leader'] !== -1 ? trim($row[$map['team_leader']] ?? '') : '';
            } else {
                if (count($row) >= 5 && (is_numeric($row[0]) || empty($row[0]))) {
                    [$_, $name, $gender, $jabatan, $account] = $row;
                    $password = !empty(trim($row[5] ?? '')) ? trim($row[5]) : '12345';
                } elseif (count($row) >= 4) {
                    [$name, $gender, $jabatan, $account] = $row;
                    $password = !empty(trim($row[4] ?? '')) ? trim($row[4]) : '12345';
                } else {
                    $name = trim($row[1] ?? $row[0] ?? '');
                    $gender = trim($row[2] ?? '');
                    $jabatan = trim($row[3] ?? '');
                    $account = $this->generateSipFromName($name);
                    $password = '12345';
                }
            }

            if (empty(trim($name))) continue;
            if (empty(trim($account))) {
                $account = $this->generateSipFromName($name);
            }

            // Sanitasi account: hapus spasi dan karakter yang tidak valid di local-part email
            $accountClean = trim($account);
            if (str_contains($accountClean, '@')) {
                // Sudah ada domain, gunakan apa adanya tapi trim spasi
                $parts = explode('@', $accountClean, 2);
                $localPart = preg_replace('/[^a-zA-Z0-9._\-]/', '', str_replace(' ', '_', $parts[0]));
                $email = strtolower($localPart) . '@' . trim($parts[1]);
            } else {
                // Bersihkan local part: ganti spasi dengan dot/underscore, hilangkan karakter aneh
                $localPart = preg_replace('/[^a-zA-Z0-9._\-]/', '', str_replace(' ', '.', $accountClean));
                $email = strtolower($localPart) . '@ts.internal';
            }

            if (empty($email) || strlen($email) < 3) continue;

            $upperJab = strtoupper($jabatan);
            if (str_contains($upperJab, 'DESK CONTROL')) {
                $role = 'DC';
            } elseif (str_contains($upperJab, 'TECHNICAL SUPPORT')) {
                $role = 'TS';
            } else {
                $role = 'Agent';
            }

            $parsedUsers[] = [
                'email'       => $email,
                'account'     => $localPart,
                'name'        => trim($name),
                'gender'      => trim($gender),
                'jabatan'     => trim($jabatan),
                'role'        => $role,
                'join_date'   => $this->ruleService->parseJoinDate($rawJoinDate),
                'finger_id'   => $fingerId ?: null,
                'team_leader' => $teamLeader ?: null,
                'password'    => trim($password),
            ];
        }
        fclose($handle);

        return $parsedUsers;
    }

    /**
     * Preview import (Excel or CSV parse only, no DB write).
     */
    public function previewImport(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:15360']]);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        if (!in_array($ext, ['xlsx', 'xls', 'csv', 'txt'])) {
            return response()->json(['message' => 'Format file tidak didukung. Harap unggah file .xlsx, .xls, atau .csv.'], 422);
        }

        try {
            if (in_array($ext, ['xlsx', 'xls'])) {
                $result = $this->parseExcelFile($file->getRealPath());
            } else {
                $content = $file->get();
                if ($content === false) {
                    return response()->json(['message' => 'Gagal membaca isi file.'], 500);
                }
                $result = $this->parseCsvContent($content);
            }
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Gagal memproses file template Excel/CSV: ' . $e->getMessage()], 422);
        }

        if ($result instanceof \Illuminate\Http\JsonResponse) return $result;

        if (empty($result)) {
            return response()->json(['message' => 'Tidak ada data tenaga kerja yang valid ditemukan pada template.'], 422);
        }

        // Fetch existing users and index by LOWER(TRIM(name)) AND LOWER(email)
        $existingUsers = User::with('roles')->get();
        $byName = [];
        $byEmail = [];
        foreach ($existingUsers as $u) {
            $norm = strtolower(preg_replace('/\s+/', ' ', trim($u->name)));
            if (!empty($norm)) {
                $byName[$norm] = $u;
            }
            $e = strtolower(trim($u->email));
            if (!empty($e)) {
                $byEmail[$e] = $u;
            }
        }

        $existingCount = 0;
        $tsCount = 0;
        $dcCount = 0;
        $agentCount = 0;
        $spvCount = 0;
        $layananChangedCount = 0;
        $roleChangedCount = 0;
        $newCount = 0;

        foreach ($result as &$row) {
            $lowerEmail = strtolower(trim($row['email']));
            $normName   = strtolower(preg_replace('/\s+/', ' ', trim($row['name'])));

            $existingUser = null;
            $matchedBy = null;

            // Prioritaskan pencocokan nama lengkap (identitas fisik naker)
            if (isset($byName[$normName])) {
                $existingUser = $byName[$normName];
                $matchedBy = 'name';
            } elseif (isset($byEmail[$lowerEmail])) {
                $existingUser = $byEmail[$lowerEmail];
                $matchedBy = 'email';
            }

            if ($existingUser) {
                $existingCount++;
                $row['exists'] = true;
                $row['matched_by'] = $matchedBy;

                $prevRole = $existingUser->roles->first()?->name ?? 'Agent';
                $prevJabatan = trim($existingUser->jabatan ?? '');
                $targetRole = $row['role']; // 'TS' atau 'Agent' dari sheet

                $row['prev_role'] = $prevRole;
                $row['prev_jabatan'] = $prevJabatan;
                $row['prev_join_date'] = $existingUser->join_date?->format('Y-m-d');
                if (empty($row['join_date']) && $row['prev_join_date']) {
                    $row['join_date'] = $row['prev_join_date'];
                }

                // Cek apakah user adalah SPV / Admin (role terlindungi)
                if ($existingUser->hasRole('SPV') || $existingUser->hasRole('Admin')) {
                    $row['is_spv'] = true;
                    $row['role'] = $existingUser->hasRole('SPV') ? 'SPV' : 'Admin';
                    $spvCount++;
                    $row['status'] = 'spv_tetap';
                    $row['status_label'] = 'SPV (Tetap)';
                    $row['status_desc'] = 'Role SPV/Admin terlindungi & tidak diubah.';
                } else {
                    $row['is_spv'] = false;
                    $row['role'] = $targetRole;

                    $isLayananChanged = (!empty($prevJabatan) && strcasecmp($prevJabatan, trim($row['jabatan'])) !== 0);
                    $isRoleChanged = ($prevRole !== $targetRole);

                    $row['is_layanan_changed'] = $isLayananChanged;
                    $row['is_role_changed'] = $isRoleChanged;

                    if ($isLayananChanged) $layananChangedCount++;
                    if ($isRoleChanged) $roleChangedCount++;

                    if ($isRoleChanged && $isLayananChanged) {
                        $row['status'] = 'role_and_layanan_changed';
                        $row['status_label'] = "Assesment & Pindah ({$prevRole} → {$targetRole})";
                        $row['status_desc'] = "Dari {$prevJabatan} ke {$row['jabatan']}";
                    } elseif ($isRoleChanged) {
                        $row['status'] = 'role_changed';
                        $row['status_label'] = "Assesment ({$prevRole} → {$targetRole})";
                        $row['status_desc'] = "Role berubah dari {$prevRole} ke {$targetRole}";
                    } elseif ($isLayananChanged) {
                        $row['status'] = 'layanan_changed';
                        $row['status_label'] = 'Pindah Layanan';
                        $row['status_desc'] = "Pindah dari {$prevJabatan} ke {$row['jabatan']}";
                    } else {
                        $row['status'] = 'tetap';
                        $row['status_label'] = 'Tetap';
                        $row['status_desc'] = 'Layanan dan role tetap sama';
                    }
                }
            } else {
                $newCount++;
                $row['exists'] = false;
                $row['is_spv'] = false;
                $row['matched_by'] = null;
                $row['prev_role'] = null;
                $row['prev_jabatan'] = null;
                $row['is_layanan_changed'] = false;
                $row['is_role_changed'] = false;
                $row['status'] = 'baru';
                $row['status_label'] = 'Baru';
                $row['status_desc'] = 'Naker baru terdaftar di sistem';
            }

            if ($row['role'] === 'TS') $tsCount++;
            elseif ($row['role'] === 'DC') $dcCount++;
            elseif ($row['role'] === 'Agent') $agentCount++;
        }

        return response()->json([
            'data'                  => $result,
            'total'                 => count($result),
            'existing_count'        => $existingCount,
            'new_count'             => $newCount,
            'layanan_changed_count' => $layananChangedCount,
            'role_changed_count'    => $roleChangedCount,
            'spv_count'             => $spvCount,
            'ts_count'              => $tsCount,
            'dc_count'              => $dcCount,
            'agent_count'           => $agentCount,
        ]);
    }

    /**
     * Commit import from pre-parsed JSON payload (no file re-read needed).
     */
    public function importAgents(Request $request): JsonResponse
    {
        $request->validate([
            'users'             => ['required', 'array', 'min:1'],
            'users.*.name'      => ['required', 'string'],
            'users.*.email'     => ['required', 'string', 'min:3'],  // tidak pakai rule 'email' agar @ts.internal lolos
            'users.*.gender'    => ['nullable', 'string'],
            'users.*.jabatan'   => ['nullable', 'string'],
            'users.*.role'        => ['nullable', 'string'],
            'users.*.join_date'   => ['nullable', 'date'],
            'users.*.finger_id'   => ['nullable', 'string', 'max:50'],
            'users.*.team_leader' => ['nullable', 'string', 'max:255'],
            'users.*.password'    => ['nullable', 'string'],
        ]);

        DB::beginTransaction();
        try {
            $count = 0;
            $updatedCount = 0;
            $insertedCount = 0;

            foreach ($request->input('users') as $userData) {
                $email = strtolower(trim($userData['email']));
                $rawName = trim($userData['name']);
                $normName = strtolower(preg_replace('/\s+/', ' ', $rawName));

                // 1. Cari user existing: utamakan Nama Lengkap (identitas fisik utama), lalu fallback ke Email
                $user = User::with('roles')
                    ->whereRaw('LOWER(TRIM(name)) = ?', [$normName])
                    ->orWhereRaw('LOWER(email) = ?', [$email])
                    ->first();

                $isNew = false;
                if (!$user) {
                    $user = new User();
                    $user->email = $email;
                    $isNew = true;
                    $insertedCount++;
                } else {
                    $updatedCount++;
                }

                $oldJabatan = $user->jabatan;
                $oldRole = $user->roles->first()?->name ?? 'Agent';

                $user->name = $rawName;
                $user->gender = $userData['gender'] ?? $user->gender;
                $user->jabatan = $userData['jabatan'] ?? $user->jabatan;
                if (!empty($userData['join_date'])) {
                    $parsedJd = $this->ruleService->parseJoinDate($userData['join_date']);
                    if ($parsedJd !== null) {
                        $user->join_date = $parsedJd;
                    }
                }
                if (!empty($userData['finger_id'])) {
                    $user->finger_id = trim((string)$userData['finger_id']);
                }
                if (!empty($userData['team_leader'])) {
                    $user->team_leader = trim((string)$userData['team_leader']);
                }

                // Jika user lama dan email baru berbeda (misal format SIP baru saat TS),
                // sinkronkan email jika email baru belum dipakai user lain
                if (!$isNew && strtolower($user->email) !== $email) {
                    $emailConflict = User::where('id', '!=', $user->id)
                        ->whereRaw('LOWER(email) = ?', [$email])
                        ->exists();
                    if (!$emailConflict) {
                        $user->email = $email;
                    }
                }

                // Password handling:
                // Jangan reset password user yang sudah ada ke '12345' jika mereka sudah memiliki password aktif,
                // kecuali ada password kustom khusus yang diinputkan selain '12345'.
                if (!empty($userData['password']) && $userData['password'] !== '12345') {
                    $user->password = Hash::make($userData['password']);
                } elseif ($isNew) {
                    $user->password = Hash::make(!empty($userData['password']) ? $userData['password'] : '12345');
                }

                // Role handling:
                // "role yang tidak berubah adalah spv":
                // If user is SPV or Admin, do NOT overwrite their role!
                if ($user->hasRole('SPV') || $user->hasRole('Admin')) {
                    $newRole = $user->hasRole('SPV') ? 'SPV' : 'Admin';
                } else {
                    $targetRole = !empty($userData['role']) ? trim($userData['role']) : null;
                    if (!$targetRole) {
                        $upperJab = strtoupper($user->jabatan ?? '');
                        if (str_contains($upperJab, 'DESK CONTROL')) {
                            $targetRole = 'DC';
                        } elseif (str_contains($upperJab, 'TECHNICAL SUPPORT')) {
                            $targetRole = 'TS';
                        } else {
                            $targetRole = 'Agent';
                        }
                    }
                    Role::firstOrCreate(['name' => $targetRole, 'guard_name' => 'sanctum']);
                    $user->syncRoles([$targetRole]);
                    $newRole = $targetRole;
                }

                // Catat audit trail ploting_history jika ada perubahan layanan atau role pada naker existing
                if (!$isNew && ($oldJabatan !== $user->jabatan || $oldRole !== $newRole)) {
                    $history = $user->ploting_history ?? [];
                    $history[] = [
                        'from_jabatan' => $oldJabatan,
                        'to_jabatan'   => $user->jabatan,
                        'from_role'    => $oldRole,
                        'to_role'      => $newRole,
                        'changed_at'   => now()->toIso8601String(),
                    ];
                    $user->ploting_history = $history;
                }

                $user->save();
                $this->syncUserCutiKuota($user);
                $count++;
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal memproses import: ' . $e->getMessage()], 422);
        }

        return response()->json([
            'message'        => "Berhasil memproses {$count} data naker ({$insertedCount} baru, {$updatedCount} diperbarui/dimutasi).",
            'count'          => $count,
            'inserted_count' => $insertedCount,
            'updated_count'  => $updatedCount,
        ]);
    }

    /**
     * Upload signature image for logged-in user or specified user.
     */
    public function uploadSignature(Request $request): JsonResponse
    {
        $request->validate([
            'signature' => ['required', 'image', 'mimes:png,jpg,jpeg,svg,webp', 'max:2048'],
        ]);

        $user = $request->user();

        // Optional target user_id for Admin/SPV uploading on behalf of user
        if ($request->has('user_id') && ($user->hasRole('Admin') || $user->hasRole('SPV'))) {
            $targetUser = User::find($request->input('user_id'));
            if ($targetUser) $user = $targetUser;
        }

        $path = $request->file('signature')->store('signatures', 'public');

        if ($user->signature && \Illuminate\Support\Facades\Storage::disk('public')->exists($user->signature)) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($user->signature);
        }

        $user->signature = $path;
        $user->save();

        return response()->json([
            'message'       => 'Tanda tangan berhasil diunggah.',
            'signature_url' => asset('storage/' . $path),
            'user'          => $user,
        ]);
    }

    /**
     * Delete signature image for logged-in user.
     */
    public function deleteSignature(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->signature && \Illuminate\Support\Facades\Storage::disk('public')->exists($user->signature)) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($user->signature);
        }

        $user->signature = null;
        $user->save();

        return response()->json([
            'message' => 'Tanda tangan akun Anda berhasil dihapus.',
            'user'    => $user,
        ]);
    }

    public function destroy(User $user, Request $request): JsonResponse
    {
        // Prevent deleting yourself
        if ($user->id === $request->user()->id) {
            return response()->json(['message' => 'Tidak dapat menghapus akun sendiri.'], 422);
        }

        // Remove tokens before deleting
        $user->tokens()->delete();
        $user->delete();

        return response()->json(['message' => "Akun {$user->name} berhasil dihapus."]);
    }
}
