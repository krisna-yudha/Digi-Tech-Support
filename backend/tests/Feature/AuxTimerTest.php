<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuxTimerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleSeeder::class);
    }

    public function test_agent_can_setup_multi_timer_and_save_daily_aux_logs_isolated_per_user(): void
    {
        $agent1 = User::factory()->create();
        $agent1->assignRole('Agent');

        $agent2 = User::factory()->create();
        $agent2->assignRole('Agent');

        Sanctum::actingAs($agent1);

        // 1. Default setup buckets
        $init = $this->getJson('/api/aux-timer');
        $init->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(4, 'buckets')
            ->assertJsonPath('buckets.0.label', 'Makan Section 1')
            ->assertJsonPath('buckets.0.quotaMinutes', 45)
            ->assertJsonPath('buckets.1.label', 'Makan Section 2')
            ->assertJsonPath('buckets.1.quotaMinutes', 30)
            ->assertJsonPath('buckets.2.label', 'Toilet')
            ->assertJsonPath('buckets.2.quotaMinutes', 30)
            ->assertJsonPath('buckets.3.label', 'Etc')
            ->assertJsonPath('buckets.3.quotaMinutes', 17);

        // 2. Customize setup (toggle Makan Section 2 off, add custom bucket) + save multi-timer state
        $buckets = $init->json('buckets');
        $buckets[1]['enabled'] = false;
        $buckets[0]['loggedUsedSeconds'] = 900; // 15 min used on Makan Section 1
        $buckets[2]['status'] = 'running';
        $buckets[2]['startTimestamp'] = now()->getTimestampMs();
        $buckets[] = [
            'key' => 'sholat_custom',
            'label' => 'Sholat',
            'shortLabel' => 'Sholat',
            'desc' => 'Custom AUX',
            'quotaMinutes' => 15,
            'enabled' => true,
            'isDefault' => false,
            'status' => 'idle',
            'loggedUsedSeconds' => 0,
        ];

        $sync = $this->putJson('/api/aux-timer/state', [
            'buckets' => $buckets,
            'sound_enabled' => true,
        ]);
        $sync->assertStatus(200)
            ->assertJsonCount(5, 'buckets')
            ->assertJsonPath('buckets.0.loggedUsedSeconds', 900)
            ->assertJsonPath('buckets.1.enabled', false)
            ->assertJsonPath('buckets.4.label', 'Sholat');

        // 3. Store daily AUX session log (idempotent on client_log_id)
        $logPayload = [
            'client_log_id' => 'aux_log_101',
            'bucket_key' => 'makan_1',
            'label' => 'Makan Section 1',
            'quota_minutes' => 45,
            'used_seconds' => 900,
            'remaining_seconds' => 1800,
            'was_overtime' => false,
            'started_at_wib' => '12:00',
            'ended_at_wib' => '12:15',
            'buckets' => $buckets,
        ];

        $logRes = $this->postJson('/api/aux-timer/logs', $logPayload);
        $logRes->assertStatus(201)
            ->assertJsonPath('log.id', 'aux_log_101')
            ->assertJsonPath('log.actualSeconds', 900)
            ->assertJsonPath('log.remainingSeconds', 1800);

        $dupRes = $this->postJson('/api/aux-timer/logs', $logPayload);
        $dupRes->assertStatus(200)->assertJsonPath('duplicate', true);

        // 4. Tomorrow inherits setup (Makan S2 disabled, Sholat present) with zeroed daily usage
        $tomorrowKey = Carbon::now('Asia/Jakarta')->addDay()->format('Y-m-d');
        $nextDay = $this->getJson("/api/aux-timer?date={$tomorrowKey}");
        $nextDay->assertStatus(200)
            ->assertJsonCount(5, 'buckets')
            ->assertJsonPath('buckets.0.loggedUsedSeconds', 0)
            ->assertJsonPath('buckets.1.enabled', false)
            ->assertJsonPath('buckets.4.label', 'Sholat')
            ->assertJsonCount(0, 'logs');

        // 5. Agent 2 isolation check
        Sanctum::actingAs($agent2);
        $otherInit = $this->getJson('/api/aux-timer');
        $otherInit->assertStatus(200)
            ->assertJsonCount(4, 'buckets')
            ->assertJsonCount(0, 'logs');

        // Attempt delete Agent 1's log as Agent 2 returns deleted: false
        $this->deleteJson('/api/aux-timer/logs/aux_log_101')
            ->assertStatus(200)
            ->assertJsonPath('deleted', false);

        // 6. Agent 1 can delete log and clear day
        Sanctum::actingAs($agent1);
        $this->deleteJson('/api/aux-timer/logs/aux_log_101')
            ->assertStatus(200)
            ->assertJsonPath('deleted', true);

        $this->postJson('/api/aux-timer/logs/clear')
            ->assertStatus(200);
        $this->getJson('/api/aux-timer')
            ->assertJsonPath('buckets.0.loggedUsedSeconds', 0)
            ->assertJsonCount(0, 'logs');
    }
}
