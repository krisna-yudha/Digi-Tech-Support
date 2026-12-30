<?php

namespace App\Services;

use App\Jobs\SendAuxPushJob;
use App\Models\AgentAuxState;
use App\Models\PushSubscription;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AuxPushAlertService
{
    /** Batas peringatan mendekati habis: 3 menit (180 detik). */
    public const WARNING_THRESHOLD_SECONDS = 180;

    public function __construct(
        private readonly WebPushService $webPush
    ) {
    }

    public static function formatWibClock(int $epochMs): string
    {
        return Carbon::createFromTimestampMs($epochMs, 'Asia/Jakarta')->format('H:i');
    }

    public static function formatDurationText(int $totalSeconds): string
    {
        $sec = max(0, abs($totalSeconds));
        $mins = intdiv($sec, 60);
        $remSec = $sec % 60;
        if ($mins === 0) {
            return "{$remSec} detik";
        }
        if ($remSec === 0) {
            return "{$mins} menit";
        }
        return "{$mins} mnt {$remSec} dtk";
    }

    /**
     * Hitung metrik waktu terkini untuk satu bucket timer.
     *
     * @return array{
     *   key:string,
     *   label:string,
     *   status:string,
     *   quotaMinutes:int,
     *   quotaSeconds:int,
     *   usedSeconds:int,
     *   remainingSeconds:int,
     *   startTimestamp:?int,
     *   endEpochMs:?int,
     *   warnEpochMs:?int,
     *   roundKey:string
     * }
     */
    public function evaluateBucketTiming(array $bucket, ?int $nowMs = null): array
    {
        $nowMs = $nowMs ?? (int) round(microtime(true) * 1000);
        $key = (string) ($bucket['key'] ?? '');
        $label = (string) ($bucket['label'] ?? 'AUX');
        $status = (string) ($bucket['status'] ?? 'idle');
        $quotaMinutes = max(1, (int) ($bucket['quotaMinutes'] ?? 15));
        $quotaSeconds = $quotaMinutes * 60;
        $loggedUsedSeconds = max(0, (int) ($bucket['loggedUsedSeconds'] ?? 0));
        $pausedElapsedMs = max(0, (int) ($bucket['pausedElapsedMs'] ?? 0));
        $startTimestamp = isset($bucket['startTimestamp']) && is_numeric($bucket['startTimestamp'])
            ? (int) $bucket['startTimestamp']
            : null;

        $activeMs = $pausedElapsedMs;
        if ($status === 'running' && $startTimestamp !== null && $startTimestamp > 0) {
            $activeMs += max(0, $nowMs - $startTimestamp);
        }

        $usedSeconds = $loggedUsedSeconds + (int) floor($activeMs / 1000);
        $remainingSeconds = $quotaSeconds - $usedSeconds;

        $endEpochMs = null;
        $warnEpochMs = null;
        if ($status === 'running' && $startTimestamp !== null && $startTimestamp > 0) {
            $remainingBeforeActiveMs = (($quotaSeconds - $loggedUsedSeconds) * 1000) - $pausedElapsedMs;
            $endEpochMs = $startTimestamp + $remainingBeforeActiveMs;
            $warnEpochMs = $endEpochMs - (self::WARNING_THRESHOLD_SECONDS * 1000);
        }

        return [
            'key' => $key,
            'label' => $label,
            'status' => $status,
            'quotaMinutes' => $quotaMinutes,
            'quotaSeconds' => $quotaSeconds,
            'usedSeconds' => $usedSeconds,
            'remainingSeconds' => $remainingSeconds,
            'startTimestamp' => $startTimestamp,
            'endEpochMs' => $endEpochMs,
            'warnEpochMs' => $warnEpochMs,
            'roundKey' => "{$key}:{$loggedUsedSeconds}",
        ];
    }

    /**
     * Jadwalkan Web Push saat user menyimpan / memulai state AUX baru.
     */
    public function scheduleAlertsForState(int $userId, string $dateKey, array $oldBuckets, array $newBuckets): void
    {
        if (!PushSubscription::query()->where('user_id', $userId)->exists()) {
            return;
        }

        $oldByKey = [];
        foreach ($oldBuckets as $item) {
            if (is_array($item) && !empty($item['key'])) {
                $oldByKey[(string) $item['key']] = $item;
            }
        }

        $nowMs = (int) round(microtime(true) * 1000);

        foreach ($newBuckets as $bucket) {
            if (!is_array($bucket) || ($bucket['status'] ?? 'idle') !== 'running') {
                continue;
            }

            $key = (string) ($bucket['key'] ?? '');
            $newStart = isset($bucket['startTimestamp']) && is_numeric($bucket['startTimestamp'])
                ? (int) $bucket['startTimestamp']
                : null;
            if ($key === '' || !$newStart) {
                continue;
            }

            $prev = $oldByKey[$key] ?? null;
            $prevStatus = is_array($prev) ? (string) ($prev['status'] ?? 'idle') : 'idle';
            $prevStart = is_array($prev) && isset($prev['startTimestamp']) && is_numeric($prev['startTimestamp'])
                ? (int) $prev['startTimestamp']
                : null;

            $justStartedOrResumed = ($prevStatus !== 'running') || ($prevStart !== $newStart);
            if (!$justStartedOrResumed) {
                continue;
            }

            $timing = $this->evaluateBucketTiming($bucket, $nowMs);
            $startToken = (string) $newStart;

            if ($timing['remainingSeconds'] <= 0) {
                SendAuxPushJob::dispatchAfterResponse($userId, $dateKey, $key, 'overtime', $startToken);
                continue;
            }

            if ($timing['remainingSeconds'] <= self::WARNING_THRESHOLD_SECONDS) {
                // Sudah di zona <= 3 menit saat mulai/lanjutkan -> kirim peringatan segera + jadwalkan overtime.
                SendAuxPushJob::dispatchAfterResponse($userId, $dateKey, $key, 'warn3m', $startToken);
            } else {
                // Baru mulai dengan sisa > 3 menit -> kirim info start sekarang + jadwalkan warn H-3m.
                SendAuxPushJob::dispatchAfterResponse($userId, $dateKey, $key, 'start', $startToken);

                if ($timing['warnEpochMs'] !== null && $timing['warnEpochMs'] > $nowMs) {
                    $delaySec = max(1, (int) ceil(($timing['warnEpochMs'] - $nowMs) / 1000));
                    SendAuxPushJob::dispatch($userId, $dateKey, $key, 'warn3m', null)
                        ->delay(now()->addSeconds($delaySec));
                }
            }

            if ($timing['endEpochMs'] !== null && $timing['endEpochMs'] > $nowMs) {
                $endDelaySec = max(1, (int) ceil(($timing['endEpochMs'] - $nowMs) / 1000));
                SendAuxPushJob::dispatch($userId, $dateKey, $key, 'overtime', null)
                    ->delay(now()->addSeconds($endDelaySec));
            }
        }
    }

    /**
     * Sapu seluruh timer AUX aktif hari ini (safety net scheduler setiap 30 detik).
     */
    public function sweepActiveAlerts(): int
    {
        $todayKey = Carbon::now('Asia/Jakarta')->format('Y-m-d');
        $subscribedUserIds = PushSubscription::query()
            ->select('user_id')
            ->distinct()
            ->pluck('user_id')
            ->all();

        if (empty($subscribedUserIds)) {
            return 0;
        }

        $states = AgentAuxState::query()
            ->where('date_key', $todayKey)
            ->whereIn('user_id', $subscribedUserIds)
            ->get();

        $nowMs = (int) round(microtime(true) * 1000);
        $dispatched = 0;

        foreach ($states as $state) {
            if (!is_array($state->buckets_json)) {
                continue;
            }
            foreach ($state->buckets_json as $bucket) {
                if (!is_array($bucket) || ($bucket['status'] ?? 'idle') !== 'running') {
                    continue;
                }
                $key = (string) ($bucket['key'] ?? '');
                if ($key === '') {
                    continue;
                }
                $timing = $this->evaluateBucketTiming($bucket, $nowMs);
                if ($timing['remainingSeconds'] <= 0) {
                    $dispatched += $this->processMilestone($state->user_id, $todayKey, $key, 'overtime');
                } elseif ($timing['remainingSeconds'] <= self::WARNING_THRESHOLD_SECONDS) {
                    $dispatched += $this->processMilestone($state->user_id, $todayKey, $key, 'warn3m');
                }
            }
        }

        return $dispatched;
    }

    /**
     * Verifikasi kondisi bucket di DB secara atomik (tanpa spam duplikat), lalu kirim Web Push ke semua device user.
     */
    public function processMilestone(
        int $userId,
        string $dateKey,
        string $bucketKey,
        string $milestone,
        ?string $expectedStartTs = null
    ): int {
        $nowMs = (int) round(microtime(true) * 1000);

        $dispatchInfo = DB::transaction(function () use ($userId, $dateKey, $bucketKey, $milestone, $expectedStartTs, $nowMs) {
            $state = AgentAuxState::query()
                ->where('user_id', $userId)
                ->where('date_key', $dateKey)
                ->lockForUpdate()
                ->first();

            if (!$state || !is_array($state->buckets_json)) {
                return null;
            }

            $bucket = null;
            foreach ($state->buckets_json as $item) {
                if (is_array($item) && ($item['key'] ?? '') === $bucketKey) {
                    $bucket = $item;
                    break;
                }
            }

            if (!$bucket || ($bucket['status'] ?? 'idle') !== 'running') {
                return null;
            }

            if ($milestone === 'start' && $expectedStartTs !== null) {
                $actualStart = isset($bucket['startTimestamp']) ? (string) $bucket['startTimestamp'] : '';
                if ($actualStart !== $expectedStartTs) {
                    return null;
                }
            }

            $timing = $this->evaluateBucketTiming($bucket, $nowMs);

            // Jika delay queue terlambat melewati 00:00 saat jadwalnya warn3m, langsung kirim overtime.
            $effectiveMilestone = $milestone;
            if ($milestone === 'warn3m' && $timing['remainingSeconds'] <= 0) {
                $effectiveMilestone = 'overtime';
            } elseif ($milestone === 'warn3m' && $timing['remainingSeconds'] > self::WARNING_THRESHOLD_SECONDS) {
                return null;
            } elseif ($milestone === 'overtime' && $timing['remainingSeconds'] > 0) {
                return null;
            }

            $dedupeKey = $effectiveMilestone === 'start'
                ? "start:{$bucketKey}:" . ($timing['startTimestamp'] ?? 0)
                : "{$effectiveMilestone}:{$timing['roundKey']}";

            $sentMap = is_array($state->push_sent_json) ? $state->push_sent_json : [];
            if (array_key_exists($dedupeKey, $sentMap)) {
                return null;
            }

            $sentMap[$dedupeKey] = $nowMs;
            if (count($sentMap) > 50) {
                $sentMap = array_slice($sentMap, -50, null, true);
            }

            $state->push_sent_json = $sentMap;
            $state->save();

            return [
                'milestone' => $effectiveMilestone,
                'timing' => $timing,
            ];
        });

        if ($dispatchInfo === null) {
            return 0;
        }

        $subscriptions = PushSubscription::query()
            ->where('user_id', $userId)
            ->get();

        if ($subscriptions->isEmpty()) {
            return 0;
        }

        $payload = $this->buildPayload($dispatchInfo['milestone'], $dispatchInfo['timing']);
        $options = [
            'ttl' => $dispatchInfo['milestone'] === 'start' ? 300 : 180,
            'urgency' => $dispatchInfo['milestone'] === 'start' ? 'normal' : 'high',
        ];

        $sentCount = 0;
        foreach ($subscriptions as $sub) {
            $result = $this->webPush->sendNotification($sub, $payload, $options);
            if ($result['ok']) {
                $sentCount++;
            }
        }

        return $sentCount;
    }

    /**
     * Bentuk payload notifikasi untuk Service Worker.
     */
    public function buildPayload(string $milestone, array $timing): array
    {
        $label = $timing['label'];
        $quotaMin = $timing['quotaMinutes'];
        $endWib = $timing['endEpochMs'] ? self::formatWibClock($timing['endEpochMs']) : '--:--';
        $remText = self::formatDurationText((int) $timing['remainingSeconds']);
        $tag = 'aux-status-' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $timing['key']);

        if ($milestone === 'overtime') {
            return [
                'type' => 'aux-overtime',
                'bucketKey' => $timing['key'],
                'title' => "Waktu AUX Habis: {$label}",
                'body' => "Kuota {$quotaMin} menit selesai pada {$endWib} WIB. Segera klik Selesai & Catat AUX.",
                'tag' => $tag,
                'renotify' => true,
                'requireInteraction' => true,
                'url' => '/agent-dashboard?aux=open',
            ];
        }

        if ($milestone === 'warn3m') {
            return [
                'type' => 'aux-warning-3m',
                'bucketKey' => $timing['key'],
                'title' => "Sisa {$remText} AUX: {$label}",
                'body' => "Waktu AUX mendekati batas 3 menit terakhir (selesai {$endWib} WIB). Bersiap kembali bertugas.",
                'tag' => $tag,
                'renotify' => true,
                'requireInteraction' => true,
                'url' => '/agent-dashboard?aux=open',
            ];
        }

        return [
            'type' => 'aux-start',
            'bucketKey' => $timing['key'],
            'title' => "AUX Berjalan: {$label} ({$quotaMin} mnt)",
            'body' => "Est. selesai {$endWib} WIB. Alert otomatis akan dikirim saat sisa 3 menit.",
            'tag' => $tag,
            'renotify' => false,
            'requireInteraction' => false,
            'url' => '/agent-dashboard?aux=open',
        ];
    }
}
