<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AgentAuxLog;
use App\Models\AgentAuxState;
use App\Services\AuxPushAlertService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuxTimerController extends Controller
{
    public function __construct(
        private readonly AuxPushAlertService $auxPushAlerts
    ) {
    }
    public const DEFAULT_BUCKETS = [
        [
            'key' => 'makan_1',
            'label' => 'Makan Section 1',
            'shortLabel' => 'Makan S1',
            'desc' => 'Istirahat makan sesi 1',
            'quotaMinutes' => 45,
            'enabled' => true,
            'isDefault' => true,
            'status' => 'idle',
            'startTimestamp' => null,
            'pausedElapsedMs' => 0,
            'loggedUsedSeconds' => 0,
            'hasChimed' => false,
        ],
        [
            'key' => 'makan_2',
            'label' => 'Makan Section 2',
            'shortLabel' => 'Makan S2',
            'desc' => 'Istirahat makan sesi 2',
            'quotaMinutes' => 30,
            'enabled' => true,
            'isDefault' => true,
            'status' => 'idle',
            'startTimestamp' => null,
            'pausedElapsedMs' => 0,
            'loggedUsedSeconds' => 0,
            'hasChimed' => false,
        ],
        [
            'key' => 'toilet',
            'label' => 'Toilet',
            'shortLabel' => 'Toilet',
            'desc' => 'Keperluan toilet',
            'quotaMinutes' => 30,
            'enabled' => true,
            'isDefault' => true,
            'status' => 'idle',
            'startTimestamp' => null,
            'pausedElapsedMs' => 0,
            'loggedUsedSeconds' => 0,
            'hasChimed' => false,
        ],
        [
            'key' => 'etc',
            'label' => 'Etc',
            'shortLabel' => 'Etc',
            'desc' => 'Keperluan lain-lain',
            'quotaMinutes' => 17,
            'enabled' => true,
            'isDefault' => true,
            'status' => 'idle',
            'startTimestamp' => null,
            'pausedElapsedMs' => 0,
            'loggedUsedSeconds' => 0,
            'hasChimed' => false,
        ],
    ];

    private function todayWibKey(): string
    {
        return Carbon::now('Asia/Jakarta')->format('Y-m-d');
    }

    private function resolveDateKey(?string $raw): string
    {
        $clean = trim((string)($raw ?? ''));
        if ($clean !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean)) {
            return $clean;
        }
        return $this->todayWibKey();
    }

    private function sanitizeBuckets(array $rawBuckets): array
    {
        $sanitized = [];
        $seenKeys = [];
        foreach ($rawBuckets as $item) {
            if (!is_array($item)) {
                continue;
            }
            $key = substr(preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($item['key'] ?? '')), 0, 64);
            if ($key === '' || isset($seenKeys[$key])) {
                continue;
            }
            $seenKeys[$key] = true;
            $label = trim(substr((string)($item['label'] ?? 'AUX Custom'), 0, 80));
            if ($label === '') {
                $label = 'AUX Custom';
            }
            $shortLabel = trim(substr((string)($item['shortLabel'] ?? $label), 0, 24));
            $desc = trim(substr((string)($item['desc'] ?? 'Timer AUX'), 0, 120));
            $quotaMinutes = max(1, min(360, (int)($item['quotaMinutes'] ?? 15)));
            $status = in_array(($item['status'] ?? 'idle'), ['idle', 'running', 'paused'], true)
                ? $item['status']
                : 'idle';

            $sanitized[] = [
                'key' => $key,
                'label' => $label,
                'shortLabel' => $shortLabel ?: $label,
                'desc' => $desc,
                'quotaMinutes' => $quotaMinutes,
                'enabled' => (bool)($item['enabled'] ?? true),
                'isDefault' => (bool)($item['isDefault'] ?? false),
                'status' => $status,
                'startTimestamp' => isset($item['startTimestamp']) && is_numeric($item['startTimestamp'])
                    ? (int)$item['startTimestamp']
                    : null,
                'pausedElapsedMs' => max(0, (int)($item['pausedElapsedMs'] ?? 0)),
                'loggedUsedSeconds' => max(0, (int)($item['loggedUsedSeconds'] ?? 0)),
                'hasChimed' => (bool)($item['hasChimed'] ?? false),
            ];
        }
        return $sanitized;
    }

    /**
     * Ambil setup multi-timer & log harian AUX untuk user yang login.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $todayKey = $this->todayWibKey();
        $dateKey = $this->resolveDateKey($request->query('date'));

        $stateRow = AgentAuxState::query()
            ->where('user_id', $user->id)
            ->where('date_key', $dateKey)
            ->first();

        $buckets = $stateRow?->buckets_json;
        if (!is_array($buckets) || empty($buckets)) {
            // Warisi setup (tanpa runtime/usage) dari hari sebelumnya jika ada agar preset custom tetap terbawa
            $prevState = AgentAuxState::query()
                ->where('user_id', $user->id)
                ->where('date_key', '<', $dateKey)
                ->orderByDesc('date_key')
                ->first();

            if ($prevState && is_array($prevState->buckets_json) && !empty($prevState->buckets_json)) {
                $buckets = array_map(function ($b) {
                    return array_merge($b, [
                        'status' => 'idle',
                        'startTimestamp' => null,
                        'pausedElapsedMs' => 0,
                        'loggedUsedSeconds' => 0,
                        'hasChimed' => false,
                    ]);
                }, $this->sanitizeBuckets($prevState->buckets_json));
            } else {
                $buckets = self::DEFAULT_BUCKETS;
            }
        }

        $logs = AgentAuxLog::query()
            ->where('user_id', $user->id)
            ->where('date_key', $dateKey)
            ->orderByDesc('id')
            ->get()
            ->map(function (AgentAuxLog $log) {
                return [
                    'id' => $log->client_log_id ?: ('srv_' . $log->id),
                    'server_id' => $log->id,
                    'dateKey' => $log->date_key,
                    'bucketKey' => $log->bucket_key,
                    'type' => $log->bucket_key,
                    'label' => $log->label,
                    'targetMinutes' => $log->quota_minutes,
                    'actualSeconds' => $log->used_seconds,
                    'remainingSeconds' => $log->remaining_seconds,
                    'wasOvertime' => $log->was_overtime,
                    'startTime' => $log->started_at_wib,
                    'endTime' => $log->ended_at_wib,
                ];
            })
            ->values();

        $availableDates = AgentAuxLog::query()
            ->where('user_id', $user->id)
            ->select('date_key')
            ->distinct()
            ->orderByDesc('date_key')
            ->limit(30)
            ->pluck('date_key')
            ->all();
        if (!in_array($todayKey, $availableDates, true)) {
            array_unshift($availableDates, $todayKey);
        }

        return response()->json([
            'success' => true,
            'date_key' => $dateKey,
            'today_key' => $todayKey,
            'has_saved_state' => $stateRow !== null,
            'buckets' => $buckets,
            'sound_enabled' => $stateRow ? (bool)$stateRow->sound_enabled : true,
            'logs' => $logs,
            'available_dates' => $availableDates,
        ]);
    }

    /**
     * Simpan perubahan setup AUX atau state multi-timer aktif.
     */
    public function syncState(Request $request): JsonResponse
    {
        $user = $request->user();
        $dateKey = $this->resolveDateKey($request->input('date_key'));

        $validated = $request->validate([
            'buckets' => 'required|array|min:1|max:20',
            'sound_enabled' => 'nullable|boolean',
        ]);

        $buckets = $this->sanitizeBuckets($validated['buckets']);
        if (empty($buckets)) {
            $buckets = self::DEFAULT_BUCKETS;
        }

        $existingState = AgentAuxState::query()
            ->where('user_id', $user->id)
            ->where('date_key', $dateKey)
            ->first();

        $oldBuckets = is_array($existingState?->buckets_json) ? $existingState->buckets_json : [];

        // Bersihkan dedupe flag untuk bucket yang kembali idle (misal dibatalkan / selesai), agar siklus baru bisa mengirim alert lagi.
        $pushSent = is_array($existingState?->push_sent_json) ? $existingState->push_sent_json : [];
        if (!empty($pushSent)) {
            $idleKeys = [];
            foreach ($buckets as $b) {
                if (($b['status'] ?? 'idle') === 'idle' && !empty($b['key'])) {
                    $idleKeys[] = $b['key'];
                }
            }
            if (!empty($idleKeys)) {
                $pushSent = array_filter(
                    $pushSent,
                    function ($_, $sentKey) use ($idleKeys) {
                        foreach ($idleKeys as $ik) {
                            if (
                                str_starts_with((string)$sentKey, "warn3m:{$ik}:")
                                || str_starts_with((string)$sentKey, "overtime:{$ik}:")
                            ) {
                                return false;
                            }
                        }
                        return true;
                    },
                    ARRAY_FILTER_USE_BOTH
                );
            }
        }

        $state = AgentAuxState::updateOrCreate(
            [
                'user_id' => $user->id,
                'date_key' => $dateKey,
            ],
            [
                'buckets_json' => $buckets,
                'sound_enabled' => array_key_exists('sound_enabled', $validated)
                    ? (bool)$validated['sound_enabled']
                    : true,
                'push_sent_json' => $pushSent,
            ]
        );

        $this->auxPushAlerts->scheduleAlertsForState(
            $user->id,
            $dateKey,
            $oldBuckets,
            $state->buckets_json ?? []
        );

        return response()->json([
            'success' => true,
            'date_key' => $dateKey,
            'buckets' => $state->buckets_json,
            'sound_enabled' => $state->sound_enabled,
        ]);
    }

    /**
     * Simpan satu sesi log AUX harian ke database & update state timer terbaru.
     */
    public function storeLog(Request $request): JsonResponse
    {
        $user = $request->user();
        $dateKey = $this->resolveDateKey($request->input('date_key'));

        $validated = $request->validate([
            'client_log_id' => 'nullable|string|max:64',
            'bucket_key' => 'required|string|max:64',
            'label' => 'required|string|max:120',
            'quota_minutes' => 'required|integer|min:1|max:360',
            'used_seconds' => 'required|integer|min:1|max:86400',
            'remaining_seconds' => 'required|integer|min:-86400|max:86400',
            'was_overtime' => 'nullable|boolean',
            'started_at_wib' => 'nullable|string|max:16',
            'ended_at_wib' => 'nullable|string|max:16',
            'buckets' => 'nullable|array|min:1|max:20',
        ]);

        $clientLogId = $validated['client_log_id'] ?? null;
        if ($clientLogId) {
            $existing = AgentAuxLog::query()
                ->where('user_id', $user->id)
                ->where('client_log_id', $clientLogId)
                ->first();
            if ($existing) {
                return response()->json([
                    'success' => true,
                    'duplicate' => true,
                    'log' => $existing,
                ]);
            }
        }

        $log = AgentAuxLog::create([
            'user_id' => $user->id,
            'client_log_id' => $clientLogId,
            'date_key' => $dateKey,
            'bucket_key' => $validated['bucket_key'],
            'label' => $validated['label'],
            'quota_minutes' => (int)$validated['quota_minutes'],
            'used_seconds' => (int)$validated['used_seconds'],
            'remaining_seconds' => (int)$validated['remaining_seconds'],
            'was_overtime' => (bool)($validated['was_overtime'] ?? false),
            'started_at_wib' => $validated['started_at_wib'] ?? null,
            'ended_at_wib' => $validated['ended_at_wib'] ?? null,
        ]);

        if (!empty($validated['buckets'])) {
            $buckets = $this->sanitizeBuckets($validated['buckets']);
            if (!empty($buckets)) {
                AgentAuxState::updateOrCreate(
                    ['user_id' => $user->id, 'date_key' => $dateKey],
                    ['buckets_json' => $buckets]
                );
            }
        }

        return response()->json([
            'success' => true,
            'log' => [
                'id' => $log->client_log_id ?: ('srv_' . $log->id),
                'server_id' => $log->id,
                'dateKey' => $log->date_key,
                'bucketKey' => $log->bucket_key,
                'label' => $log->label,
                'targetMinutes' => $log->quota_minutes,
                'actualSeconds' => $log->used_seconds,
                'remainingSeconds' => $log->remaining_seconds,
                'wasOvertime' => $log->was_overtime,
                'startTime' => $log->started_at_wib,
                'endTime' => $log->ended_at_wib,
            ],
        ], 201);
    }

    /**
     * Hapus satu entri log AUX milik user.
     */
    public function destroyLog(Request $request, string $logKey): JsonResponse
    {
        $user = $request->user();

        $query = AgentAuxLog::query()->where('user_id', $user->id);
        if (str_starts_with($logKey, 'srv_')) {
            $id = (int)substr($logKey, 4);
            $log = $query->where('id', $id)->first();
        } else {
            $log = $query->where(function ($q) use ($logKey) {
                $q->where('client_log_id', $logKey);
                if (is_numeric($logKey)) {
                    $q->orWhere('id', (int)$logKey);
                }
            })->first();
        }

        if (!$log) {
            return response()->json(['success' => true, 'deleted' => false]);
        }

        $log->delete();
        return response()->json(['success' => true, 'deleted' => true]);
    }

    /**
     * Reset / hapus log AUX harian untuk tanggal tertentu.
     */
    public function clearDay(Request $request): JsonResponse
    {
        $user = $request->user();
        $dateKey = $this->resolveDateKey($request->input('date_key'));

        AgentAuxLog::query()
            ->where('user_id', $user->id)
            ->where('date_key', $dateKey)
            ->delete();

        $stateRow = AgentAuxState::query()
            ->where('user_id', $user->id)
            ->where('date_key', $dateKey)
            ->first();

        if ($stateRow && is_array($stateRow->buckets_json)) {
            $resetBuckets = array_map(function ($b) {
                return array_merge($b, [
                    'status' => 'idle',
                    'startTimestamp' => null,
                    'pausedElapsedMs' => 0,
                    'loggedUsedSeconds' => 0,
                    'hasChimed' => false,
                ]);
            }, $this->sanitizeBuckets($stateRow->buckets_json));

            $stateRow->update([
                'buckets_json' => $resetBuckets,
                'push_sent_json' => [],
            ]);
        }

        return response()->json(['success' => true, 'date_key' => $dateKey]);
    }
}
