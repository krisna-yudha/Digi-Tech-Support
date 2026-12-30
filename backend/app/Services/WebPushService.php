<?php

namespace App\Services;

use App\Models\PushSubscription;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Pure-PHP Web Push Service (RFC 8291 aes128gcm + RFC 8292 VAPID ES256 JWT).
 * Uses only PHP built-in OpenSSL, hash_hkdf, and Laravel Http without ext-gmp.
 */
class WebPushService
{
    /** SubjectPublicKeyInfo ASN.1 DER prefix for uncompressed P-256 EC keys (26 bytes). */
    private const P256_SPKI_PREFIX_HEX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /** @var array{publicKey:string,privateKey:string,subject:string}|null */
    private ?array $cachedKeys = null;

    public static function base64UrlEncode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $encoded): string
    {
        $clean = trim($encoded);
        $pad = (4 - (strlen($clean) % 4)) % 4;
        $decoded = base64_decode(strtr($clean, '-_', '+/') . str_repeat('=', $pad), true);
        return $decoded === false ? '' : $decoded;
    }

    /**
     * Load VAPID keys from config/env or persistent storage/framework/vapid_keys.json.
     * Auto-generates once if missing so Docker deployments need zero manual setup.
     *
     * @return array{publicKey:string,privateKey:string,subject:string}
     */
    public function getVapidKeys(): array
    {
        if ($this->cachedKeys !== null) {
            return $this->cachedKeys;
        }

        $envPublic = trim((string) config('services.webpush.public_key', ''));
        $envPrivate = trim((string) config('services.webpush.private_key', ''));
        $subject = trim((string) config('services.webpush.subject', 'mailto:workhub@iconpln.co.id'));
        if ($subject === '') {
            $subject = 'mailto:workhub@iconpln.co.id';
        }

        if ($envPublic !== '' && $envPrivate !== '') {
            return $this->cachedKeys = [
                'publicKey' => $envPublic,
                'privateKey' => $envPrivate,
                'subject' => $subject,
            ];
        }

        $keyFile = storage_path('framework/vapid_keys.json');
        if (is_file($keyFile)) {
            $decoded = json_decode((string) file_get_contents($keyFile), true);
            if (
                is_array($decoded)
                && !empty($decoded['publicKey'])
                && !empty($decoded['privateKey'])
            ) {
                return $this->cachedKeys = [
                    'publicKey' => (string) $decoded['publicKey'],
                    'privateKey' => (string) $decoded['privateKey'],
                    'subject' => (string) ($decoded['subject'] ?? $subject),
                ];
            }
        }

        $dir = dirname($keyFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $lockHandle = @fopen($keyFile . '.lock', 'c');
        if ($lockHandle !== false) {
            @flock($lockHandle, LOCK_EX);
        }

        try {
            // Re-check inside lock in case another worker generated it first.
            if (is_file($keyFile)) {
                $decoded = json_decode((string) file_get_contents($keyFile), true);
                if (
                    is_array($decoded)
                    && !empty($decoded['publicKey'])
                    && !empty($decoded['privateKey'])
                ) {
                    return $this->cachedKeys = [
                        'publicKey' => (string) $decoded['publicKey'],
                        'privateKey' => (string) $decoded['privateKey'],
                        'subject' => (string) ($decoded['subject'] ?? $subject),
                    ];
                }
            }

            $generated = self::generateVapidKeyPair($subject);
            $tmpFile = $keyFile . '.tmp.' . getmypid();
            file_put_contents($tmpFile, json_encode($generated, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            @rename($tmpFile, $keyFile);

            return $this->cachedKeys = $generated;
        } finally {
            if ($lockHandle !== false) {
                @flock($lockHandle, LOCK_UN);
                @fclose($lockHandle);
            }
        }
    }

    public function getPublicKey(): string
    {
        return $this->getVapidKeys()['publicKey'];
    }

    /**
     * Create a prime256v1 OpenSSL keypair, falling back to a minimal config on Windows
     * when the system OPENSSL_CONF path is missing.
     *
     * @return \OpenSSLAsymmetricKey
     */
    public static function createP256KeyResource()
    {
        $options = [
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ];

        $res = @openssl_pkey_new($options);
        if ($res !== false) {
            return $res;
        }

        // Bersihkan antrean error OpenSSL lalu pakai file konfigurasi minimal portabel.
        while (openssl_error_string() !== false) {
        }

        $cnfPath = storage_path('framework/openssl_ec_minimal.cnf');
        $cnfDir = dirname($cnfPath);
        if (!is_dir($cnfDir)) {
            @mkdir($cnfDir, 0775, true);
        }
        if (!is_file($cnfPath)) {
            @file_put_contents(
                $cnfPath,
                "openssl_conf = openssl_init\n[openssl_init]\n[ req ]\ndefault_bits = 2048\ndistinguished_name = req_dn\n[ req_dn ]\n"
            );
        }

        $res = openssl_pkey_new($options + ['config' => $cnfPath]);
        if ($res === false) {
            throw new RuntimeException('Gagal membuat pasangan kunci OpenSSL P-256.');
        }

        return $res;
    }

    /**
     * Generate a fresh prime256v1 (P-256) VAPID keypair.
     *
     * @return array{publicKey:string,privateKey:string,subject:string}
     */
    public static function generateVapidKeyPair(string $subject = 'mailto:workhub@iconpln.co.id'): array
    {
        $res = self::createP256KeyResource();

        $details = openssl_pkey_get_details($res);
        if (!is_array($details) || empty($details['ec']['x']) || empty($details['ec']['y']) || empty($details['ec']['d'])) {
            throw new RuntimeException('OpenSSL gagal mengekstrak koordinat EC prime256v1.');
        }

        $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        $d = str_pad($details['ec']['d'], 32, "\x00", STR_PAD_LEFT);

        $uncompressedPub = "\x04" . $x . $y;

        return [
            'publicKey' => self::base64UrlEncode($uncompressedPub),
            'privateKey' => self::base64UrlEncode($d),
            'subject' => $subject,
        ];
    }

    /**
     * Build a SEC 1 ECPrivateKey PEM from raw 32-byte scalar and 65-byte uncompressed point.
     */
    public static function rawKeysToEcPrivatePem(string $rawPrivate32, string $rawPublic65): string
    {
        if (strlen($rawPrivate32) !== 32) {
            throw new RuntimeException('Kunci privat VAPID harus 32 byte.');
        }
        if (strlen($rawPublic65) !== 65 || $rawPublic65[0] !== "\x04") {
            throw new RuntimeException('Kunci publik VAPID harus 65 byte uncompressed P-256.');
        }

        // SEQUENCE(119 bytes):
        //  version INTEGER(1): 02 01 01
        //  privateKey OCTET STRING(32): 04 20 <d32>
        //  [0] OID prime256v1: a0 0a 06 08 2a 86 48 ce 3d 03 01 07
        //  [1] BIT STRING pub: a1 44 03 42 00 <pub65>
        $der = "\x30\x77"
            . "\x02\x01\x01"
            . "\x04\x20" . $rawPrivate32
            . "\xa0\x0a\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07"
            . "\xa1\x44\x03\x42\x00" . $rawPublic65;

        return "-----BEGIN EC PRIVATE KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END EC PRIVATE KEY-----\n";
    }

    /**
     * Wrap raw 65-byte uncompressed P-256 point into X.509 SPKI PEM.
     */
    public static function rawPublicKeyToSpkiPem(string $rawPublic65): string
    {
        if (strlen($rawPublic65) !== 65 || $rawPublic65[0] !== "\x04") {
            throw new RuntimeException('Public key subscriber harus 65 byte uncompressed P-256.');
        }

        $der = hex2bin(self::P256_SPKI_PREFIX_HEX) . $rawPublic65;
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    /**
     * Convert OpenSSL ASN.1 DER ECDSA signature into raw 64-byte IEEE P1363 (r || s).
     */
    public static function derSignatureToRawP1363(string $der): string
    {
        $pos = 0;
        if (($der[$pos++] ?? '') !== "\x30") {
            throw new RuntimeException('Format signature DER tidak valid.');
        }

        $seqLen = ord($der[$pos++] ?? "\x00");
        if ($seqLen & 0x80) {
            $lenBytes = $seqLen & 0x7f;
            $pos += $lenBytes;
        }

        if (($der[$pos++] ?? '') !== "\x02") {
            throw new RuntimeException('Komponen R DER tidak valid.');
        }
        $rLen = ord($der[$pos++] ?? "\x00");
        $r = substr($der, $pos, $rLen);
        $pos += $rLen;

        if (($der[$pos++] ?? '') !== "\x02") {
            throw new RuntimeException('Komponen S DER tidak valid.');
        }
        $sLen = ord($der[$pos++] ?? "\x00");
        $s = substr($der, $pos, $sLen);

        $r32 = substr(str_pad(ltrim($r, "\x00"), 32, "\x00", STR_PAD_LEFT), -32);
        $s32 = substr(str_pad(ltrim($s, "\x00"), 32, "\x00", STR_PAD_LEFT), -32);

        return $r32 . $s32;
    }

    /**
     * Generate RFC 8292 VAPID Authorization JWT (ES256).
     */
    public function createVapidJwt(string $endpoint, ?int $expirationTimestamp = null): string
    {
        $parts = parse_url($endpoint);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new RuntimeException('Endpoint push subscription tidak valid.');
        }
        $audience = $parts['scheme'] . '://' . $parts['host']
            . (!empty($parts['port']) ? ':' . $parts['port'] : '');

        $keys = $this->getVapidKeys();
        $rawPriv = self::base64UrlDecode($keys['privateKey']);
        $rawPub = self::base64UrlDecode($keys['publicKey']);
        $pem = self::rawKeysToEcPrivatePem($rawPriv, $rawPub);

        $header = self::base64UrlEncode((string) json_encode([
            'typ' => 'JWT',
            'alg' => 'ES256',
        ], JSON_UNESCAPED_SLASHES));

        $exp = $expirationTimestamp ?? (time() + 43200);
        $claims = self::base64UrlEncode((string) json_encode([
            'aud' => $audience,
            'exp' => $exp,
            'sub' => $keys['subject'],
        ], JSON_UNESCAPED_SLASHES));

        $signingInput = $header . '.' . $claims;
        $privRes = openssl_pkey_get_private($pem);
        if ($privRes === false) {
            throw new RuntimeException('Gagal memuat kunci privat EC VAPID.');
        }

        $derSig = '';
        if (!openssl_sign($signingInput, $derSig, $privRes, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Gagal menandatangani token VAPID ES256.');
        }

        $rawSig = self::derSignatureToRawP1363($derSig);
        return $signingInput . '.' . self::base64UrlEncode($rawSig);
    }

    /**
     * Encrypt notification payload per RFC 8291 (aes128gcm).
     *
     * @return array{body:string,salt:string,localPublicKey:string}
     */
    public function encryptPayload(string $plaintext, string $userPublicKeyB64, string $authSecretB64): array
    {
        $userPubRaw = self::base64UrlDecode($userPublicKeyB64);
        $authSecret = self::base64UrlDecode($authSecretB64);

        if (strlen($userPubRaw) !== 65 || $userPubRaw[0] !== "\x04") {
            throw new RuntimeException('Public key p256dh subscriber tidak valid.');
        }
        if (strlen($authSecret) !== 16) {
            throw new RuntimeException('Auth secret subscriber harus 16 byte.');
        }

        $uaPubPem = self::rawPublicKeyToSpkiPem($userPubRaw);
        $uaPubRes = openssl_pkey_get_public($uaPubPem);
        if ($uaPubRes === false) {
            throw new RuntimeException('Gagal memuat kunci publik P-256 browser.');
        }

        // Ephemeral server ECDH keypair
        $asKey = self::createP256KeyResource();

        $asDetails = openssl_pkey_get_details($asKey);
        $asPubRaw = "\x04"
            . str_pad($asDetails['ec']['x'], 32, "\x00", STR_PAD_LEFT)
            . str_pad($asDetails['ec']['y'], 32, "\x00", STR_PAD_LEFT);

        $sharedSecret = openssl_pkey_derive($uaPubRes, $asKey, 32);
        if ($sharedSecret === false || strlen($sharedSecret) !== 32) {
            throw new RuntimeException('Gagal menurunkan shared secret ECDH.');
        }

        // RFC 8291 Section 3.3 / 3.4 key schedule
        $ikmInfo = "WebPush: info\x00" . $userPubRaw . $asPubRaw;
        $prkKey = hash_hkdf('sha256', $sharedSecret, 32, $ikmInfo, $authSecret);

        $salt = random_bytes(16);
        $cek = hash_hkdf('sha256', $prkKey, 16, "Content-Encoding: aes128gcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $prkKey, 12, "Content-Encoding: nonce\x00", $salt);

        // RFC 8291 single-record delimiter 0x02 (last record)
        $paddedRecord = $plaintext . "\x02";
        $tag = '';
        $ciphertext = openssl_encrypt(
            $paddedRecord,
            'aes-128-gcm',
            $cek,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '',
            16
        );
        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new RuntimeException('Gagal mengenkripsi payload AES-128-GCM.');
        }

        // aes128gcm content coding header: salt(16) || rs(4) || idlen(1) || keyid(65)
        $body = $salt . pack('N', 4096) . chr(65) . $asPubRaw . $ciphertext . $tag;

        return [
            'body' => $body,
            'salt' => $salt,
            'localPublicKey' => $asPubRaw,
        ];
    }

    /**
     * Encrypt and dispatch a Web Push notification to one subscription.
     * Automatically deletes expired (404/410) subscriptions.
     *
     * @return array{ok:bool,status:int,expired:bool,error:?string}
     */
    public function sendNotification(PushSubscription $subscription, array $payload, array $options = []): array
    {
        try {
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                return ['ok' => false, 'status' => 0, 'expired' => false, 'error' => 'Invalid JSON payload'];
            }

            $encrypted = $this->encryptPayload($json, $subscription->public_key, $subscription->auth_token);
            $jwt = $this->createVapidJwt($subscription->endpoint);
            $vapidPublic = $this->getPublicKey();

            $ttl = max(10, (int) ($options['ttl'] ?? 180));
            $urgency = in_array(($options['urgency'] ?? 'high'), ['very-low', 'low', 'normal', 'high'], true)
                ? $options['urgency']
                : 'high';

            $response = Http::timeout(10)
                ->withHeaders([
                    'Authorization' => "vapid t={$jwt}, k={$vapidPublic}",
                    'Crypto-Key' => "p256ecdsa={$vapidPublic}",
                    'Content-Encoding' => 'aes128gcm',
                    'TTL' => (string) $ttl,
                    'Urgency' => $urgency,
                ])
                ->withBody($encrypted['body'], 'application/octet-stream')
                ->post($subscription->endpoint);

            $status = $response->status();
            if ($status === 404 || $status === 410) {
                $subscription->delete();
                return ['ok' => false, 'status' => $status, 'expired' => true, 'error' => 'Subscription expired'];
            }

            if ($response->successful()) {
                $subscription->forceFill(['last_seen_at' => now()])->save();
                return ['ok' => true, 'status' => $status, 'expired' => false, 'error' => null];
            }

            return [
                'ok' => false,
                'status' => $status,
                'expired' => false,
                'error' => substr($response->body(), 0, 200),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'status' => 0,
                'expired' => false,
                'error' => $e->getMessage(),
            ];
        }
    }
}
