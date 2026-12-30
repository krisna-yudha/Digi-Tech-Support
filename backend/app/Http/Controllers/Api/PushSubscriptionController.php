<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PushSubscription;
use App\Services\WebPushService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PushSubscriptionController extends Controller
{
    public function __construct(
        private readonly WebPushService $webPush
    ) {
    }

    /**
     * Ambil VAPID Public Key agar browser bisa mendaftarkan PushSubscription.
     */
    public function publicKey(Request $request): JsonResponse
    {
        $user = $request->user();
        $activeCount = PushSubscription::query()
            ->where('user_id', $user->id)
            ->count();

        return response()->json([
            'success' => true,
            'publicKey' => $this->webPush->getPublicKey(),
            'subscribedDevicesCount' => $activeCount,
        ]);
    }

    /**
     * Simpan atau perbarui Web Push Subscription perangkat untuk user login.
     */
    public function subscribe(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'endpoint' => 'required|url|max:1500',
            'keys' => 'required|array',
            'keys.p256dh' => 'required|string|max:255',
            'keys.auth' => 'required|string|max:255',
            'contentEncoding' => 'nullable|string|max:32',
            'deviceLabel' => 'nullable|string|max:120',
        ]);

        // Validasi format p256dh (65 byte uncompressed P-256) & auth (16 byte) sebelum disimpan.
        $rawPub = WebPushService::base64UrlDecode($validated['keys']['p256dh']);
        $rawAuth = WebPushService::base64UrlDecode($validated['keys']['auth']);
        if (strlen($rawPub) !== 65 || $rawPub[0] !== "\x04" || strlen($rawAuth) !== 16) {
            return response()->json([
                'success' => false,
                'message' => 'Kunci Push Subscription browser tidak valid (P-256 / Auth).',
            ], 422);
        }

        $endpoint = trim($validated['endpoint']);
        $endpointHash = hash('sha256', $endpoint);
        $deviceLabel = trim((string) ($validated['deviceLabel'] ?? ''));
        if ($deviceLabel === '') {
            $deviceLabel = substr((string) ($request->userAgent() ?: 'Browser Device'), 0, 110);
        }

        // Endpoint unik per browser profile: jika akun berbeda login di HP yg sama, kepemilikan otomatis dialihkan.
        $sub = PushSubscription::updateOrCreate(
            ['endpoint_hash' => $endpointHash],
            [
                'user_id' => $user->id,
                'endpoint' => $endpoint,
                'public_key' => trim($validated['keys']['p256dh']),
                'auth_token' => trim($validated['keys']['auth']),
                'content_encoding' => $validated['contentEncoding'] ?? 'aes128gcm',
                'device_label' => $deviceLabel,
                'last_seen_at' => now(),
            ]
        );

        $count = PushSubscription::query()->where('user_id', $user->id)->count();

        return response()->json([
            'success' => true,
            'subscription_id' => $sub->id,
            'subscribedDevicesCount' => $count,
        ]);
    }

    /**
     * Hapus PushSubscription perangkat (saat user mematikan notifikasi atau logout).
     */
    public function unsubscribe(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'endpoint' => 'nullable|url|max:1500',
        ]);

        if (!empty($validated['endpoint'])) {
            $hash = hash('sha256', trim($validated['endpoint']));
            PushSubscription::query()
                ->where('endpoint_hash', $hash)
                ->where('user_id', $user->id)
                ->delete();
        } else {
            PushSubscription::query()
                ->where('user_id', $user->id)
                ->delete();
        }

        $count = PushSubscription::query()->where('user_id', $user->id)->count();

        return response()->json([
            'success' => true,
            'subscribedDevicesCount' => $count,
        ]);
    }

    /**
     * Kirim notifikasi uji coba untuk memverifikasi notifikasi HP / desktop bekerja.
     */
    public function sendTest(Request $request): JsonResponse
    {
        $user = $request->user();
        $targetEndpoint = trim((string) ($request->input('endpoint') ?? ''));

        $query = PushSubscription::query()->where('user_id', $user->id);
        if ($targetEndpoint !== '') {
            $query->where('endpoint_hash', hash('sha256', $targetEndpoint));
        }
        $subscriptions = $query->get();

        if ($subscriptions->isEmpty() && $targetEndpoint !== '') {
            $subscriptions = PushSubscription::query()->where('user_id', $user->id)->get();
        }

        if ($subscriptions->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Belum ada perangkat aktif terdaftar untuk notifikasi push.',
            ], 404);
        }

        $wibNow = Carbon::now('Asia/Jakarta')->format('H:i:s');
        $payload = [
            'type' => 'aux-test',
            'title' => 'Notifikasi AUX WORKHUB Aktif',
            'body' => "Tes berhasil ({$wibNow} WIB). Alert akan muncul saat AUX sisa 3 menit & saat waktu habis.",
            'tag' => 'aux-test-ping',
            'renotify' => true,
            'requireInteraction' => false,
            'url' => '/agent-dashboard?aux=open',
        ];

        $delivered = 0;
        $lastError = null;
        foreach ($subscriptions as $sub) {
            $res = $this->webPush->sendNotification($sub, $payload, [
                'ttl' => 120,
                'urgency' => 'high',
            ]);
            if ($res['ok']) {
                $delivered++;
            } else {
                $lastError = $res['error'] ?? ('HTTP ' . $res['status']);
            }
        }

        return response()->json([
            'success' => $delivered > 0,
            'delivered' => $delivered,
            'totalTargets' => $subscriptions->count(),
            'error' => $delivered === 0 ? $lastError : null,
        ]);
    }
}
