<?php

namespace Tests\Feature;

use App\Models\CutiKuota;
use App\Models\CutiRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CutiMonitoringTest extends TestCase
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
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function nextSubmissionMonth(): Carbon
    {
        return Carbon::now('Asia/Jakarta')->startOfMonth()->addMonth();
    }

    public function test_can_get_cuti_rekap(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Agent');

        CutiKuota::create([
            'nama'        => 'Test Naker',
            'site'        => 'SMG',
            'layanan'     => 'CSO INBOUND',
            'tahun'       => 2026,
            'hak_cuti'    => 12,
            'cuti_diambil'=> 4,
            'sisa_cuti'   => 8,
            'status_cuti' => 'SISA CUTI AMAN',
            'kehadiran_pct' => 100.00,
            'ketepatan_hadir_pct' => 100.00,
            'total_late_minutes' => 0,
        ]);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/cuti/rekap');
        $response->assertStatus(200)
            ->assertJsonStructure([
                'summary' => [
                    'total_naker',
                    'total_hak_cuti',
                    'total_cuti_diambil',
                    'total_sisa_cuti',
                ],
                'data',
            ]);
    }

    public function test_agent_can_submit_request_and_dc_can_approve_switch(): void
    {
        $agent = User::factory()->create(['name' => 'Budi Santoso']);
        $agent->assignRole('Agent');

        $dc = User::factory()->create(['name' => 'DC Officer']);
        $dc->assignRole('DC');

        $nextMonth = $this->nextSubmissionMonth();
        $targetYear = (int)$nextMonth->year;
        $d25 = $nextMonth->copy()->day(25)->format('Y-m-d');
        $d26 = $nextMonth->copy()->day(26)->format('Y-m-d');
        $d28 = $nextMonth->copy()->day(28)->format('Y-m-d');
        $d27or29 = $nextMonth->copy()->day(min(29, $nextMonth->daysInMonth))->format('Y-m-d');
        if ($d27or29 === $d28) {
            $d27or29 = $nextMonth->copy()->day(27)->format('Y-m-d');
        }
        $switchDates = [$d28, $d27or29];
        sort($switchDates);

        $kuota = CutiKuota::create([
            'nama'        => 'Budi Santoso',
            'site'        => 'SMG',
            'layanan'     => 'CSO INBOUND',
            'tahun'       => $targetYear,
            'hak_cuti'    => 12,
            'cuti_diambil'=> 2,
            'sisa_cuti'   => 10,
            'status_cuti' => 'SISA CUTI AMAN',
            'kehadiran_pct' => 100.00,
            'ketepatan_hadir_pct' => 100.00,
            'total_late_minutes' => 0,
        ]);

        // 1. Agent submits request cuti for next month
        $reqPayload = [
            'nama'         => 'Budi Santoso',
            'layanan'      => 'CSO INBOUND',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => $d25,
            'end_date'     => $d26,
            'total_days'   => 2,
            'alasan'       => 'Acara keluarga',
        ];

        $reqRes = $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', $reqPayload);
        $reqRes->assertStatus(201);

        $createdReq = CutiRequest::where('nama', 'Budi Santoso')->first();
        $this->assertNotNull($createdReq);
        $this->assertEquals('PENDING', $createdReq->status);
        $this->assertEquals(100.00, $createdReq->kehadiran_pct);

        // 2. DC approves with switch
        $switchPayload = [
            'action'         => 'APPROVE_SWITCH',
            'dates_approved' => $switchDates,
            'switch_notes'   => 'Digeser karena kuota shift penuh',
        ];

        $appRes = $this->actingAs($dc, 'sanctum')->postJson("/api/cuti/requests/{$createdReq->id}/approve", $switchPayload);
        $appRes->assertStatus(200);

        $createdReq->refresh();
        $this->assertEquals('APPROVED_SWITCH', $createdReq->status);
        $this->assertEquals($switchDates, $createdReq->dates_approved);

        // Check kuota reduced for target year
        $kuota->refresh();
        $this->assertEquals(4, $kuota->cuti_diambil);
        $this->assertEquals(8, $kuota->sisa_cuti);
    }

    public function test_ctd_reduces_cuti_tahunan(): void
    {
        $dc = User::factory()->create(['name' => 'DC Officer']);
        $dc->assignRole('DC');

        $kuota = CutiKuota::create([
            'nama'        => 'Agus Pratama',
            'site'        => 'SMG',
            'layanan'     => 'CSO INBOUND',
            'tahun'       => 2026,
            'hak_cuti'    => 12,
            'cuti_diambil'=> 0,
            'sisa_cuti'   => 12,
            'total_ctd'   => 0,
            'status_cuti' => 'SISA CUTI AMAN',
        ]);

        $payload = [
            'nama'    => 'Agus Pratama',
            'tanggal' => '2026-11-20',
            'alasan'  => 'Sakit mendadak',
        ];

        $res = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/ctd', $payload);
        $res->assertStatus(201);

        $kuota->refresh();
        $this->assertEquals(1, $kuota->cuti_diambil);
        $this->assertEquals(11, $kuota->sisa_cuti);
        $this->assertEquals(1, $kuota->total_ctd);
    }

    public function test_can_get_schedule_matrix_with_pending_and_approved_filters(): void
    {
        $user = User::factory()->create();
        $user->assignRole('DC');

        // Create a pending request
        CutiRequest::create([
            'nama'            => 'Dewi Sri',
            'layanan'         => 'CSO DIGILIVE CHAT - DM',
            'request_type'    => 'REQ_OFF',
            'start_date'      => '2026-11-04',
            'end_date'        => '2026-11-05',
            'dates_requested' => ['2026-11-04', '2026-11-05'],
            'total_days'      => 2,
            'alasan'          => 'Libur',
            'status'          => 'PENDING',
        ]);

        // Create an approved request
        CutiRequest::create([
            'nama'            => 'Dewi Sri',
            'layanan'         => 'CSO DIGILIVE CHAT - DM',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2026-11-11',
            'end_date'        => '2026-11-12',
            'dates_requested' => ['2026-11-11', '2026-11-12'],
            'dates_approved'  => ['2026-11-11', '2026-11-12'],
            'total_days'      => 2,
            'alasan'          => 'Cuti',
            'status'          => 'APPROVED_SESUAI',
        ]);

        // Test PENDING filter
        $resPending = $this->actingAs($user, 'sanctum')->getJson('/api/cuti/schedule-matrix?month=11&year=2026&status=PENDING');
        $resPending->assertStatus(200)
            ->assertJsonStructure([
                'month', 'year', 'month_name', 'dates', 'nakers', 'daily_summary', 'summary'
            ]);
        $dataPending = $resPending->json();
        $this->assertCount(1, $dataPending['nakers']);
        $this->assertEquals('L', $dataPending['nakers'][0]['days'][4]['type']);

        // Test APPROVED filter
        $resApp = $this->actingAs($user, 'sanctum')->getJson('/api/cuti/schedule-matrix?month=11&year=2026&status=APPROVED');
        $resApp->assertStatus(200);
        $dataApp = $resApp->json();
        $this->assertCount(1, $dataApp['nakers']);
        $this->assertEquals('CUTI', $dataApp['nakers'][0]['days'][11]['type']);

        // Test SEARCH for naker without any request (should show row with empty calendar days)
        CutiKuota::create([
            'nama'        => 'Krisna Yudha Pratama',
            'site'        => 'SMG',
            'layanan'     => 'NON CSO - TECHNICAL SUPPORT',
            'tahun'       => 2026,
            'hak_cuti'    => 12,
            'cuti_diambil'=> 0,
            'sisa_cuti'   => 12,
            'status_cuti' => 'SISA CUTI AMAN',
        ]);

        $resSearch = $this->actingAs($user, 'sanctum')->getJson('/api/cuti/schedule-matrix?month=11&year=2026&status=PENDING&only_requested=true&search=KRISNA');
        $resSearch->assertStatus(200);
        $dataSearch = $resSearch->json();
        $this->assertGreaterThanOrEqual(1, count($dataSearch['nakers']));
        $krisnaRow = collect($dataSearch['nakers'])->firstWhere('nama', 'Krisna Yudha Pratama');
        $this->assertNotNull($krisnaRow);
        $this->assertEquals(12, $krisnaRow['sisa_cuti']);
        $this->assertNull($krisnaRow['days'][1]); // Empty day
        $this->assertNull($krisnaRow['days'][15]); // Empty day
    }

    public function test_can_update_schedule_cell_directly_and_batch_approve_company(): void
    {
        $dc = User::factory()->create(['name' => 'DC Supervisor']);
        $dc->assignRole('DC');

        CutiKuota::create([
            'nama'        => 'Erica Pungki',
            'site'        => 'SMG',
            'layanan'     => 'CSO DIGILIVE CHAT - DM',
            'tahun'       => 2026,
            'hak_cuti'    => 12,
            'cuti_diambil'=> 0,
            'sisa_cuti'   => 12,
            'status_cuti' => 'SISA CUTI AMAN',
        ]);

        // 1. DC sets cell on date 2026-11-15 as FORECAST CUTI
        $setPayload = [
            'nama'            => 'Erica Pungki',
            'date'            => '2026-11-15',
            'action'          => 'SET',
            'request_type'    => 'CUTI_TAHUNAN',
            'schedule_status' => 'FORECAST',
            'notes'           => 'Cuti tahunan diatur DC',
        ];
        $setRes = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', $setPayload);
        $setRes->assertStatus(200);

        $req = CutiRequest::where('nama', 'Erica Pungki')->first();
        $this->assertNotNull($req);
        $this->assertEquals('APPROVED_SESUAI', $req->status);
        $this->assertFalse($req->company_approved);

        // 2. DC batches approve to Company (Actual)
        $batchRes = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/batch-approve-company', [
            'month' => 11,
            'year'  => 2026,
        ]);
        $batchRes->assertStatus(200);

        $req->refresh();
        $this->assertTrue($req->company_approved);

        // 3. Test matrix filter with ACTUAL
        $matrixActualRes = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/schedule-matrix?month=11&year=2026&status=ACTUAL');
        $matrixActualRes->assertStatus(200);
        $dataActual = $matrixActualRes->json();
        $this->assertCount(1, $dataActual['nakers']);
        $this->assertEquals('CUTI', $dataActual['nakers'][0]['days'][15]['type']);
        $this->assertTrue($dataActual['nakers'][0]['days'][15]['company_approved']);

        // 4. Test date range setting (multi-day easy use)
        $rangeRes = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'            => 'Erica Pungki',
            'date'            => '2026-11-20',
            'end_date'        => '2026-11-22',
            'action'          => 'SET',
            'request_type'    => 'REQ_OFF',
            'schedule_status' => 'FORECAST',
        ]);
        $rangeRes->assertStatus(200);

        $rangeReq = CutiRequest::where('nama', 'Erica Pungki')->whereDate('start_date', '2026-11-20')->first();
        $this->assertNotNull($rangeReq);
        $this->assertEquals(3, $rangeReq->total_days);
        $this->assertEquals(['2026-11-20', '2026-11-21', '2026-11-22'], $rangeReq->dates_approved);

        // 5. Test clear cell range
        $clearRes = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'     => 'Erica Pungki',
            'date'     => '2026-11-20',
            'end_date' => '2026-11-22',
            'action'   => 'CLEAR',
        ]);
        $clearRes->assertStatus(200);

        $this->assertNull(CutiRequest::where('nama', 'Erica Pungki')->whereDate('start_date', '2026-11-20')->first());

        // Clear initial record on 2026-11-15
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'   => 'Erica Pungki',
            'date'   => '2026-11-15',
            'action' => 'CLEAR',
        ])->assertStatus(200);

        // 6. Test setting cell with PENDING status and verifying matrix returns it in PENDING view
        $pendingRes = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'            => 'Erica Pungki',
            'date'            => '2026-11-03',
            'action'          => 'SET',
            'request_type'    => 'REQ_OFF',
            'schedule_status' => 'PENDING',
        ]);
        $pendingRes->assertStatus(200);

        $matrixPendingRes = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/schedule-matrix?month=11&year=2026&status=PENDING');
        $matrixPendingRes->assertStatus(200);
        $dataPendingAfter = $matrixPendingRes->json();
        $this->assertCount(1, $dataPendingAfter['nakers']);
        $this->assertEquals('L', $dataPendingAfter['nakers'][0]['days'][3]['type']);
        $this->assertEquals('PENDING', $dataPendingAfter['nakers'][0]['days'][3]['status']);

        // Clean up
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'   => 'Erica Pungki',
            'date'   => '2026-11-03',
            'action' => 'CLEAR',
        ])->assertStatus(200);

        // 7. Test Geser Tanggal (Shift Date): State tanggal awal otomatis dibersihkan dan dipindahkan ke tanggal baru
        $setInitialRes = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'            => 'Erica Pungki',
            'date'            => '2026-11-05',
            'action'          => 'SET',
            'request_type'    => 'CUTI_TAHUNAN',
            'schedule_status' => 'FORECAST',
        ]);
        $setInitialRes->assertStatus(200);

        // Pastikan tanggal 5 terisi
        $matrixBeforeRes = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/schedule-matrix?month=11&year=2026&status=FORECAST');
        $matrixBeforeRes->assertStatus(200);
        $dataBefore = $matrixBeforeRes->json();
        $this->assertEquals('CUTI', $dataBefore['nakers'][0]['days'][5]['type']);
        $this->assertNull($dataBefore['nakers'][0]['days'][13]);

        // Geser dari tanggal 5 ke tanggal 13
        $shiftRes = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'              => 'Erica Pungki',
            'date'              => '2026-11-13',
            'original_date'     => '2026-11-05',
            'action'            => 'SET',
            'request_type'      => 'CUTI_TAHUNAN',
            'schedule_status'   => 'FORECAST',
        ]);
        $shiftRes->assertStatus(200);
        $this->assertStringContainsString('berhasil digeser', $shiftRes->json('message'));

        // Verifikasi pada matriks: tanggal awal (5) OTOMATIS BERSIH (null), tanggal 13 terisi
        $matrixAfterRes = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/schedule-matrix?month=11&year=2026&status=FORECAST');
        $matrixAfterRes->assertStatus(200);
        $dataAfter = $matrixAfterRes->json();
        $this->assertNull($dataAfter['nakers'][0]['days'][5], 'State tanggal awal harus otomatis kosong saat digeser!');
        $this->assertEquals('CUTI', $dataAfter['nakers'][0]['days'][13]['type']);

        // Clean up
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'   => 'Erica Pungki',
            'date'   => '2026-11-13',
            'action' => 'CLEAR',
        ])->assertStatus(200);

        $this->assertEquals(0, CutiRequest::where('nama', 'Erica Pungki')->count());
    }

    public function test_all_naker_including_dc_have_12_day_quota_and_non_12_is_normalized(): void
    {
        $dc = User::factory()->create([
            'name'    => 'DC Naker Utama',
            'jabatan' => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL',
        ]);
        $dc->assignRole('DC');

        $ts = User::factory()->create([
            'name'    => 'TS Naker Satu',
            'jabatan' => 'NON CSO - TECHNICAL SUPPORT',
        ]);
        $ts->assignRole('TS');

        // Simulasikan kuota lama prorata (bukan 12) pada TS
        CutiKuota::create([
            'user_id'      => $ts->id,
            'nama'         => 'TS Naker Satu',
            'site'         => 'SMG',
            'layanan'      => 'NON CSO - TECHNICAL SUPPORT',
            'tahun'        => 2026,
            'hak_cuti'     => 5,
            'cuti_diambil' => 2,
            'sisa_cuti'    => 3,
            'status_cuti'  => 'SISA CUTI TERBATAS',
        ]);

        // Panggil rekap sebagai DC -> otomatis menormalkan hak_cuti menjadi 12 & memprovision kuota DC
        $rekapRes = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/rekap');
        $rekapRes->assertStatus(200);

        $dcKuota = CutiKuota::where('nama', 'DC Naker Utama')->where('tahun', 2026)->first();
        $this->assertNotNull($dcKuota);
        $this->assertEquals(12, $dcKuota->hak_cuti);
        $this->assertEquals(12, $dcKuota->sisa_cuti);

        $tsKuota = CutiKuota::where('nama', 'TS Naker Satu')->where('tahun', 2026)->first();
        $this->assertNotNull($tsKuota);
        $this->assertEquals(12, $tsKuota->hak_cuti);
        $this->assertEquals(10, $tsKuota->sisa_cuti);
        $this->assertEquals('SISA CUTI AMAN', $tsKuota->status_cuti);

        // Pastikan DC melihat saldo cuti pribadinya di my_kuota
        $this->assertEquals('DC Naker Utama', $rekapRes->json('my_kuota.nama'));
        $this->assertEquals(12, $rekapRes->json('my_kuota.hak_cuti'));
    }

    public function test_dc_is_both_naker_and_manager_with_no_double_deduction_and_reject_refund(): void
    {
        $dcManager = User::factory()->create([
            'name'    => 'DC Validator',
            'jabatan' => 'NON CSO - DESK CONTROL',
        ]);
        $dcManager->assignRole('DC');

        $dcNaker = User::factory()->create([
            'name'    => 'DC Pelaksana',
            'jabatan' => 'NON CSO - DESK CONTROL',
        ]);
        $dcNaker->assignRole('DC');

        $nextMonth = $this->nextSubmissionMonth();
        $targetYear = (int)$nextMonth->year;
        $d10 = $nextMonth->copy()->day(10)->format('Y-m-d');
        $d11 = $nextMonth->copy()->day(11)->format('Y-m-d');
        $d12 = $nextMonth->copy()->day(12)->format('Y-m-d');

        // DC Pelaksana mengajukan cuti tahunan 2 hari untuk dirinya sendiri
        $reqRes = $this->actingAs($dcNaker, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'DC Pelaksana',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => $d10,
            'end_date'     => $d11,
            'total_days'   => 2,
            'alasan'       => 'Acara keluarga DC',
        ]);
        $reqRes->assertStatus(201);
        $reqId = $reqRes->json('data.id');

        // DC Validator menyetujui sesuai -> terpotong tepat 2 hari (12 -> 10)
        $this->actingAs($dcManager, 'sanctum')->postJson("/api/cuti/requests/{$reqId}/approve", [
            'action' => 'APPROVE_SESUAI',
        ])->assertStatus(200);

        $kuotaAfterApprove = CutiKuota::where('nama', 'DC Pelaksana')->where('tahun', $targetYear)->first();
        $this->assertEquals(2, $kuotaAfterApprove->cuti_diambil);
        $this->assertEquals(10, $kuotaAfterApprove->sisa_cuti);

        // Ulangi APPROVE_SESUAI lagi (Ubah/Re-approve) -> tidak boleh double-deduct!
        $this->actingAs($dcManager, 'sanctum')->postJson("/api/cuti/requests/{$reqId}/approve", [
            'action' => 'APPROVE_SESUAI',
        ])->assertStatus(200);

        $kuotaAfterReapprove = CutiKuota::where('nama', 'DC Pelaksana')->where('tahun', $targetYear)->first();
        $this->assertEquals(2, $kuotaAfterReapprove->cuti_diambil);
        $this->assertEquals(10, $kuotaAfterReapprove->sisa_cuti);

        // APPROVE_SWITCH menambah 1 hari menjadi 3 hari -> sisa harus 9 (bukan 10 - 3 = 7)
        $this->actingAs($dcManager, 'sanctum')->postJson("/api/cuti/requests/{$reqId}/approve", [
            'action'         => 'APPROVE_SWITCH',
            'dates_approved' => [$d10, $d11, $d12],
            'switch_notes'   => 'Geser dan tambah 1 hari',
        ])->assertStatus(200);

        $kuotaAfterSwitch = CutiKuota::where('nama', 'DC Pelaksana')->where('tahun', $targetYear)->first();
        $this->assertEquals(3, $kuotaAfterSwitch->cuti_diambil);
        $this->assertEquals(9, $kuotaAfterSwitch->sisa_cuti);

        // REJECT setelah approved -> kuota harus kembali penuh (cuti_diambil = 0, sisa_cuti = 12)
        $this->actingAs($dcManager, 'sanctum')->postJson("/api/cuti/requests/{$reqId}/approve", [
            'action'       => 'REJECT',
            'switch_notes' => 'Dibatalkan oleh DC',
        ])->assertStatus(200);

        $kuotaAfterReject = CutiKuota::where('nama', 'DC Pelaksana')->where('tahun', $targetYear)->first();
        $this->assertEquals(0, $kuotaAfterReject->cuti_diambil);
        $this->assertEquals(12, $kuotaAfterReject->sisa_cuti);
    }

    public function test_non_dc_roles_cannot_manage_cuti_or_submit_for_others_or_exceed_12_days(): void
    {
        $ts = User::factory()->create([
            'name'    => 'TS Member',
            'jabatan' => 'NON CSO - TECHNICAL SUPPORT',
        ]);
        $ts->assignRole('TS');

        $agent = User::factory()->create([
            'name'    => 'Agent Member',
            'jabatan' => 'CSO INBOUND',
        ]);
        $agent->assignRole('Agent');

        $nextMonth = $this->nextSubmissionMonth();
        $d01 = $nextMonth->copy()->day(1)->format('Y-m-d');
        $d05 = $nextMonth->copy()->day(5)->format('Y-m-d');
        $d08 = $nextMonth->copy()->day(8)->format('Y-m-d');
        $d09 = $nextMonth->copy()->day(9)->format('Y-m-d');
        $d12 = $nextMonth->copy()->day(12)->format('Y-m-d');
        $d15 = $nextMonth->copy()->day(15)->format('Y-m-d');

        // Agent tidak bisa mengajukan cuti atas nama TS
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'TS Member',
            'request_type' => 'REQ_OFF',
            'start_date'   => $d05,
            'end_date'     => $d05,
            'total_days'   => 1,
            'alasan'       => 'Coba ajukan nama orang lain',
        ])->assertStatus(403);

        // Agent mengajukan cuti > 12 hari ditolak (422)
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Member',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => $d01,
            'end_date'     => $d15,
            'total_days'   => 15,
            'alasan'       => 'Melebihi hak cuti 12 hari',
        ])->assertStatus(422);

        // Agent mengajukan 2 hari untuk dirinya sendiri berhasil
        $ownReq = $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Member',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => $d08,
            'end_date'     => $d09,
            'total_days'   => 2,
            'alasan'       => 'Cuti pribadi agent',
        ]);
        $ownReq->assertStatus(201);
        $reqId = $ownReq->json('data.id');

        // TS tidak boleh mengelola cuti (approve, CTD, cell edit, batch actual) -> semuanya 403
        $this->actingAs($ts, 'sanctum')->postJson("/api/cuti/requests/{$reqId}/approve", [
            'action' => 'APPROVE_SESUAI',
        ])->assertStatus(403);

        $this->actingAs($ts, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'Agent Member',
            'tanggal' => $d12,
            'alasan'  => 'CTD tidak sah dari TS',
        ])->assertStatus(403);

        $this->actingAs($ts, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'            => 'Agent Member',
            'date'            => $d12,
            'action'          => 'SET',
            'request_type'    => 'REQ_OFF',
            'schedule_status' => 'FORECAST',
        ])->assertStatus(403);

        $this->actingAs($ts, 'sanctum')->postJson('/api/cuti/batch-approve-company', [
            'month' => (int)$nextMonth->month,
            'year'  => (int)$nextMonth->year,
        ])->assertStatus(403);

        // TS listRequests tidak boleh melihat pengajuan Agent lain
        $tsListRes = $this->actingAs($ts, 'sanctum')->getJson('/api/cuti/requests');
        $tsListRes->assertStatus(200);
        $this->assertEquals(0, $tsListRes->json('total'));

        // Rekap TS hanya menampilkan data dirinya (12 hari)
        $tsRekapRes = $this->actingAs($ts, 'sanctum')->getJson('/api/cuti/rekap');
        $tsRekapRes->assertStatus(200);
        $this->assertCount(1, $tsRekapRes->json('data'));
        $this->assertEquals('TS Member', $tsRekapRes->json('data.0.nama'));
        $this->assertEquals(12, $tsRekapRes->json('data.0.hak_cuti'));
    }

    public function test_minimal_1_year_tenure_rule_blocks_cuti_below_1_year_and_grants_quota_at_1_year(): void
    {
        $dc = User::factory()->create([
            'name'      => 'DC Koordinator',
            'jabatan'   => 'NON CSO - DESK CONTROL',
            'join_date' => now()->subYears(2)->format('Y-m-d'),
        ]);
        $dc->assignRole('DC');

        $junior = User::factory()->create([
            'name'      => 'Agent Junior',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => now()->subMonthsNoOverflow(5)->format('Y-m-d'),
        ]);
        $junior->assignRole('Agent');

        $senior = User::factory()->create([
            'name'      => 'Agent Senior',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => now()->subMonthsNoOverflow(14)->format('Y-m-d'),
        ]);
        $senior->assignRole('Agent');

        $rekap = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/rekap?per_page=50');
        $rekap->assertStatus(200);

        $rows = collect($rekap->json('data'))->keyBy('nama');
        $this->assertEquals(0, $rows['Agent Junior']['hak_cuti']);
        $this->assertEquals(0, $rows['Agent Junior']['sisa_cuti']);
        $this->assertFalse($rows['Agent Junior']['eligible_cuti']);

        $this->assertEquals(12, $rows['Agent Senior']['hak_cuti']);
        $this->assertEquals(12, $rows['Agent Senior']['sisa_cuti']);
        $this->assertTrue($rows['Agent Senior']['eligible_cuti']);

        $this->assertEquals(12, $rows['DC Koordinator']['hak_cuti']);
        $this->assertTrue($rows['DC Koordinator']['eligible_cuti']);

        $nextMonth = $this->nextSubmissionMonth();
        $d15 = $nextMonth->copy()->day(15)->format('Y-m-d');
        $d16 = $nextMonth->copy()->day(16)->format('Y-m-d');
        $d18 = $nextMonth->copy()->day(18)->format('Y-m-d');

        // Agent Junior (< 1 tahun) tidak dapat mengajukan Cuti Tahunan
        $this->actingAs($junior, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Junior',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => $d15,
            'end_date'     => $d15,
            'total_days'   => 1,
            'alasan'       => 'Coba cuti sebelum 1 tahun',
        ])->assertStatus(422);

        // CTD & updateScheduleCell CUTI_TAHUNAN untuk naker < 1 tahun juga ditolak
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'Agent Junior',
            'tanggal' => $d15,
            'alasan'  => 'Coba CTD < 1 tahun',
        ])->assertStatus(422);

        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'            => 'Agent Junior',
            'date'            => $d15,
            'action'          => 'SET',
            'request_type'    => 'CUTI_TAHUNAN',
            'schedule_status' => 'FORECAST',
        ])->assertStatus(422);

        // Request OFF default masih diizinkan untuk naker < 1 tahun
        $this->actingAs($junior, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Junior',
            'request_type' => 'REQ_OFF',
            'start_date'   => $d16,
            'end_date'     => $d16,
            'total_days'   => 1,
            'alasan'       => 'Libur mingguan',
        ])->assertStatus(201);

        // Agent Senior (>= 1 tahun) tetap bisa mengajukan Cuti Tahunan
        $this->actingAs($senior, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Senior',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => $d18,
            'end_date'     => $d18,
            'total_days'   => 1,
            'alasan'       => 'Cuti senior >= 1 tahun',
        ])->assertStatus(201);
    }

    public function test_dc_can_update_kuota_settings_and_naker_tmt_while_non_dc_is_forbidden(): void
    {
        $dc = User::factory()->create([
            'name'    => 'DC Admin Rule',
            'jabatan' => 'NON CSO - DESK CONTROL',
        ]);
        $dc->assignRole('DC');

        $ts = User::factory()->create([
            'name'      => 'TS Eight Months',
            'jabatan'   => 'NON CSO - TECHNICAL SUPPORT',
            'join_date' => now()->subMonthsNoOverflow(8)->format('Y-m-d'),
        ]);
        $ts->assignRole('TS');

        $noTmt = User::factory()->create([
            'name'      => 'Agent Without TMT',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => null,
        ]);
        $noTmt->assignRole('Agent');

        // Agent / TS boleh membaca settings, tapi ditolak (403) jika mengubah settings atau TMT
        $this->actingAs($ts, 'sanctum')->getJson('/api/cuti/settings')->assertStatus(200);
        $this->actingAs($ts, 'sanctum')->postJson('/api/cuti/settings', [
            'annual_quota'               => 15,
            'min_tenure_enabled'         => true,
            'min_tenure_months'          => 6,
            'null_join_date_eligible'    => true,
            'allow_req_off_below_tenure' => true,
        ])->assertStatus(403);
        $this->actingAs($noTmt, 'sanctum')->postJson('/api/cuti/naker-tenure', [
            'nama'      => 'Agent Without TMT',
            'join_date' => now()->subYears(2)->format('Y-m-d'),
        ])->assertStatus(403);

        // DC mengubah kuota = 14 hari, minimal = 6 bulan, null_join_date_eligible = false, blokir req off < tenure
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/settings', [
            'annual_quota'               => 14,
            'min_tenure_enabled'         => true,
            'min_tenure_months'          => 6,
            'null_join_date_eligible'    => false,
            'allow_req_off_below_tenure' => false,
        ])->assertStatus(200);

        $this->assertDatabaseHas('cuti_kuotas', [
            'nama'     => 'TS Eight Months',
            'hak_cuti' => 14,
            'sisa_cuti'=> 14,
        ]);

        // Karena null_join_date_eligible = false, naker tanpa TMT sementara mendapat hak 0 & tidak bisa REQ_OFF
        $this->assertDatabaseHas('cuti_kuotas', [
            'nama'     => 'Agent Without TMT',
            'hak_cuti' => 0,
            'sisa_cuti'=> 0,
        ]);

        $nextD20 = $this->nextSubmissionMonth()->copy()->day(20)->format('Y-m-d');
        $this->actingAs($noTmt, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Without TMT',
            'request_type' => 'REQ_OFF',
            'start_date'   => $nextD20,
            'end_date'     => $nextD20,
            'total_days'   => 1,
            'alasan'       => 'Coba req off terkunci',
        ])->assertStatus(422);

        // DC mengisi TMT Agent Without TMT menjadi 2 tahun lalu -> otomatis mendapat 14 hari kuota
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/naker-tenure', [
            'nama'      => 'Agent Without TMT',
            'join_date' => now()->subYears(2)->format('Y-m-d'),
        ])->assertStatus(200);

        $this->assertDatabaseHas('cuti_kuotas', [
            'nama'     => 'Agent Without TMT',
            'hak_cuti' => 14,
            'sisa_cuti'=> 14,
        ]);
    }

    public function test_dc_can_mark_below_1_year_directly_and_customize_other_naker_quotas(): void
    {
        $dc = User::factory()->create([
            'name'    => 'DC Control',
            'jabatan' => 'NON CSO - DESK CONTROL',
        ]);
        $dc->assignRole('DC');

        $newHire = User::factory()->create([
            'name'    => 'Naker Baru Tanpa TMT',
            'jabatan' => 'CSO INBOUND',
        ]);
        $newHire->assignRole('Agent');

        $other = User::factory()->create([
            'name'    => 'Naker Penyesuaian Khusus',
            'jabatan' => 'CSO INBOUND',
        ]);
        $other->assignRole('Agent');

        // 1. DC tandai Naker Baru sebagai Belum 1 Tahun (1 klik, tanpa isi tanggal masuk)
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/naker-tenure', [
            'nama'                => 'Naker Baru Tanpa TMT',
            'is_below_min_tenure' => true,
        ])->assertStatus(200);

        $settingsRes = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/settings');
        $settingsRes->assertStatus(200);
        $spotlightNames = collect($settingsRes->json('ineligible_nakers'))->pluck('nama')->all();
        $this->assertContains('Naker Baru Tanpa TMT', $spotlightNames);
        $this->assertEquals(1, $settingsRes->json('summary.ineligible_count'));

        // Naker yang ditandai belum 1 tahun tidak bisa mengajukan cuti tahunan
        $nextD22 = $this->nextSubmissionMonth()->copy()->day(22)->format('Y-m-d');
        $this->actingAs($newHire, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Naker Baru Tanpa TMT',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => $nextD22,
            'end_date'     => $nextD22,
            'total_days'   => 1,
            'alasan'       => 'Coba cuti saat ditandai < 1 tahun',
        ])->assertStatus(422);

        // 2. DC sesuaikan jatah kuota Naker lain menjadi 6 hari (penyesuaian khusus)
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/naker-tenure', [
            'nama'            => 'Naker Penyesuaian Khusus',
            'custom_hak_cuti' => 6,
        ])->assertStatus(200);

        $this->assertDatabaseHas('cuti_kuotas', [
            'nama'            => 'Naker Penyesuaian Khusus',
            'hak_cuti'        => 6,
            'sisa_cuti'       => 6,
            'custom_hak_cuti' => 6,
        ]);

        // Ubah jatah standar global -> 14 hari: Naker khusus tetap 6, DC jadi 14, Naker Baru tetap 0
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/settings', [
            'annual_quota'      => 14,
            'min_tenure_months' => 12,
        ])->assertStatus(200);

        $this->assertDatabaseHas('cuti_kuotas', ['nama' => 'DC Control', 'hak_cuti' => 14]);
        $this->assertDatabaseHas('cuti_kuotas', ['nama' => 'Naker Penyesuaian Khusus', 'hak_cuti' => 6]);
        $this->assertDatabaseHas('cuti_kuotas', ['nama' => 'Naker Baru Tanpa TMT', 'hak_cuti' => 0]);

        // 3. Kembalikan Naker Baru ke >= 1 Tahun & Naker Khusus ke Standar -> keduanya jadi 14 hari
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/naker-tenure', [
            'nama'                => 'Naker Baru Tanpa TMT',
            'is_below_min_tenure' => false,
        ])->assertStatus(200);

        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/naker-tenure', [
            'nama'              => 'Naker Penyesuaian Khusus',
            'reset_to_standard' => true,
        ])->assertStatus(200);

        $this->assertDatabaseHas('cuti_kuotas', ['nama' => 'Naker Baru Tanpa TMT', 'hak_cuti' => 14]);
        $this->assertDatabaseHas('cuti_kuotas', ['nama' => 'Naker Penyesuaian Khusus', 'hak_cuti' => 14]);
    }

    public function test_date_clash_duplicate_ctd_and_settings_privacy_are_enforced(): void
    {
        $dc = User::factory()->create([
            'name'    => 'DC Verifier',
            'jabatan' => 'NON CSO - DESK CONTROL',
        ]);
        $dc->assignRole('DC');

        $agent = User::factory()->create([
            'name'    => 'Agent Overlap',
            'jabatan' => 'CSO INBOUND',
        ]);
        $agent->assignRole('Agent');

        $nextMonth = $this->nextSubmissionMonth();
        $d23 = $nextMonth->copy()->day(23)->format('Y-m-d');
        $d24 = $nextMonth->copy()->day(24)->format('Y-m-d');
        $d25 = $nextMonth->copy()->day(25)->format('Y-m-d');
        $d28 = $nextMonth->copy()->day(28)->format('Y-m-d');

        // 1. Agent tidak bisa mengirim request_type CTD lewat endpoint pengajuan umum
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Overlap',
            'request_type' => 'CTD',
            'start_date'   => $d23,
            'end_date'     => $d23,
            'total_days'   => 1,
            'alasan'       => 'Bypass CTD',
        ])->assertStatus(422);

        // 2. Pengajuan pertama berhasil (tgl 23-24 bulan depan)
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Overlap',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => $d23,
            'end_date'     => $d24,
            'total_days'   => 2,
            'alasan'       => 'Cuti natal',
        ])->assertStatus(201);

        // Pengajuan kedua bentrok di tanggal 24 ditolak (422)
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Overlap',
            'request_type' => 'REQ_OFF',
            'start_date'   => $d24,
            'end_date'     => $d25,
            'total_days'   => 2,
            'alasan'       => 'Bentrok tanggal 24',
        ])->assertStatus(422);

        // 3. Pencatatan CTD ganda di tanggal yang sama oleh DC ditolak agar kuota tidak double-deduct
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'Agent Overlap',
            'tanggal' => $d28,
            'alasan'  => 'Sakit',
        ])->assertStatus(201);

        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'Agent Overlap',
            'tanggal' => $d28,
            'alasan'  => 'Dobel klik submit',
        ])->assertStatus(422);

        $this->assertDatabaseHas('cuti_kuotas', [
            'nama'         => 'Agent Overlap',
            'tahun'        => (int)$nextMonth->year,
            'cuti_diambil' => 1,
            'total_ctd'    => 1,
        ]);

        // 4. Non-DC memanggil GET /api/cuti/settings hanya menerima rules umum (tanpa daftar naker)
        $agentSettings = $this->actingAs($agent, 'sanctum')->getJson('/api/cuti/settings');
        $agentSettings->assertStatus(200)
            ->assertJsonStructure(['rules'])
            ->assertJsonMissingPath('ineligible_nakers')
            ->assertJsonMissingPath('summary');
    }

    public function test_naker_profile_sip_finger_team_leader_and_ctd_in_schedule_matrix(): void
    {
        $dc = User::factory()->create([
            'name'    => 'DC Coordinator',
            'email'   => 'dc.coord@ts.internal',
            'jabatan' => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL',
        ]);
        $dc->assignRole('DC');

        $agent1 = User::factory()->create([
            'name'    => 'Dewi Sri Septiani',
            'email'   => 'dewi.kurniawati@ts.internal',
            'gender'  => 'WANITA',
            'jabatan' => 'CSO DIGILIVE CHAT - DM',
        ]);
        $agent1->assignRole('Agent');

        $agent2 = User::factory()->create([
            'name'    => 'Berdika Madu',
            'email'   => 'berdika.cahyadaru@ts.internal',
            'gender'  => 'PRIA',
            'jabatan' => 'CSO DIGILIVE CHAT - DM',
        ]);
        $agent2->assignRole('Agent');

        // 1. Non-DC cannot update naker profile
        $this->actingAs($agent1, 'sanctum')->postJson('/api/cuti/naker-profile', [
            'nama'      => 'Dewi Sri Septiani',
            'finger_id' => '1234',
        ])->assertStatus(403);

        // 2. DC updates single profile (finger_id + team_leader)
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/naker-profile', [
            'nama'        => 'Dewi Sri Septiani',
            'finger_id'   => '1234',
            'team_leader' => 'ANGGI SUHARTINI SIREGAR',
        ])->assertStatus(200);

        $this->assertDatabaseHas('users', [
            'id'          => $agent1->id,
            'finger_id'   => '1234',
            'team_leader' => 'ANGGI SUHARTINI SIREGAR',
        ]);

        // 3. DC bulk-assigns Team Leader to layanan (updates both Dewi & Berdika)
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/naker-profile', [
            'bulk_layanan' => 'CSO DIGILIVE CHAT - DM',
            'team_leader'  => 'AGUNG FAUZI BACHTIAR',
        ])->assertStatus(200)->assertJson(['affected_count' => 2]);

        // 4. Record CTD for Dewi and REQ_OFF for Berdika
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'Dewi Sri Septiani',
            'tanggal' => '2026-11-10',
            'alasan'  => 'Sakit mendadak',
        ])->assertStatus(201);

        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'            => 'Berdika Madu',
            'date'            => '2026-11-10',
            'action'          => 'SET',
            'request_type'    => 'REQ_OFF',
            'schedule_status' => 'FORECAST',
        ])->assertStatus(200);

        // 5. Verify schedule-matrix returns real username_sip, finger_id, team_leader, CTD separation, on_duty, and full requests[]
        $matrix = $this->actingAs($dc, 'sanctum')
            ->getJson('/api/cuti/schedule-matrix?month=11&year=2026&status=FORECAST&layanan=' . urlencode('CSO DIGILIVE CHAT - DM'));
        $matrix->assertStatus(200);

        $rows = collect($matrix->json('nakers'))->keyBy('nama');
        $dewi = $rows['Dewi Sri Septiani'];
        $berdika = $rows['Berdika Madu'];

        $this->assertEquals('dewi.kurniawati', $dewi['username_sip']);
        $this->assertEquals('1234', $dewi['finger_id']);
        $this->assertEquals('CSO', $dewi['level']);
        $this->assertEquals('AGUNG FAUZI BACHTIAR', $dewi['team_leader']);
        $this->assertEquals('CTD', $dewi['days'][10]['type']);
        $this->assertEquals(1, $dewi['total_ctd']);
        $this->assertEquals(0, $dewi['total_cuti']);
        $this->assertNotEmpty($dewi['requests'][0]['start_date']);
        $this->assertEquals('Dewi Sri Septiani', $dewi['requests'][0]['nama']);

        $this->assertEquals('berdika.cahyadaru', $berdika['username_sip']);
        $this->assertEquals('L', $berdika['days'][10]['type']);
        $this->assertEquals(1, $berdika['total_l']);

        $day10 = $matrix->json('daily_summary.10');
        $this->assertEquals(1, $day10['total_l']);
        $this->assertEquals(0, $day10['total_cuti']);
        $this->assertEquals(1, $day10['total_ctd']);
        $this->assertEquals(2, $day10['total_all']);
        $this->assertEquals(0, $day10['on_duty']);
    }

    public function test_naker_submission_schedule_enforces_next_month_wib_and_december_year_rollover(): void
    {
        // Hari ini 8 Desember 2026 WIB -> pengajuan naker wajib untuk Januari 2027
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create([
            'name'    => 'DC Planner',
            'jabatan' => 'NON CSO - DESK CONTROL',
        ]);
        $dc->assignRole('DC');

        $agent = User::factory()->create([
            'name'    => 'Naker Lintas Tahun',
            'jabatan' => 'CSO INBOUND',
        ]);
        $agent->assignRole('Agent');

        // Kuota 2026 Naker sudah habis (0 hari sisa), namun kuota 2027 masih baru
        CutiKuota::create([
            'user_id'             => $agent->id,
            'nama'                => 'Naker Lintas Tahun',
            'site'                => 'SMG',
            'layanan'             => 'CSO INBOUND',
            'tahun'               => 2026,
            'hak_cuti'            => 12,
            'cuti_diambil'        => 12,
            'sisa_cuti'           => 0,
            'status_cuti'         => 'CUTI HABIS',
            'monthly_usage'       => ['DES' => 12],
            'kehadiran_pct'       => 100.00,
            'ketepatan_hadir_pct' => 100.00,
            'total_late_minutes'  => 0,
        ]);

        // Rekap melaporkan submission_period aktif: Januari 2027
        $rekapRes = $this->actingAs($agent, 'sanctum')->getJson('/api/cuti/rekap');
        $rekapRes->assertStatus(200)
            ->assertJsonPath('submission_period.year', 2027)
            ->assertJsonPath('submission_period.month', 1)
            ->assertJsonPath('submission_period.start_date', '2027-01-01')
            ->assertJsonPath('submission_period.end_date', '2027-01-31')
            ->assertJsonPath('submission_period.label', 'Januari 2027');

        // 1. Pengajuan bulan berjalan (Desember 2026), bulan lalu (Nov 2026), 2 bulan lagi (Feb 2027), dan lintas bulan ditolak 422
        foreach ([
            ['2026-12-20', '2026-12-20', 1, 'Bulan ini'],
            ['2026-11-15', '2026-11-15', 1, 'Bulan lalu'],
            ['2027-02-05', '2027-02-05', 1, 'Dua bulan ke depan'],
            ['2026-12-31', '2027-01-02', 3, 'Lintas Des 2026 - Jan 2027'],
        ] as [$start, $end, $days, $reason]) {
            $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
                'nama'         => 'Naker Lintas Tahun',
                'request_type' => 'REQ_OFF',
                'start_date'   => $start,
                'end_date'     => $end,
                'total_days'   => $days,
                'alasan'       => $reason,
            ])->assertStatus(422);
        }

        // 2. Pengajuan CUTI_TAHUNAN di Januari 2027 berhasil (memakai kuota 2027, bukan 2026 yang sisa 0)
        $validRes = $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Naker Lintas Tahun',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => '2027-01-10',
            'end_date'     => '2027-01-11',
            'total_days'   => 2,
            'alasan'       => 'Cuti Januari 2027',
        ]);
        $validRes->assertStatus(201);
        $reqId = $validRes->json('data.id');

        // Approval DC hanya memotong kuota tahun 2027, sedangkan 2026 tetap cuti_diambil=12, sisa_cuti=0
        $this->actingAs($dc, 'sanctum')->postJson("/api/cuti/requests/{$reqId}/approve", [
            'action' => 'APPROVE_SESUAI',
        ])->assertStatus(200);

        $kuota2026 = CutiKuota::where('nama', 'Naker Lintas Tahun')->where('tahun', 2026)->first();
        $kuota2027 = CutiKuota::where('nama', 'Naker Lintas Tahun')->where('tahun', 2027)->first();
        $this->assertNotNull($kuota2027);
        $this->assertEquals(12, $kuota2026->cuti_diambil);
        $this->assertEquals(0, $kuota2026->sisa_cuti);
        $this->assertEquals(2, $kuota2027->cuti_diambil);
        $this->assertEquals(10, $kuota2027->sisa_cuti);
        $this->assertEquals(2, $kuota2027->monthly_usage['JAN'] ?? 0);

        // 3. Tool langsung DC (Matriks sel & CTD) tetap diizinkan pada bulan berjalan (Desember 2026)
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'            => 'Naker Lintas Tahun',
            'date'            => '2026-12-20',
            'action'          => 'SET',
            'request_type'    => 'REQ_OFF',
            'schedule_status' => 'FORECAST',
        ])->assertStatus(200);

        $otherAgent = User::factory()->create(['name' => 'Naker CTD Des', 'jabatan' => 'CSO INBOUND']);
        $otherAgent->assignRole('Agent');
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'Naker CTD Des',
            'tanggal' => '2026-12-22',
            'alasan'  => 'CTD bulan berjalan tetap bisa dicatat DC',
        ])->assertStatus(201);
    }

    public function test_submission_period_handles_month_end_31st_and_wib_timezone_boundary(): void
    {
        $agent = User::factory()->create(['name' => 'Boundary Checker', 'jabatan' => 'CSO INBOUND']);
        $agent->assignRole('Agent');

        // 1. Tanggal 31 Januari 2026 22:00 WIB -> bulan depan HARUS Februari 2026 (bukan Maret karena 31+1 bulan)
        Carbon::setTestNow(Carbon::create(2026, 1, 31, 22, 0, 0, 'Asia/Jakarta'));
        $resEndJan = $this->actingAs($agent, 'sanctum')->getJson('/api/cuti/rekap');
        $resEndJan->assertStatus(200)
            ->assertJsonPath('submission_period.year', 2026)
            ->assertJsonPath('submission_period.month', 2)
            ->assertJsonPath('submission_period.start_date', '2026-02-01')
            ->assertJsonPath('submission_period.end_date', '2026-02-28');

        // 2. 31 Januari 2026 18:00 UTC = 1 Februari 2026 01:00 WIB -> sudah masuk Februari di WIB, maka bulan depan = Maret 2026
        Carbon::setTestNow(Carbon::create(2026, 1, 31, 18, 0, 0, 'UTC'));
        $resWibMidnight = $this->actingAs($agent, 'sanctum')->getJson('/api/cuti/rekap');
        $resWibMidnight->assertStatus(200)
            ->assertJsonPath('submission_period.year', 2026)
            ->assertJsonPath('submission_period.month', 3)
            ->assertJsonPath('submission_period.start_date', '2026-03-01')
            ->assertJsonPath('submission_period.end_date', '2026-03-31');
    }
}
