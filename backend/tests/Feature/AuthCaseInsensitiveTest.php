<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuthCaseInsensitiveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RoleSeeder::class);
    }

    public function test_user_can_login_with_any_case_variation(): void
    {
        $uniqueId = uniqid();
        $accountUpper = "AGENT.TEST.{$uniqueId}";
        $emailUpper = "{$accountUpper}@TS.INTERNAL";
        $nameUpper = "AGENT TEST {$uniqueId}";
        $password = 'Password123!';

        $user = User::create([
            'name' => $nameUpper,
            'email' => $emailUpper,
            'password' => Hash::make($password),
        ]);
        $user->assignRole('Agent');

        // 1. Lowercase account without domain
        $res1 = $this->postJson('/api/login', [
            'email' => strtolower($accountUpper),
            'password' => $password,
        ]);
        $res1->assertStatus(200);
        $this->assertEquals($user->id, $res1->json('user.id'));

        // 2. Lowercase full email with domain
        $res2 = $this->postJson('/api/login', [
            'email' => strtolower($emailUpper),
            'password' => $password,
        ]);
        $res2->assertStatus(200);
        $this->assertEquals($user->id, $res2->json('user.id'));

        // 3. Mixed case
        $res3 = $this->postJson('/api/login', [
            'email' => ucfirst(strtolower($accountUpper)),
            'password' => $password,
        ]);
        $res3->assertStatus(200);
        $this->assertEquals($user->id, $res3->json('user.id'));

        // 4. Uppercase account
        $res4 = $this->postJson('/api/login', [
            'email' => $accountUpper,
            'password' => $password,
        ]);
        $res4->assertStatus(200);
        $this->assertEquals($user->id, $res4->json('user.id'));

        // 5. Name in lowercase
        $res5 = $this->postJson('/api/login', [
            'email' => strtolower($nameUpper),
            'password' => $password,
        ]);
        $res5->assertStatus(200);
        $this->assertEquals($user->id, $res5->json('user.id'));

        // 6. Account with space instead of dot
        $accountWithSpace = str_replace('.', ' ', $accountUpper);
        $res6 = $this->postJson('/api/login', [
            'email' => strtolower($accountWithSpace),
            'password' => $password,
        ]);
        $res6->assertStatus(200);
        $this->assertEquals($user->id, $res6->json('user.id'));

        // 7. Password in uppercase or lowercase tolerance
        $res7 = $this->postJson('/api/login', [
            'email' => strtolower($accountUpper),
            'password' => strtoupper($password),
        ]);
        $res7->assertStatus(200);
        $this->assertEquals($user->id, $res7->json('user.id'));

        // 7b. Login menggunakan domain share @iconpln.co.id untuk akun internal maupun sebaliknya
        $resIcon = $this->postJson('/api/login', [
            'email' => strtolower($accountUpper) . '@iconpln.co.id',
            'password' => $password,
        ]);
        $resIcon->assertStatus(200);
        $this->assertEquals($user->id, $resIcon->json('user.id'));

        $iconUser = User::create([
            'name' => 'ICON CORP USER',
            'email' => 'corp.agent@iconpln.co.id',
            'password' => Hash::make('12345'),
        ]);
        $iconUser->assignRole('Agent');

        $this->postJson('/api/login', [
            'email' => 'corp.agent',
            'password' => '12345',
        ])->assertStatus(200)->assertJsonPath('user.id', $iconUser->id);

        // 8. Wrong password fails
        $resFail = $this->postJson('/api/login', [
            'email' => strtolower($accountUpper),
            'password' => 'CompletelyDifferentPassword',
        ]);
        $resFail->assertStatus(422);
    }
}
