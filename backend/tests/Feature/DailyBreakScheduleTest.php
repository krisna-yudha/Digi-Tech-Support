<?php

namespace Tests\Feature;

use App\Jobs\RetentionCleanupJob;
use App\Models\CutiFinalSchedule;
use App\Models\CutiFinalScheduleEntry;
use App\Models\DailyBreakEntry;
use App\Models\DailyBreakSchedule;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DailyBreakScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'SPV', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'DC', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'TS', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'Agent', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'Management', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'Non-CSO', 'guard_name' => 'sanctum']);
    }

    private function createSampleBreakWorkbookPath(): string
    {
        $ss = new Spreadsheet();

        // Sheet 1: "31" (Forecast harian)
        $s1 = $ss->getActiveSheet();
        $s1->setTitle('31');
        $s1->setCellValue('A2', 'DAFTAR HADIR PESERTA CODE OF CONDUCT (COC) CONTACT CENTER ICONNET');
        $s1->setCellValue('A3', 'HARI & TANGGAL : KAMIS, 31 DESEMBER 2026');

        $s1->fromArray(['No', 'NAMA', 'NO FINGER', 'NIP', 'CHANNEL', 'SHIFT', 'CUBICLE', 'Break 1', '', '', 'Break 2', '', ''], null, 'A4');
        $s1->fromArray(['', '', '', '', '', '', '', 'Start', 'End', 'Duration', 'Start', 'End', 'Duration'], null, 'A5');
        $s1->mergeCells('H4:J4');
        $s1->mergeCells('K4:M4');

        // Row 6: normal agent (no swap)
        $s1->fromArray([1, 'AJENG DIAN SEPTIYANA', '1276', '95221830ICN', 'CSO INBOUND', 'X', 'A-01', 8.25 / 24, 8.5 / 24, 0.25 / 24, 10.75 / 24, 11.5 / 24, 0.75 / 24], null, 'A6');
        // Row 7: ARIFAH FAJRIN originally on X (will swap with SRI LESTARI)
        $s1->fromArray([2, 'ARIFAH FAJRIN', '1232', '99221851ICN', 'CSO DIGILIVE CHAT - DM', 'X', 'F-2', 8.5 / 24, 8.75 / 24, 0.25 / 24, 11.5 / 24, 12.25 / 24, 0.75 / 24], null, 'A7');
        // Row 8: SRI LESTARI originally on A (will swap with ARIFAH FAJRIN)
        $s1->fromArray([3, 'SRI LESTARI', '1164', '9800001ICN', 'CSO DIGILIVE CHAT - DM', 'A', 'F-14', 9.75 / 24, 10.0 / 24, 0.25 / 24, 12.5 / 24, 13.25 / 24, 0.75 / 24], null, 'A8');
        // Row 9: CUTI
        $s1->fromArray([4, 'DENI NOVIANTO', '1277', '95221831ICN', 'CSO INBOUND', 'CUTI', '', '', '', '', '', '', ''], null, 'A9');
        // Row 10: Break swap candidate (same shift, break changed)
        $s1->fromArray([5, 'ANIK JIHAN FURAEDA', '1284', '00230129ICN', 'CSO DIGILIVE CHAT - DM', 'X', 'F-1', 8.25 / 24, 8.5 / 24, 0.25 / 24, 10.75 / 24, 11.5 / 24, 0.75 / 24], null, 'A10');

        foreach (['H', 'I', 'J', 'K', 'L', 'M'] as $col) {
            for ($r = 6; $r <= 10; $r++) {
                $s1->getStyle($col . $r)->getNumberFormat()->setFormatCode('H:MM');
            }
        }

        // Sheet 2: "ACTUAL" (swaps SRI LESTARI <-> ARIFAH FAJRIN & ANIK JIHAN break swap)
        $s2 = $ss->createSheet();
        $s2->setTitle('ACTUAL');
        $s2->setCellValue('A2', "='31'!A3");
        $s2->setCellValue('A3', 'DAFTAR HADIR PESERTA CODE OF CONDUCT (COC) CONTACT CENTER ICONNET');

        $s2->fromArray(['NO', 'NAMA', 'USER NAME SIP', 'USER NAME BOTIKA', 'NO FINGER', 'NIP', 'CHANNEL', 'SHIFT', 'FORECAST BREAK 1', '', '', 'FORECAST BREAK 2', '', '', 'ACTUAL BREAK 1', '', '', '', '', '', 'ACTUAL BREAK 2', '', '', '', '', '', 'READY', 'CLOCK', '', 'DURASI', 'LOGIN', 'STATUS', 'KETERANGAN'], null, 'A4');
        $s2->fromArray(['', '', '', '', '', '', '', '', 'START', 'END', 'DURATION', 'START', 'END', 'DURATION', 'START', 'END', 'DURATION', 'DEVIASI', 'KETEPATAN AUX', 'REASON', 'START', 'END', 'DURATION', 'DEVIASI (detik)', 'KETEPATAN AUX', 'REASON', '', 'IN', 'OUT', '', '', '', ''], null, 'A5');

        $s2->fromArray([1, 'AJENG DIAN SEPTIYANA', 'ajeng.septiyana', '0', '1276', '95221830ICN', 'CSO INBOUND', 'X', 8.25 / 24, 8.5 / 24, 0.25 / 24, 10.75 / 24, 11.5 / 24, 0.75 / 24], null, 'A6');
        // Row 7 swapped: SRI LESTARI takes X + F-2 + 8:30-8:45 / 11:30-12:15
        $s2->fromArray([2, 'SRI LESTARI', 'sri.lestari', 'SMG SRI LESTARI', '1164', '9800001ICN', 'CSO DIGILIVE CHAT - DM', 'X', 8.5 / 24, 8.75 / 24, 0.25 / 24, 11.5 / 24, 12.25 / 24, 0.75 / 24], null, 'A7');
        $s2->setCellValue('AG7', 'TUKAR SHIFT DENGAN ARIFAH FAJRIN');
        // Row 8 swapped: ARIFAH FAJRIN takes A + F-14 + 9:45-10:00 / 12:30-13:15
        $s2->fromArray([3, 'ARIFAH FAJRIN', 'arifah.fajrin', 'SMG ARIFAH FAJRIN', '1232', '99221851ICN', 'CSO DIGILIVE CHAT - DM', 'A', 9.75 / 24, 10.0 / 24, 0.25 / 24, 12.5 / 24, 13.25 / 24, 0.75 / 24], null, 'A8');
        $s2->setCellValue('AG8', 'TUKAR SHIFT DENGAN SRI LESTARI');
        // Row 9: CUTI
        $s2->fromArray([4, 'DENI NOVIANTO', 'deni.novianto', '0', '1277', '95221831ICN', 'CSO INBOUND', 'CUTI'], null, 'A9');
        // Row 10: Break changed (08:45-09:00 instead of 08:15-08:30)
        $s2->fromArray([5, 'ANIK JIHAN FURAEDA', 'anik.furaeda', 'SMG ANIK JIHAN FURAEDA', '1284', '00230129ICN', 'CSO DIGILIVE CHAT - DM', 'X', 8.75 / 24, 9.0 / 24, 0.25 / 24, 10.75 / 24, 11.5 / 24, 0.75 / 24], null, 'A10');
        $s2->setCellValue('AG10', 'TUKAR BREAK DENGAN AJENG');

        foreach (['I', 'J', 'K', 'L', 'M', 'N'] as $col) {
            for ($r = 6; $r <= 10; $r++) {
                $s2->getStyle($col . $r)->getNumberFormat()->setFormatCode('H:MM');
            }
        }

        // Sheet 3 & 4: auxiliary sheets (harus diabaikan karena hanya butuh sheet tanggal & ACTUAL)
        $s3 = $ss->createSheet();
        $s3->setTitle('DATA BASE ALL NAKER');
        $s3->fromArray(['NO', 'NAMA', 'LAYANAN', 'NO AKUN FINGER', 'JENIS KELAMIN', 'LEVEL', 'LEADER', 'USERNAME SIP', 'USER SYSCAA', 'USER OMNIE', 'NIP'], null, 'A1');
        $s3->fromArray([1, 'AJENG DIAN SEPTIYANA', 'CSO INBOUND', '1276', 'WANITA', 'AGENT', 'TL A', 'ajeng.septiyana', 'ajeng.septiyana', '', '95221830ICN'], null, 'A4');
        $s3->fromArray([2, 'ARIFAH FAJRIN', 'CSO DIGILIVE CHAT - DM', '1232', 'WANITA', 'AGENT', 'TL A', 'arifah.fajrin', 'arifah.fajrin', '', '99221851ICN'], null, 'A5');
        $s3->fromArray([3, 'SRI LESTARI', 'CSO DIGILIVE CHAT - DM', '1164', 'WANITA', 'AGENT', 'TL A', 'sri.lestari', 'sri.lestari', '', '9800001ICN'], null, 'A6');
        $s3->fromArray([4, 'DENI NOVIANTO', 'CSO INBOUND', '1277', 'PRIA', 'AGENT', 'TL A', 'deni.novianto', 'deni.novianto', '', '95221831ICN'], null, 'A7');
        $s3->fromArray([5, 'ANIK JIHAN FURAEDA', 'CSO DIGILIVE CHAT - DM', '1284', 'WANITA', 'AGENT', 'TL A', 'anik.furaeda', 'anik.furaeda', '', '00230129ICN'], null, 'A8');
        $s3->fromArray([6, 'ANNISA SEKAR DANI', 'CSO INBOUND', '1301', 'WANITA', 'AGENT', 'TL A', 'annisa.dani', 'annisa.dani', '', '99220001ICN'], null, 'A9');

        $s4 = $ss->createSheet();
        $s4->setTitle('GRANDQUIZ');
        $s4->fromArray(['NO', 'NAMA', 'NILAI'], null, 'A1');
        $s4->fromArray([1, 'AJENG DIAN SEPTIYANA', 100], null, 'A2');

        $s5 = $ss->createSheet();
        $s5->setTitle('CLOCK IN');
        $s5->fromArray(['NO', 'NIP', 'CLOCK IN'], null, 'A1');
        $s5->fromArray([1, '95221830ICN', '07:55'], null, 'A2');

        $tmpPath = sys_get_temp_dir() . '/test_break_' . uniqid() . '.xlsx';
        $writer = new Xlsx($ss);
        $writer->save($tmpPath);

        return $tmpPath;
    }

    public function test_dc_can_preview_upload_download_delete_and_naker_sees_break_and_shift_swap_overlay(): void
    {
        Storage::fake('local');

        $dc = User::factory()->create(['name' => 'DC Petugas', 'jabatan' => null]);
        $dc->assignRole('DC');

        $annisa = User::factory()->create([
            'name'      => 'ANNISA SEKAR DANI',
            'email'     => 'annisa.dani@ts.internal',
            'jabatan'   => 'CSO INBOUND',
            'finger_id' => '1301',
        ]);
        $annisa->assignRole('Agent');

        $sri = User::factory()->create([
            'name'      => 'SRI LESTARI',
            'email'     => 'sri.lestari@ts.internal',
            'jabatan'   => 'CSO DIGILIVE CHAT - DM',
            'finger_id' => '1164',
        ]);
        $sri->assignRole('Agent');

        $arifah = User::factory()->create([
            'name'      => 'ARIFAH FAJRIN',
            'email'     => 'arifah.fajrin@ts.internal',
            'jabatan'   => 'CSO DIGILIVE CHAT - DM',
            'finger_id' => '1232',
        ]);
        $arifah->assignRole('Agent');

        // Buat Jadwal Final Desember 2026: tanggal 31 SRI LESTARI = A, ARIFAH FAJRIN = X
        $finalSchedule = CutiFinalSchedule::create([
            'title'                  => 'Jadwal Final Desember 2026',
            'tahun'                  => 2026,
            'bulan'                  => 12,
            'layanan'                => 'ALL LAYANAN',
            'original_filename'      => 'jadwal-des-2026.xlsx',
            'file_path'              => 'cuti_final_schedules/dummy.xlsx',
            'imported_nakers_count'  => 2,
            'imported_entries_count' => 2,
            'imported_layanans'      => ['CSO DIGILIVE CHAT - DM'],
            'uploaded_by'            => $dc->id,
        ]);

        CutiFinalScheduleEntry::create([
            'final_schedule_id' => $finalSchedule->id,
            'user_id'           => $sri->id,
            'tahun'             => 2026,
            'bulan'             => 12,
            'nama'              => 'SRI LESTARI',
            'norm_nama'         => 'sri lestari',
            'username_sip'      => 'sri.lestari',
            'layanan'           => 'CSO DIGILIVE CHAT - DM',
            'norm_layanan'      => 'cso digilive chat - dm',
            'days'              => ['30' => 'A', '31' => 'A'],
            'total_hari_kerja'  => 2,
            'total_hari'        => 2,
        ]);

        CutiFinalScheduleEntry::create([
            'final_schedule_id' => $finalSchedule->id,
            'user_id'           => $arifah->id,
            'tahun'             => 2026,
            'bulan'             => 12,
            'nama'              => 'ARIFAH FAJRIN',
            'norm_nama'         => 'arifah fajrin',
            'username_sip'      => 'arifah.fajrin',
            'layanan'           => 'CSO DIGILIVE CHAT - DM',
            'norm_layanan'      => 'cso digilive chat - dm',
            'days'              => ['30' => 'X', '31' => 'X'],
            'total_hari_kerja'  => 2,
            'total_hari'        => 2,
        ]);

        $xlsxPath = $this->createSampleBreakWorkbookPath();
        try {
            $uploadFile = new UploadedFile(
                $xlsxPath,
                'BREAK SMG 31 DESEMBER 2026.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true
            );

            // 1. Agent tidak boleh upload atau preview DC break schedule
            $this->actingAs($sri, 'sanctum')
                ->post('/api/cuti/break-schedules/preview', ['file' => $uploadFile])
                ->assertStatus(403);

            // 2. DC melakukan preview sebelum upload (hanya membaca sheet tanggal 31 & ACTUAL)
            $prevRes = $this->actingAs($dc, 'sanctum')
                ->post('/api/cuti/break-schedules/preview', ['file' => $uploadFile]);
            $prevRes->assertStatus(200)
                ->assertJsonPath('preview.detected_date', '2026-12-31')
                ->assertJsonPath('preview.site', 'SMG')
                ->assertJsonPath('preview.source_sheet', '31, ACTUAL')
                ->assertJsonCount(2, 'preview.sheets')
                ->assertJsonPath('preview.tukar_shift_count', 2)
                ->assertJsonPath('preview.tukar_break_count', 1)
                ->assertJsonPath('preview.off_leave_count', 2); // DENI (CUTI) + ANNISA SEKAR DANI (OFF_ROSTER dari DB/Jadwal Final)
            $this->assertSame(['31', 'ACTUAL'], collect($prevRes->json('preview.sheets'))->pluck('name')->all());

            // 3. DC upload dan simpan file break
            $storeFile = new UploadedFile(
                $xlsxPath,
                'BREAK SMG 31 DESEMBER 2026.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true
            );
            $storeRes = $this->actingAs($dc, 'sanctum')
                ->post('/api/cuti/break-schedules', ['file' => $storeFile]);
            $storeRes->assertStatus(201)
                ->assertJsonPath('data.schedule_date', '2026-12-31')
                ->assertJsonPath('data.tukar_shift_count', 2)
                ->assertJsonPath('data.tukar_break_count', 1)
                ->assertJsonPath('data.has_file', true);

            $schedId = $storeRes->json('data.id');
            $saved = DailyBreakSchedule::find($schedId);
            $this->assertNotNull($saved);
            Storage::disk('local')->assertExists($saved->file_path);

            // 4. DC dapat melihat daftar, detail preview hanya sheet tanggal & ACTUAL (2 sheet), dan unduh file asli
            $this->actingAs($dc, 'sanctum')
                ->getJson('/api/cuti/break-schedules')
                ->assertStatus(200)
                ->assertJsonCount(1, 'data');

            $showRes = $this->actingAs($dc, 'sanctum')
                ->getJson("/api/cuti/break-schedules/{$schedId}");
            $showRes->assertStatus(200)
                ->assertJsonPath('schedule.id', $schedId)
                ->assertJsonCount(2, 'sheets');
            $this->assertSame(['31', 'ACTUAL'], collect($showRes->json('sheets'))->pluck('name')->all());

            $dlRes = $this->actingAs($dc, 'sanctum')
                ->get("/api/cuti/break-schedules/{$schedId}/file");
            $dlRes->assertStatus(200);
            $this->assertStringContainsString('BREAK SMG 31 DESEMBER 2026.xlsx', (string)$dlRes->headers->get('content-disposition'));

            // 5. Naker (SRI LESTARI) melihat jadwal break pribadinya -> dapat shift X, cubicle F-2, break 08:30-08:45 & 11:30-12:15
            // sekaligus melihat rekan satu layanan (CSO DIGILIVE CHAT - DM) tanpa naker layanan lain
            $myRes = $this->actingAs($sri, 'sanctum')
                ->getJson('/api/cuti/break-schedules/my?date=2026-12-31');
            $myRes->assertStatus(200)
                ->assertJsonPath('has_schedule', true)
                ->assertJsonPath('my_entry.nama', 'SRI LESTARI')
                ->assertJsonPath('my_entry.shift_code', 'X')
                ->assertJsonPath('my_entry.original_shift_code', 'A')
                ->assertJsonPath('my_entry.cubicle', 'F-2')
                ->assertJsonPath('my_entry.break1_start', '08:30')
                ->assertJsonPath('my_entry.break1_end', '08:45')
                ->assertJsonPath('my_entry.break2_start', '11:30')
                ->assertJsonPath('my_entry.break2_end', '12:15')
                ->assertJsonPath('my_entry.is_shift_swapped', true)
                ->assertJsonPath('my_entry.swapped_with', 'ARIFAH FAJRIN')
                ->assertJsonPath('team_layanan', 'CSO DIGILIVE CHAT - DM')
                ->assertJsonPath('team_summary.total', 3)
                ->assertJsonPath('team_summary.on_duty', 3)
                ->assertJsonPath('team_summary.tukar_shift', 2)
                ->assertJsonPath('team_summary.tukar_break', 1)
                ->assertJsonPath('team_summary.off_leave', 0)
                ->assertJsonPath('team_entries.0.nama', 'SRI LESTARI')
                ->assertJsonPath('team_entries.0.is_me', true);

            $sriPeerNames = collect($myRes->json('team_entries'))->pluck('nama')->sort()->values()->all();
            $this->assertSame(['ANIK JIHAN FURAEDA', 'ARIFAH FAJRIN', 'SRI LESTARI'], $sriPeerNames);

            // 5b. Naker yang sedang OFF (L) (ANNISA SEKAR DANI - CSO INBOUND) tetap melihat rekan satu layanannya
            $offMyRes = $this->actingAs($annisa, 'sanctum')
                ->getJson('/api/cuti/break-schedules/my?date=2026-12-31');
            $offMyRes->assertStatus(200)
                ->assertJsonPath('my_entry.status_category', 'OFF')
                ->assertJsonPath('team_summary.total', 3)
                ->assertJsonPath('team_summary.on_duty', 1)
                ->assertJsonPath('team_summary.off_leave', 2)
                ->assertJsonPath('team_entries.0.nama', 'ANNISA SEKAR DANI')
                ->assertJsonPath('team_entries.0.is_me', true);

            $annisaPeerNames = collect($offMyRes->json('team_entries'))->pluck('nama')->sort()->values()->all();
            $this->assertSame(['AJENG DIAN SEPTIYANA', 'ANNISA SEKAR DANI', 'DENI NOVIANTO'], $annisaPeerNames);

            // 6. Jadwal harian Naker pada matrix Jadwal Final otomatis berubah mengikuti tukar shift dari jadwal break DC!
            $matrixSri = $this->actingAs($sri, 'sanctum')
                ->getJson('/api/cuti/final-schedules/matrix?year=2026&month=12');
            $matrixSri->assertStatus(200)
                ->assertJsonPath('my_entry.days_by_date.2026-12-30', 'A')
                ->assertJsonPath('my_entry.days_by_date.2026-12-31', 'X')
                ->assertJsonPath('my_entry.break_daily_by_date.2026-12-31.is_shift_swapped', true)
                ->assertJsonPath('my_entry.break_daily_by_date.2026-12-31.original_shift_code', 'A')
                ->assertJsonPath('my_entry.break_daily_by_date.2026-12-31.swapped_with', 'ARIFAH FAJRIN');

            $matrixArifah = $this->actingAs($arifah, 'sanctum')
                ->getJson('/api/cuti/final-schedules/matrix?year=2026&month=12');
            $matrixArifah->assertStatus(200)
                ->assertJsonPath('my_entry.days_by_date.2026-12-30', 'X')
                ->assertJsonPath('my_entry.days_by_date.2026-12-31', 'A')
                ->assertJsonPath('my_entry.break_daily_by_date.2026-12-31.is_shift_swapped', true)
                ->assertJsonPath('my_entry.break_daily_by_date.2026-12-31.original_shift_code', 'X');

            // 7. Jika DC menghapus arsip jadwal break, masuk ke Queue Sampah (2 hari) & matrix kembali ke Jadwal Final semula
            $this->actingAs($dc, 'sanctum')
                ->deleteJson("/api/cuti/break-schedules/{$schedId}")
                ->assertStatus(200)
                ->assertJsonPath('purged', false)
                ->assertJsonPath('trash_count', 1);

            $this->assertSoftDeleted('daily_break_schedules', ['id' => $schedId]);
            Storage::disk('local')->assertExists($saved->file_path);
            $this->assertGreaterThan(0, DailyBreakEntry::where('daily_break_schedule_id', $schedId)->count());

            $this->actingAs($sri, 'sanctum')
                ->getJson('/api/cuti/final-schedules/matrix?year=2026&month=12')
                ->assertStatus(200)
                ->assertJsonPath('my_entry.days_by_date.2026-12-31', 'A');

            // 8. DC dapat memulihkan dari Queue Sampah, lalu hapus permanen menghapus file & seluruh data break
            $this->actingAs($dc, 'sanctum')
                ->postJson("/api/cuti/break-schedules/{$schedId}/restore")
                ->assertStatus(200)
                ->assertJsonPath('trash_count', 0);

            $this->actingAs($sri, 'sanctum')
                ->getJson('/api/cuti/final-schedules/matrix?year=2026&month=12')
                ->assertStatus(200)
                ->assertJsonPath('my_entry.days_by_date.2026-12-31', 'X');

            $this->actingAs($dc, 'sanctum')
                ->deleteJson("/api/cuti/break-schedules/{$schedId}/force")
                ->assertStatus(200);

            $this->assertDatabaseMissing('daily_break_schedules', ['id' => $schedId]);
            $this->assertSame(0, DailyBreakEntry::where('daily_break_schedule_id', $schedId)->count());
            Storage::disk('local')->assertMissing($saved->file_path);
        } finally {
            Carbon::setTestNow();
            @unlink($xlsxPath);
        }
    }

    public function test_break_retention_moves_to_trash_after_10_days_and_purges_after_2_days(): void
    {
        Storage::fake('local');
        Carbon::setTestNow(Carbon::create(2026, 12, 1, 8, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create(['name' => 'DC Retensi', 'jabatan' => null]);
        $dc->assignRole('DC');
        $agent = User::factory()->create(['name' => 'SRI LESTARI', 'jabatan' => 'CSO DIGILIVE CHAT - DM']);
        $agent->assignRole('Agent');

        $xlsxPath = $this->createSampleBreakWorkbookPath();
        try {
            $uploadA = new UploadedFile($xlsxPath, 'BREAK A.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $uploadB = new UploadedFile($xlsxPath, 'BREAK B.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

            $resA = $this->actingAs($dc, 'sanctum')->post('/api/cuti/break-schedules', ['file' => $uploadA])->assertStatus(201);
            $resB = $this->actingAs($dc, 'sanctum')->post('/api/cuti/break-schedules', ['file' => $uploadB])->assertStatus(201);
            $idA = (int)$resA->json('data.id');
            $idB = (int)$resB->json('data.id');

            $filePathA = DailyBreakSchedule::findOrFail($idA)->file_path;
            $filePathB = DailyBreakSchedule::findOrFail($idB)->file_path;

            // Hari ke-9: masih aktif (belum masuk Queue Sampah)
            Carbon::setTestNow(Carbon::create(2026, 12, 10, 8, 0, 0, 'Asia/Jakarta'));
            $this->actingAs($dc, 'sanctum')
                ->getJson('/api/cuti/break-schedules')
                ->assertStatus(200)
                ->assertJsonCount(2, 'data')
                ->assertJsonPath('trash_count', 0);

            // Hari ke-10 lewat 5 menit: otomatis masuk ke Queue Sampah (retensi 10 hari)
            Carbon::setTestNow(Carbon::create(2026, 12, 11, 8, 5, 0, 'Asia/Jakarta'));
            $this->actingAs($dc, 'sanctum')
                ->getJson('/api/cuti/break-schedules')
                ->assertStatus(200)
                ->assertJsonCount(0, 'data')
                ->assertJsonPath('trash_count', 2);

            $this->actingAs($dc, 'sanctum')
                ->getJson('/api/cuti/break-schedules/trash')
                ->assertStatus(200)
                ->assertJsonCount(2, 'data')
                ->assertJsonPath('data.0.trash_source', 'auto_retention');

            // Selama di Queue Sampah, file masih ada & naker tidak lagi memakai data sampah
            Storage::disk('local')->assertExists($filePathA);
            $this->actingAs($agent, 'sanctum')
                ->getJson('/api/cuti/break-schedules/my?date=2026-12-31')
                ->assertStatus(200)
                ->assertJsonPath('has_schedule', false);

            // DC memulihkan jadwal B agar dapat 10 hari aktif baru
            $this->actingAs($dc, 'sanctum')
                ->postJson("/api/cuti/break-schedules/{$idB}/restore")
                ->assertStatus(200)
                ->assertJsonPath('trash_count', 1);

            // Baru 1 hari di Queue Sampah: belum terhapus permanen
            Carbon::setTestNow(Carbon::create(2026, 12, 12, 10, 0, 0, 'Asia/Jakarta'));
            $this->actingAs($dc, 'sanctum')
                ->postJson('/api/cuti/break-schedules/retention/run')
                ->assertStatus(200)
                ->assertJsonPath('sweep.purged_permanently', 0)
                ->assertJsonPath('trash_count', 1);
            Storage::disk('local')->assertExists($filePathA);

            // Setelah 2 hari di Queue Sampah: scheduler RetentionCleanupJob otomatis menghapus permanen file & data break A
            Carbon::setTestNow(Carbon::create(2026, 12, 13, 8, 15, 0, 'Asia/Jakarta'));
            RetentionCleanupJob::dispatchSync();

            $this->assertDatabaseMissing('daily_break_schedules', ['id' => $idA]);
            $this->assertSame(0, DailyBreakEntry::where('daily_break_schedule_id', $idA)->count());
            Storage::disk('local')->assertMissing($filePathA);

            // Jadwal B yang sempat dipulihkan tetap aktif aman beserta filenya
            $this->assertNotNull(DailyBreakSchedule::find($idB));
            Storage::disk('local')->assertExists($filePathB);

            // Uji Kosongkan Sampah manual pada jadwal B setelah masuk sampah manual
            $this->actingAs($dc, 'sanctum')->deleteJson("/api/cuti/break-schedules/{$idB}")->assertStatus(200);
            $this->actingAs($dc, 'sanctum')
                ->postJson('/api/cuti/break-schedules/trash/empty')
                ->assertStatus(200)
                ->assertJsonPath('purged_count', 1);
            $this->assertDatabaseMissing('daily_break_schedules', ['id' => $idB]);
            Storage::disk('local')->assertMissing($filePathB);
        } finally {
            Carbon::setTestNow();
            @unlink($xlsxPath);
        }
    }

    public function test_parses_real_provided_break_excel_when_present(): void
    {
        $realPath = 'c:/Users/yudak/Downloads/digidc/BREAK SMG 31 DESEMBER 2026.xlsx';
        if (!file_exists($realPath)) {
            $this->markTestSkipped('Sample file not present.');
        }

        Storage::fake('local');
        $dc = User::factory()->create(['name' => 'DC Real', 'jabatan' => null]);
        $dc->assignRole('DC');

        // Naker OFF (L) aktif terdaftar di database (tidak tercantum di sheet 31/ACTUAL) tetap termonitor
        $annisaOff = User::factory()->create([
            'name'      => 'ANNISA SEKAR DANI',
            'email'     => 'annisa.dani@ts.internal',
            'jabatan'   => 'CSO INBOUND',
            'finger_id' => '1301',
        ]);
        $annisaOff->assignRole('Agent');

        $upload = new UploadedFile(
            $realPath,
            'BREAK SMG 31 DESEMBER 2026.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        $res = $this->actingAs($dc, 'sanctum')
            ->post('/api/cuti/break-schedules/preview', ['file' => $upload]);
        $res->assertStatus(200)
            ->assertJsonPath('preview.detected_date', '2026-12-31')
            ->assertJsonPath('preview.site', 'SMG')
            ->assertJsonPath('preview.source_sheet', '31, ACTUAL')
            ->assertJsonCount(2, 'preview.sheets')
            ->assertJsonPath('preview.on_duty_count', 130)
            ->assertJsonPath('preview.tukar_shift_count', 18)
            ->assertJsonPath('preview.off_leave_count', 21)
            ->assertJsonPath('preview.total_nakers_count', 151);

        $this->assertSame(['31', 'ACTUAL'], collect($res->json('preview.sheets'))->pluck('name')->all());

        $entries = collect($res->json('preview.entries'));
        $ajengRow = $entries->firstWhere('nama', 'AJENG DIAN SEPTIYANA');
        $this->assertNotNull($ajengRow);
        $this->assertSame('1276', $ajengRow['finger_id']);
        $this->assertSame('95221830ICN', $ajengRow['nip']);
        $this->assertSame('CSO INBOUND', $ajengRow['channel']);
        $this->assertSame('ajeng.septiyana', $ajengRow['username_sip']);

        $sriRow = $entries->firstWhere('nama', 'SRI LESTARI');
        $this->assertNotNull($sriRow);
        $this->assertSame('X', $sriRow['shift_code']);
        $this->assertSame('A', $sriRow['original_shift_code']);
        $this->assertSame('F-2', $sriRow['cubicle']);
        $this->assertSame('08:30', $sriRow['break1_start']);
        $this->assertSame('08:45', $sriRow['break1_end']);
        $this->assertSame('11:30', $sriRow['break2_start']);
        $this->assertSame('12:15', $sriRow['break2_end']);
        $this->assertTrue($sriRow['is_shift_swapped']);
        $this->assertSame('ARIFAH FAJRIN', $sriRow['swapped_with']);

        $offRow = $entries->firstWhere('nama', 'ANNISA SEKAR DANI');
        $this->assertNotNull($offRow);
        $this->assertSame('OFF', $offRow['status_category']);
        $this->assertSame('L', $offRow['shift_code']);

        // Verifikasi alias layanan MYICON+ (tanpa spasi) vs MY ICON+ (pakai spasi) cocok untuk rekan satu layanan
        $rijal = User::factory()->create([
            'name'      => 'RIJAL AMIRUDIN',
            'email'     => 'rijal.amirudin@ts.internal',
            'jabatan'   => 'CSO DIGILIVE CHAT - MYICON+ (ICHAT)',
            'finger_id' => '1269',
        ]);
        $rijal->assignRole('Agent');

        $storeReal = new UploadedFile(
            $realPath,
            'BREAK SMG 31 DESEMBER 2026.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );
        $this->actingAs($dc, 'sanctum')
            ->post('/api/cuti/break-schedules', ['file' => $storeReal])
            ->assertStatus(201);

        $rijalRes = $this->actingAs($rijal, 'sanctum')
            ->getJson('/api/cuti/break-schedules/my?date=2026-12-31');
        $rijalRes->assertStatus(200)
            ->assertJsonPath('my_entry.nama', 'RIJAL AMIRUDIN')
            ->assertJsonPath('my_entry.status_category', 'OFF')
            ->assertJsonPath('team_entries.0.is_me', true);

        $rijalPeers = collect($rijalRes->json('team_entries'));
        $this->assertGreaterThan(5, $rijalPeers->count());
        $this->assertNotNull($rijalPeers->firstWhere('nama', 'ANNISA HANIFARISQI RAHMANIA'));
        $this->assertNull($rijalPeers->firstWhere('nama', 'AJENG DIAN SEPTIYANA'));
    }

    public function test_shifted_excel_rows_never_trigger_false_cross_jabatan_shift_swaps(): void
    {
        Storage::fake('local');

        $dc = User::factory()->create(['name' => 'DC Checker', 'jabatan' => null]);
        $dc->assignRole('DC');

        $ss = new Spreadsheet();

        // Sheet "1" (Forecast 01 Jan 2027)
        $s1 = $ss->getActiveSheet();
        $s1->setTitle('1');
        $s1->setCellValue('A2', 'HARI & TANGGAL : JUMAT, 01 JANUARI 2027');
        $s1->fromArray(['NO', 'NAMA', 'NO FINGER', 'CHANNEL', 'SHIFT', 'CUBICLE', 'Break 1', '', 'Break 2', ''], null, 'A4');
        $s1->fromArray(['', '', '', '', '', '', 'Start', 'End', 'Start', 'End'], null, 'A5');

        // Row 6: DESK CONTROL (row akan tergeser di ACTUAL)
        $s1->fromArray([1, 'UKHTI MURSYIDAH', '1000', 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL', 'A', 'DC-1', 9 / 24, 9.25 / 24, 12 / 24, 12.75 / 24], null, 'A6');
        // Row 7: TECHNICAL SUPPORT (shift A -> tetap A di ACTUAL)
        $s1->fromArray([2, 'GUSTIAN VICKY HERNANDY', '1003', 'NON CSO - TECHNICAL SUPPORT', 'A', 'TS-1', 9 / 24, 9.25 / 24, 12 / 24, 12.75 / 24], null, 'A7');
        // Row 8: TRAINER
        $s1->fromArray([3, 'CATUR WIDJAYANTI', '1004', 'NON CSO - MIDDLE MANAGEMENT TRAINER', 'G', 'TR-1', 10 / 24, 10.25 / 24, 13 / 24, 13.75 / 24], null, 'A8');
        // Row 9: TECHNICAL SUPPORT (shift G -> tetap G di ACTUAL)
        $s1->fromArray([4, 'RISKI RIYAN SAPUTRA', '1002', 'NON CSO - TECHNICAL SUPPORT', 'G', 'TS-2', 10 / 24, 10.25 / 24, 13 / 24, 13.75 / 24], null, 'A9');
        // Row 10: SECURITY
        $s1->fromArray([5, 'SOFII', '1005', 'SECURITY', 'P', 'SEC-1', 11 / 24, 11.25 / 24, 14 / 24, 14.75 / 24], null, 'A10');
        // Row 11: TECHNICAL SUPPORT (shift P -> tetap P di ACTUAL)
        $s1->fromArray([6, 'LR NANDRA PRATAMA', '1001', 'NON CSO - TECHNICAL SUPPORT', 'P', 'TS-3', 11 / 24, 11.25 / 24, 14 / 24, 14.75 / 24], null, 'A11');
        // Row 12 & 13: Tukar shift nyata satu layanan tanpa catatan di KETERANGAN
        $s1->fromArray([7, 'SRI LESTARI', '1164', 'CSO DIGILIVE CHAT - DM', 'A', 'F-14', 9 / 24, 9.25 / 24, 12 / 24, 12.75 / 24], null, 'A12');
        $s1->fromArray([8, 'ARIFAH FAJRIN', '1232', 'CSO DIGILIVE CHAT - DM', 'X', 'F-2', 8 / 24, 8.25 / 24, 11 / 24, 11.75 / 24], null, 'A13');

        // Sheet "ACTUAL" (urutan baris bergeser sehingga GUSTIAN duduk di Row 6 bekas UKHTI, RISKI di Row 8 bekas CATUR, LR NANDRA di Row 10 bekas SOFII)
        $s2 = $ss->createSheet();
        $s2->setTitle('ACTUAL');
        $s2->setCellValue('A2', 'HARI & TANGGAL : JUMAT, 01 JANUARI 2027');
        $s2->fromArray(['NO', 'NAMA', 'NO FINGER', 'CHANNEL', 'SHIFT', 'FORECAST BREAK 1', '', 'FORECAST BREAK 2', '', 'KETERANGAN'], null, 'A4');
        $s2->fromArray(['', '', '', '', '', 'START', 'END', 'START', 'END', ''], null, 'A5');

        $s2->fromArray([1, 'GUSTIAN VICKY HERNANDY', '1003', 'NON CSO - TECHNICAL SUPPORT', 'A', 9 / 24, 9.25 / 24, 12 / 24, 12.75 / 24, ''], null, 'A6');
        $s2->fromArray([2, 'UKHTI MURSYIDAH', '1000', 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL', 'A', 9 / 24, 9.25 / 24, 12 / 24, 12.75 / 24, ''], null, 'A7');
        $s2->fromArray([3, 'RISKI RIYAN SAPUTRA', '1002', 'NON CSO - TECHNICAL SUPPORT', 'G', 10 / 24, 10.25 / 24, 13 / 24, 13.75 / 24, ''], null, 'A8');
        $s2->fromArray([4, 'CATUR WIDJAYANTI', '1004', 'NON CSO - MIDDLE MANAGEMENT TRAINER', 'G', 10 / 24, 10.25 / 24, 13 / 24, 13.75 / 24, ''], null, 'A9');
        $s2->fromArray([5, 'LR NANDRA PRATAMA', '1001', 'NON CSO - TECHNICAL SUPPORT', 'P', 11 / 24, 11.25 / 24, 14 / 24, 14.75 / 24, ''], null, 'A10');
        $s2->fromArray([6, 'SOFII', '1005', 'SECURITY', 'P', 11 / 24, 11.25 / 24, 14 / 24, 14.75 / 24, ''], null, 'A11');
        // Real reciprocal swap in same layanan without explicit note:
        $s2->fromArray([7, 'SRI LESTARI', '1164', 'CSO DIGILIVE CHAT - DM', 'X', 8 / 24, 8.25 / 24, 11 / 24, 11.75 / 24, ''], null, 'A12');
        $s2->fromArray([8, 'ARIFAH FAJRIN', '1232', 'CSO DIGILIVE CHAT - DM', 'A', 9 / 24, 9.25 / 24, 12 / 24, 12.75 / 24, ''], null, 'A13');

        $tmpPath = sys_get_temp_dir() . '/test_shifted_break_' . uniqid() . '.xlsx';
        (new Xlsx($ss))->save($tmpPath);

        try {
            $upload = new UploadedFile(
                $tmpPath,
                'BREAK SMG 01 JANUARI 2027.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true
            );

            $res = $this->actingAs($dc, 'sanctum')
                ->post('/api/cuti/break-schedules/preview', ['file' => $upload]);
            $res->assertStatus(200)
                ->assertJsonPath('preview.tukar_shift_count', 2);

            $entries = collect($res->json('preview.entries'));

            foreach ([
                'GUSTIAN VICKY HERNANDY' => 'TS-1',
                'RISKI RIYAN SAPUTRA'    => 'TS-2',
                'LR NANDRA PRATAMA'      => 'TS-3',
            ] as $tsName => $expectedCubicle) {
                $row = $entries->firstWhere('nama', $tsName);
                $this->assertNotNull($row);
                $this->assertFalse($row['is_shift_swapped'], "Expected {$tsName} NOT flagged as shift swap");
                $this->assertNull($row['swapped_with']);
                $this->assertSame($expectedCubicle, $row['cubicle']);
            }

            // Tukar shift nyata satu layanan tetap terdeteksi beserta pasangannya
            $sri = $entries->firstWhere('nama', 'SRI LESTARI');
            $arifah = $entries->firstWhere('nama', 'ARIFAH FAJRIN');
            $this->assertTrue($sri['is_shift_swapped']);
            $this->assertSame('ARIFAH FAJRIN', $sri['swapped_with']);
            $this->assertSame('A', $sri['original_shift_code']);
            $this->assertSame('X', $sri['shift_code']);
            $this->assertTrue($arifah['is_shift_swapped']);
            $this->assertSame('SRI LESTARI', $arifah['swapped_with']);
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_tukar_off_bidirectional_updates_partner_to_off_in_monitoring_and_final_dashboard(): void
    {
        Storage::fake('local');

        $dc = User::factory()->create(['name' => 'DC Checker Two', 'jabatan' => null]);
        $dc->assignRole('DC');

        $adella = User::factory()->create([
            'name'      => 'ADELLA SUVY FAHRIYATUL AHKAM',
            'email'     => 'adella.ahkam@ts.internal',
            'jabatan'   => 'NON CSO - MIDDLE MANAGEMENT TRAINER',
            'finger_id' => '1011',
        ]);
        $adella->assignRole('Management');

        $catur = User::factory()->create([
            'name'      => 'CATUR WIDJAYANTI',
            'email'     => 'catur.widjayanti@ts.internal',
            'jabatan'   => 'NON CSO - MIDDLE MANAGEMENT TRAINER',
            'finger_id' => '1187',
        ]);
        $catur->assignRole('Management');

        // Jadwal Final Januari 2027: tgl 2 -> ADELLA = L (OFF), CATUR = E (Shift E)
        $finalSchedule = CutiFinalSchedule::create([
            'title'                  => 'Jadwal Final Januari 2027',
            'tahun'                  => 2027,
            'bulan'                  => 1,
            'layanan'                => 'ALL LAYANAN',
            'original_filename'      => 'jadwal-jan-2027.xlsx',
            'file_path'              => 'cuti_final_schedules/dummy2027.xlsx',
            'imported_nakers_count'  => 2,
            'imported_entries_count' => 2,
            'imported_layanans'      => ['NON CSO - MIDDLE MANAGEMENT TRAINER'],
            'uploaded_by'            => $dc->id,
        ]);

        CutiFinalScheduleEntry::create([
            'final_schedule_id' => $finalSchedule->id,
            'user_id'           => $adella->id,
            'tahun'             => 2027,
            'bulan'             => 1,
            'nama'              => 'ADELLA SUVY FAHRIYATUL AHKAM',
            'norm_nama'         => 'adella suvy fahriyatul ahkam',
            'username_sip'      => 'adella.ahkam',
            'layanan'           => 'NON CSO - MIDDLE MANAGEMENT TRAINER',
            'norm_layanan'      => 'non cso - middle management trainer',
            'days'              => ['1' => 'E', '2' => 'L'],
            'total_hari_kerja'  => 1,
            'total_hari'        => 2,
        ]);

        CutiFinalScheduleEntry::create([
            'final_schedule_id' => $finalSchedule->id,
            'user_id'           => $catur->id,
            'tahun'             => 2027,
            'bulan'             => 1,
            'nama'              => 'CATUR WIDJAYANTI',
            'norm_nama'         => 'catur widjayanti',
            'username_sip'      => 'catur.widjayanti',
            'layanan'           => 'NON CSO - MIDDLE MANAGEMENT TRAINER',
            'norm_layanan'      => 'non cso - middle management trainer',
            'days'              => ['1' => 'E', '2' => 'E'],
            'total_hari_kerja'  => 2,
            'total_hari'        => 2,
        ]);

        // Excel Jadwal Break tgl 2 Jan 2027: ADELLA masuk shift E ("TUKAR OFF DENGAN CATUR WIDJAYANTI"), CATUR tidak tercantum krn OFF
        $ss = new Spreadsheet();
        $s1 = $ss->getActiveSheet();
        $s1->setTitle('2');
        $s1->setCellValue('A2', 'HARI & TANGGAL : SABTU, 02 JANUARI 2027');
        $s1->fromArray(['NO', 'NAMA', 'NO FINGER', 'CHANNEL', 'SHIFT', 'CUBICLE', 'Break 1', '', 'Break 2', '', 'KETERANGAN'], null, 'A4');
        $s1->fromArray(['', '', '', '', '', '', 'Start', 'End', 'Start', 'End', ''], null, 'A5');
        $s1->fromArray([1, 'ADELLA SUVY FAHRIYATUL AHKAM', '1011', 'NON CSO - MIDDLE MANAGEMENT TRAINER', 'E', 'T-01', 9 / 24, 9.25 / 24, 12 / 24, 12.75 / 24, 'TUKAR OFF DENGAN CATUR WIDJAYANTI'], null, 'A6');

        $s2 = $ss->createSheet();
        $s2->setTitle('ACTUAL');
        $s2->setCellValue('A2', 'HARI & TANGGAL : SABTU, 02 JANUARI 2027');
        $s2->fromArray(['NO', 'NAMA', 'NO FINGER', 'CHANNEL', 'SHIFT', 'CUBICLE', 'FORECAST BREAK 1', '', 'FORECAST BREAK 2', '', 'KETERANGAN'], null, 'A4');
        $s2->fromArray(['', '', '', '', '', '', 'START', 'END', 'START', 'END', ''], null, 'A5');
        $s2->fromArray([1, 'ADELLA SUVY FAHRIYATUL AHKAM', '1011', 'NON CSO - MIDDLE MANAGEMENT TRAINER', 'E', 'T-01', 9 / 24, 9.25 / 24, 12 / 24, 12.75 / 24, 'TUKAR OFF DENGAN CATUR WIDJAYANTI'], null, 'A6');

        $tmpPath = sys_get_temp_dir() . '/test_tukar_off_' . uniqid() . '.xlsx';
        (new Xlsx($ss))->save($tmpPath);

        try {
            $upload = new UploadedFile(
                $tmpPath,
                'BREAK SMG 02 JANUARI 2027.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true
            );

            $storeRes = $this->actingAs($dc, 'sanctum')
                ->post('/api/cuti/break-schedules', ['file' => $upload])
                ->assertStatus(201);

            $schedId = (int)$storeRes->json('data.id');
            $showRes = $this->actingAs($dc, 'sanctum')
                ->getJson("/api/cuti/break-schedules/{$schedId}")
                ->assertStatus(200);

            $entries = collect($showRes->json('entries'));
            $adellaBreak = $entries->firstWhere('nama', 'ADELLA SUVY FAHRIYATUL AHKAM');
            $caturBreak = $entries->firstWhere('nama', 'CATUR WIDJAYANTI');

            $this->assertNotNull($adellaBreak);
            $this->assertSame('E', $adellaBreak['shift_code']);
            $this->assertSame('L', $adellaBreak['original_shift_code']);
            $this->assertTrue($adellaBreak['is_shift_swapped']);
            $this->assertSame('CATUR WIDJAYANTI', $adellaBreak['swapped_with']);

            // CATUR harus berubah menjadi OFF (L), tidak lagi berbadge hijau "E", serta tercatat Tukar OFF dgn ADELLA
            $this->assertNotNull($caturBreak);
            $this->assertSame('OFF', $caturBreak['status_category']);
            $this->assertSame('L', $caturBreak['shift_code']);
            $this->assertSame('E', $caturBreak['original_shift_code']);
            $this->assertSame('E', $caturBreak['final_schedule_shift']);
            $this->assertTrue($caturBreak['is_shift_swapped']);
            $this->assertSame('ADELLA SUVY FAHRIYATUL AHKAM', $caturBreak['swapped_with']);

            // Pada Dashboard / Matrix Jadwal Mingguan CATUR: tgl 2 berubah dari E menjadi L + override Break ikut muncul!
            $matrixCatur = $this->actingAs($catur, 'sanctum')
                ->getJson('/api/cuti/final-schedules/matrix?year=2027&month=1')
                ->assertStatus(200);

            $matrixCatur
                ->assertJsonPath('my_entry.days_by_date.2027-01-02', 'L')
                ->assertJsonPath('my_entry.break_daily_by_date.2027-01-02.is_shift_swapped', true)
                ->assertJsonPath('my_entry.break_daily_by_date.2027-01-02.original_shift_code', 'E')
                ->assertJsonPath('my_entry.break_daily_by_date.2027-01-02.swapped_with', 'ADELLA SUVY FAHRIYATUL AHKAM');

            // Pada matrix Adella juga membawa cubicle & jam Break untuk tampil di dashboard jadwal
            $adellaMatrixRow = collect($matrixCatur->json('nakers'))->firstWhere('nama', 'ADELLA SUVY FAHRIYATUL AHKAM');
            $this->assertNotNull($adellaMatrixRow);
            $this->assertSame('E', $adellaMatrixRow['days_by_date']['2027-01-02']);
            $this->assertSame('T-01', $adellaMatrixRow['break_daily_by_date']['2027-01-02']['cubicle']);
            $this->assertSame('09:00', $adellaMatrixRow['break_daily_by_date']['2027-01-02']['break1_start']);
            $this->assertSame('12:00', $adellaMatrixRow['break_daily_by_date']['2027-01-02']['break2_start']);

            // Halaman Break Saya milik Catur juga akurat
            $this->actingAs($catur, 'sanctum')
                ->getJson('/api/cuti/break-schedules/my?date=2027-01-02')
                ->assertStatus(200)
                ->assertJsonPath('my_entry.status_category', 'OFF')
                ->assertJsonPath('my_entry.shift_code', 'L')
                ->assertJsonPath('my_entry.original_shift_code', 'E')
                ->assertJsonPath('my_entry.is_shift_swapped', true)
                ->assertJsonPath('my_entry.swapped_with', 'ADELLA SUVY FAHRIYATUL AHKAM');
        } finally {
            @unlink($tmpPath);
        }
    }
}
