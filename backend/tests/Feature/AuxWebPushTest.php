<?php

namespace Tests\Feature;

use App\Jobs\SendAuxPushJob;
use App\Models\AgentAuxState;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\AuxPushAlertService;
use App\Services\WebPushService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuxWebPushTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleSeeder::class);
    }

    /**
     * Buat pasangan kunci subscriber P-256 + auth secret 16 byte mirip browser PushManager.
     *
     * @return array{publicKeyB64:string,authSecretB64:string,privateKeyRes:\OpenSSLAsymmetricKey,publicRaw65:string,authRaw16:string}
     */
    private function createSimulatedBrowserKeys(): array
    {
        $ec = WebPushService::createP256KeyResource();
        $details = openssl_pkey_get_details($ec);
        $pub65 = "\x04"
            . str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT)
            . str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        $auth16 = random_bytes(16);

        return [
            'publicKeyB64' => WebPushService::base64UrlEncode($pub65),
            'authSecretB64' => WebPushService::base64UrlEncode($auth16),
            'privateKeyRes' => $ec,
            'publicRaw65' => $pub65,
            'authRaw16' => $auth16,
        ];
    }

    public function test_pure_php_web_push_encryption_and_es256_vapid_jwt_roundtrip(): void
    {
        $service = app(WebPushService::class);
        $vapid = $service->getVapidKeys();

        $rawPub = WebPushService::base64UrlDecode($vapid['publicKey']);
        $rawPriv = WebPushService::base64UrlDecode($vapid['privateKey']);
        $this->assertSame(65, strlen($rawPub));
        $this->assertSame("\x04", $rawPub[0]);
        $this->assertSame(32, strlen($rawPriv));

        $browser = $this->createSimulatedBrowserKeys();
        $payloadJson = json_encode(['title' => 'Sisa 3 Menit AUX', 'body' => 'Makan S1'], JSON_UNESCAPED_SLASHES);

        // 1. Uji enkripsi RFC 8291 (aes128gcm) lalu dekripsi balik dengan private key browser simulasi
        $encrypted = $service->encryptPayload($payloadJson, $browser['publicKeyB64'], $browser['authSecretB64']);
        $packet = $encrypted['body'];

        $salt = substr($packet, 0, 16);
        $rs = unpack('N', substr($packet, 16, 4))[1];
        $idLen = ord($packet[20]);
        $asPub65 = substr($packet, 21, $idLen);
        $cipherAndTag = substr($packet, 21 + $idLen);
        $tag = substr($cipherAndTag, -16);
        $cipher = substr($cipherAndTag, 0, -16);

        $this->assertSame(4096, $rs);
        $this->assertSame(65, $idLen);

        $asSpkiPem = WebPushService::rawPublicKeyToSpkiPem($asPub65);
        $shared = openssl_pkey_derive(openssl_pkey_get_public($asSpkiPem), $browser['privateKeyRes'], 32);
        $prkKey = hash_hkdf('sha256', $shared, 32, "WebPush: info\x00" . $browser['publicRaw65'] . $asPub65, $browser['authRaw16']);
        $cek = hash_hkdf('sha256', $prkKey, 16, "Content-Encoding: aes128gcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $prkKey, 12, "Content-Encoding: nonce\x00", $salt);

        $decrypted = openssl_decrypt($cipher, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        $this->assertNotFalse($decrypted);
        $this->assertSame($payloadJson . "\x02", $decrypted);

        // 2. Uji ES256 VAPID JWT format & claims
        $jwt = $service->createVapidJwt('https://fcm.googleapis.com/fcm/send/sample-token-123');
        $segments = explode('.', $jwt);
        $this->assertCount(3, $segments);

        $header = json_decode(WebPushService::base64UrlDecode($segments[0]), true);
        $claims = json_decode(WebPushService::base64UrlDecode($segments[1]), true);
        $rawSig = WebPushService::base64UrlDecode($segments[2]);

        $this->assertSame('ES256', $header['alg']);
        $this->assertSame('https://fcm.googleapis.com', $claims['aud']);
        $this->assertSame(64, strlen($rawSig));
    }

    public function test_subscription_crud_ownership_transfer_test_push_and_410_cleanup(): void
    {
        $agent1 = User::factory()->create();
        $agent1->assignRole('Agent');
        $agent2 = User::factory()->create();
        $agent2->assignRole('Agent');

        $browser = $this->createSimulatedBrowserKeys();
        $endpoint = 'https://fcm.googleapis.com/fcm/send/device-xyz-001';

        Sanctum::actingAs($agent1);

        $pubRes = $this->getJson('/api/push/vapid-public-key');
        $pubRes->assertOk()->assertJsonPath('success', true);
        $this->assertNotEmpty($pubRes->json('publicKey'));

        // Reject invalid key
        $this->postJson('/api/push/subscribe', [
            'endpoint' => $endpoint,
            'keys' => ['p256dh' => 'invalid', 'auth' => 'invalid'],
        ])->assertStatus(422);

        // Agent 1 subscribe
        $this->postJson('/api/push/subscribe', [
            'endpoint' => $endpoint,
            'keys' => [
                'p256dh' => $browser['publicKeyB64'],
                'auth' => $browser['authSecretB64'],
            ],
            'deviceLabel' => 'Android Chrome Agent 1',
        ])->assertOk()->assertJsonPath('subscribedDevicesCount', 1);

        // Test push succeeds first (201), then expires on next send (410 Gone)
        Http::fake([
            'fcm.googleapis.com/*' => Http::sequence()
                ->push('', 201)
                ->push('Gone', 410),
        ]);
        $this->postJson('/api/push/test', ['endpoint' => $endpoint])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('delivered', 1);

        Http::assertSent(function ($request) use ($endpoint) {
            return $request->url() === $endpoint
                && $request->hasHeader('Authorization')
                && str_starts_with($request->header('Authorization')[0], 'vapid t=')
                && ($request->header('Content-Encoding')[0] ?? '') === 'aes128gcm';
        });

        // Agent 2 logins on same browser & subscribes same endpoint -> ownership transfers to Agent 2
        Sanctum::actingAs($agent2);
        $this->postJson('/api/push/subscribe', [
            'endpoint' => $endpoint,
            'keys' => [
                'p256dh' => $browser['publicKeyB64'],
                'auth' => $browser['authSecretB64'],
            ],
        ])->assertOk()->assertJsonPath('subscribedDevicesCount', 1);

        $this->assertSame(0, PushSubscription::where('user_id', $agent1->id)->count());
        $this->assertSame(1, PushSubscription::where('user_id', $agent2->id)->count());

        // Expired endpoint (410 Gone) auto-deletes subscription
        $this->postJson('/api/push/test', ['endpoint' => $endpoint])
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('delivered', 0);

        $this->assertSame(0, PushSubscription::where('endpoint', $endpoint)->count());
    }

    public function test_aux_push_alerts_fire_at_3_minutes_remaining_and_overtime_with_dedupe(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole('Agent');
        Sanctum::actingAs($agent);

        $browser = $this->createSimulatedBrowserKeys();
        $endpoint = 'https://updates.push.services.mozilla.com/wpush/v2/test-token-3m';
        PushSubscription::create([
            'user_id' => $agent->id,
            'endpoint_hash' => hash('sha256', $endpoint),
            'endpoint' => $endpoint,
            'public_key' => $browser['publicKeyB64'],
            'auth_token' => $browser['authSecretB64'],
            'content_encoding' => 'aes128gcm',
        ]);

        Http::fake(['updates.push.services.mozilla.com/*' => Http::response('', 201)]);

        $todayKey = Carbon::now('Asia/Jakarta')->format('Y-m-d');
        $nowMs = (int) round(microtime(true) * 1000);

        // 1. Makan S1 (45 mnt) baru berjalan 41 mnt 50 dtk -> sisa 3 mnt 10 dtk (190 dtk): BELUM masuk batas <= 3 mnt!
        AgentAuxState::create([
            'user_id' => $agent->id,
            'date_key' => $todayKey,
            'buckets_json' => [
                [
                    'key' => 'makan_1',
                    'label' => 'Makan Section 1',
                    'shortLabel' => 'Makan S1',
                    'quotaMinutes' => 45,
                    'enabled' => true,
                    'status' => 'running',
                    'startTimestamp' => $nowMs - ((45 * 60 - 190) * 1000),
                    'pausedElapsedMs' => 0,
                    'loggedUsedSeconds' => 0,
                ],
            ],
            'sound_enabled' => true,
        ]);

        $this->artisan('aux:dispatch-alerts')->assertSuccessful();
        Http::assertNothingSent();

        // 2. Maju ke sisa tepat <= 180 detik (3 menit terakhir) -> alert warn3m HARUS terkirim 1x!
        AgentAuxState::where('user_id', $agent->id)->update([
            'buckets_json' => [
                [
                    'key' => 'makan_1',
                    'label' => 'Makan Section 1',
                    'shortLabel' => 'Makan S1',
                    'quotaMinutes' => 45,
                    'enabled' => true,
                    'status' => 'running',
                    'startTimestamp' => $nowMs - ((45 * 60 - 178) * 1000),
                    'pausedElapsedMs' => 0,
                    'loggedUsedSeconds' => 0,
                ],
            ],
        ]);

        $this->artisan('aux:dispatch-alerts')->assertSuccessful();
        Http::assertSentCount(1);

        // 3. Jalankan sweep ulang -> dedupe mencegah spam duplikat!
        $this->artisan('aux:dispatch-alerts')->assertSuccessful();
        Http::assertSentCount(1);

        // 4. Timer mencapai 00:00 (overtime) -> alert overtime terkirim!
        AgentAuxState::where('user_id', $agent->id)->update([
            'buckets_json' => [
                [
                    'key' => 'makan_1',
                    'label' => 'Makan Section 1',
                    'shortLabel' => 'Makan S1',
                    'quotaMinutes' => 45,
                    'enabled' => true,
                    'status' => 'running',
                    'startTimestamp' => $nowMs - ((45 * 60 + 2) * 1000),
                    'pausedElapsedMs' => 0,
                    'loggedUsedSeconds' => 0,
                ],
            ],
        ]);

        $this->artisan('aux:dispatch-alerts')->assertSuccessful();
        Http::assertSentCount(2);
    }

    public function test_sync_state_queues_delayed_3min_warning_and_overtime_jobs_when_subscribed(): void
    {
        Queue::fake();

        $agent = User::factory()->create();
        $agent->assignRole('Agent');
        Sanctum::actingAs($agent);

        $browser = $this->createSimulatedBrowserKeys();
        $endpoint = 'https://fcm.googleapis.com/fcm/send/queue-check';
        PushSubscription::create([
            'user_id' => $agent->id,
            'endpoint_hash' => hash('sha256', $endpoint),
            'endpoint' => $endpoint,
            'public_key' => $browser['publicKeyB64'],
            'auth_token' => $browser['authSecretB64'],
        ]);

        $init = $this->getJson('/api/aux-timer')->json('buckets');
        $init[0]['status'] = 'running';
        $init[0]['startTimestamp'] = (int) round(microtime(true) * 1000);

        $this->putJson('/api/aux-timer/state', [
            'buckets' => $init,
            'sound_enabled' => true,
        ])->assertOk();

        Queue::assertPushed(SendAuxPushJob::class, function (SendAuxPushJob $job) {
            return $job->milestone === 'warn3m' && $job->bucketKey === 'makan_1' && $job->delay !== null;
        });

        Queue::assertPushed(SendAuxPushJob::class, function (SendAuxPushJob $job) {
            return $job->milestone === 'overtime' && $job->bucketKey === 'makan_1' && $job->delay !== null;
        });
    }
}
