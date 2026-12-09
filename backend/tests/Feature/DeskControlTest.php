<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DeskControlTest extends TestCase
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

    public function test_dc_role_can_access_dc_overview(): void
    {
        $dcUser = User::factory()->create([
            'name' => 'DC Operator Test',
            'email' => 'dc.operator@ts.internal',
            'jabatan' => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL',
        ]);
        $dcUser->assignRole('DC');

        $response = $this->actingAs($dcUser, 'sanctum')->getJson('/api/dc/overview');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'summary' => [
                    'total_naker',
                    'total_dc',
                    'total_ts',
                    'total_agent',
                    'active_incidents_count',
                    'affected_agents_count',
                    'server_time',
                ],
                'dc_roster',
                'layanan_breakdown',
                'active_incidents',
                'affected_agents',
            ]);
    }

    public function test_import_agents_assigns_dc_role(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('Admin');

        $payload = [
            'users' => [
                [
                    'name' => 'Testing Desk Control Naker',
                    'email' => 'test.dc@ts.internal',
                    'gender' => 'PRIA',
                    'jabatan' => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL',
                    'role' => 'DC',
                    'password' => '12345',
                ]
            ]
        ];

        $response = $this->actingAs($admin, 'sanctum')->postJson('/api/users/import', $payload);

        $response->assertStatus(200);

        $created = User::where('email', 'test.dc@ts.internal')->first();
        $this->assertNotNull($created);
        $this->assertTrue($created->hasRole('DC'));

        $this->assertDatabaseHas('cuti_kuotas', [
            'user_id'  => $created->id,
            'nama'     => 'Testing Desk Control Naker',
            'hak_cuti' => 12,
            'sisa_cuti'=> 12,
        ]);
    }

    public function test_creating_naker_users_provisions_12_day_cuti_kuota(): void
    {
        $admin = User::factory()->create(['name' => 'Admin Panel']);
        $admin->assignRole('Admin');

        foreach (['DC', 'TS', 'Agent'] as $role) {
            $email = strtolower($role) . '.naker@ts.internal';
            $res = $this->actingAs($admin, 'sanctum')->postJson('/api/users', [
                'name'     => "Naker {$role} Test",
                'email'    => $email,
                'role'     => $role,
                'jabatan'  => $role === 'DC' ? 'NON CSO - DESK CONTROL' : 'CSO INBOUND',
                'gender'   => 'PRIA',
                'password' => 'secret123',
            ]);
            $res->assertStatus(201);

            $user = User::where('email', $email)->first();
            $this->assertNotNull($user);
            $this->assertDatabaseHas('cuti_kuotas', [
                'user_id'      => $user->id,
                'nama'         => "Naker {$role} Test",
                'hak_cuti'     => 12,
                'cuti_diambil' => 0,
                'sisa_cuti'    => 12,
            ]);
        }
    }
}
