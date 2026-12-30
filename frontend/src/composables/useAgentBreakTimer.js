import { ref, computed } from 'vue';
import api from '../services/api';
import {
  getPushEnvironment,
  syncExistingSubscriptionIfGranted,
  enableWebPush,
  disableWebPush,
  sendTestPush,
  showLocalAuxNotification,
} from '../utils/auxWebPush';

export const AUX_TEMPLATES = [
  { key: 'makan_1', label: 'Makan Section 1', shortLabel: 'Makan S1', minutes: 45, desc: 'Istirahat makan sesi 1' },
  { key: 'makan_2', label: 'Makan Section 2', shortLabel: 'Makan S2', minutes: 30, desc: 'Istirahat makan sesi 2' },
  { key: 'toilet', label: 'Toilet', shortLabel: 'Toilet', minutes: 30, desc: 'Keperluan toilet' },
  { key: 'etc', label: 'Etc', shortLabel: 'Etc', minutes: 17, desc: 'Keperluan lain-lain' },
];

const STORAGE_PREFIX = 'agent_aux_multi_v3';

function createDefaultBuckets() {
  return AUX_TEMPLATES.map((tpl) => ({
    key: tpl.key,
    label: tpl.label,
    shortLabel: tpl.shortLabel,
    desc: tpl.desc,
    quotaMinutes: tpl.minutes,
    enabled: true,
    isDefault: true,
    status: 'idle', // 'idle' | 'running' | 'paused'
    startTimestamp: null,
    pausedElapsedMs: 0,
    loggedUsedSeconds: 0,
    hasWarned3m: false,
    hasChimed: false,
  }));
}

export function getWibDateKey(ts = Date.now()) {
  try {
    return new Intl.DateTimeFormat('en-CA', {
      timeZone: 'Asia/Jakarta',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
    }).format(new Date(ts));
  } catch {
    return new Date(ts + 7 * 3600 * 1000).toISOString().slice(0, 10);
  }
}

function readCookieAuth() {
  if (typeof document === 'undefined') return { hasToken: false, userId: null };
  try {
    const hasToken = /(?:^|;\s*)auth_token=([^;]+)/.test(document.cookie);
    const match = document.cookie.match(/(?:^|;\s*)auth_user=([^;]+)/);
    if (!match) return { hasToken, userId: null };
    const userObj = JSON.parse(decodeURIComponent(match[1]));
    return { hasToken, userId: userObj?.id || null };
  } catch {
    return { hasToken: false, userId: null };
  }
}

function getStorageKey(userScope = activeUserScope.value) {
  return `${STORAGE_PREFIX}_${userScope || 'guest'}`;
}

export function formatTimeClock(totalSec) {
  const abs = Math.max(0, Math.floor(Math.abs(Number(totalSec) || 0)));
  const hrs = Math.floor(abs / 3600);
  const mins = Math.floor((abs % 3600) / 60);
  const secs = abs % 60;
  const mm = String(mins).padStart(2, '0');
  const ss = String(secs).padStart(2, '0');
  if (hrs > 0) {
    return `${String(hrs).padStart(2, '0')}:${mm}:${ss}`;
  }
  return `${mm}:${ss}`;
}

export function formatAuxDurationText(totalSeconds) {
  const sec = Math.max(0, Math.floor(Math.abs(Number(totalSeconds) || 0)));
  const mins = Math.floor(sec / 60);
  const remSec = sec % 60;
  if (mins === 0) {
    return `${remSec} dtk`;
  }
  if (remSec === 0) {
    return `${mins} mnt`;
  }
  return `${mins} mnt ${remSec} dtk`;
}

// Singleton Shared State
const initialAuth = readCookieAuth();
const activeUserScope = ref(initialAuth.userId ? `u_${initialAuth.userId}` : 'guest');
const isModalOpen = ref(false);
const activeModalTab = ref('timers'); // 'timers' | 'setup' | 'logs'
const nowTick = ref(Date.now());
const buckets = ref(createDefaultBuckets());
const auxLogs = ref([]);
const availableLogDates = ref([getWibDateKey()]);
const selectedLogDate = ref(getWibDateKey());
const historicalLogs = ref([]);
const syncingServer = ref(false);
const lastSyncNote = ref('');
const soundEnabled = ref(
  typeof localStorage !== 'undefined' ? localStorage.getItem('agent_break_sound') !== 'false' : true
);

const pushSupported = ref(false);
const pushPermission = ref('default');
const pushSubscribed = ref(false);
const pushBusy = ref(false);
const pushMessage = ref('');
const pushNeedsIosInstall = ref(false);
const pushNeedsHttps = ref(false);

let tickerId = null;

function playWarningChime() {
  if (!soundEnabled.value || typeof window === 'undefined') return;
  try {
    const AudioCtx = window.AudioContext || window.webkitAudioContext;
    if (!AudioCtx) return;
    const ctx = new AudioCtx();
    const notes = [
      { freq: 659.25, start: 0, dur: 0.28 },
      { freq: 659.25, start: 0.22, dur: 0.35 },
    ];
    notes.forEach((n) => {
      const osc = ctx.createOscillator();
      const gain = ctx.createGain();
      osc.type = 'sine';
      osc.frequency.setValueAtTime(n.freq, ctx.currentTime + n.start);
      gain.gain.setValueAtTime(0, ctx.currentTime + n.start);
      gain.gain.linearRampToValueAtTime(0.16, ctx.currentTime + n.start + 0.03);
      gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + n.start + n.dur);
      osc.connect(gain);
      gain.connect(ctx.destination);
      osc.start(ctx.currentTime + n.start);
      osc.stop(ctx.currentTime + n.start + n.dur + 0.08);
    });
  } catch {
    // Web Audio tidak didukung / diblokir
  }
}

function playGentleChime() {
  if (!soundEnabled.value || typeof window === 'undefined') return;
  try {
    const AudioCtx = window.AudioContext || window.webkitAudioContext;
    if (!AudioCtx) return;
    const ctx = new AudioCtx();
    const notes = [
      { freq: 587.33, start: 0, dur: 0.55 },
      { freq: 880.0, start: 0.14, dur: 0.75 },
      { freq: 1174.66, start: 0.3, dur: 1.1 },
    ];
    notes.forEach((n) => {
      const osc = ctx.createOscillator();
      const gain = ctx.createGain();
      osc.type = 'sine';
      osc.frequency.setValueAtTime(n.freq, ctx.currentTime + n.start);
      gain.gain.setValueAtTime(0, ctx.currentTime + n.start);
      gain.gain.linearRampToValueAtTime(0.22, ctx.currentTime + n.start + 0.04);
      gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + n.start + n.dur);
      osc.connect(gain);
      gain.connect(ctx.destination);
      osc.start(ctx.currentTime + n.start);
      osc.stop(ctx.currentTime + n.start + n.dur + 0.1);
    });
  } catch (err) {
    console.warn('Web Audio tidak didukung / diblokir:', err);
  }
}

function normalizeBucketsList(rawList) {
  if (!Array.isArray(rawList) || rawList.length === 0) {
    return createDefaultBuckets();
  }
  const seen = new Set();
  const normalized = [];
  rawList.forEach((b) => {
    if (!b || !b.key || seen.has(b.key)) return;
    seen.add(b.key);
    normalized.push({
      key: String(b.key),
      label: String(b.label || 'AUX Custom').trim() || 'AUX Custom',
      shortLabel: String(b.shortLabel || b.label || 'AUX').trim(),
      desc: String(b.desc || 'Timer AUX'),
      quotaMinutes: Math.max(1, Math.min(360, Math.round(Number(b.quotaMinutes) || 15))),
      enabled: b.enabled !== false,
      isDefault: Boolean(b.isDefault),
      status: ['idle', 'running', 'paused'].includes(b.status) ? b.status : 'idle',
      startTimestamp: typeof b.startTimestamp === 'number' ? b.startTimestamp : null,
      pausedElapsedMs: Math.max(0, Number(b.pausedElapsedMs) || 0),
      loggedUsedSeconds: Math.max(0, Number(b.loggedUsedSeconds) || 0),
      hasWarned3m: Boolean(b.hasWarned3m),
      hasChimed: Boolean(b.hasChimed),
    });
  });
  return normalized.length ? normalized : createDefaultBuckets();
}

function computeBucketMetrics(b, now = nowTick.value) {
  const quotaMin = Math.max(1, Number(b.quotaMinutes) || 1);
  const quotaSec = quotaMin * 60;
  let activeMs = 0;
  if (b.status === 'running' && b.startTimestamp) {
    activeMs = Math.max(0, (Number(b.pausedElapsedMs) || 0) + (now - b.startTimestamp));
  } else if (b.status === 'paused') {
    activeMs = Math.max(0, Number(b.pausedElapsedMs) || 0);
  }
  const activeElapsedSeconds = Math.floor(activeMs / 1000);
  const loggedUsedSeconds = Math.max(0, Number(b.loggedUsedSeconds) || 0);
  const totalUsedSeconds = loggedUsedSeconds + activeElapsedSeconds;
  const remainingSeconds = quotaSec - totalUsedSeconds;
  const isOvertime = remainingSeconds < 0;
  const isWarning = !isOvertime && b.status !== 'idle' && remainingSeconds <= 180;
  const countdownFormatted = isOvertime
    ? `+${formatTimeClock(Math.abs(remainingSeconds))}`
    : formatTimeClock(remainingSeconds);

  let targetEndClockString = '';
  if (b.status === 'running' && b.startTimestamp) {
    const remainingBeforeActiveMs = (quotaSec - loggedUsedSeconds) * 1000 - (Number(b.pausedElapsedMs) || 0);
    const estEnd = b.startTimestamp + remainingBeforeActiveMs;
    try {
      targetEndClockString = new Date(estEnd).toLocaleTimeString('id-ID', {
        hour: '2-digit',
        minute: '2-digit',
        timeZone: 'Asia/Jakarta',
      });
    } catch {
      targetEndClockString = '';
    }
  }

  return {
    ...b,
    quotaMinutes: quotaMin,
    quotaSeconds: quotaSec,
    activeElapsedSeconds,
    loggedUsedSeconds,
    totalUsedSeconds,
    remainingSeconds,
    isOvertime,
    isWarning,
    countdownFormatted,
    activeElapsedFormatted: formatTimeClock(activeElapsedSeconds),
    usedText: loggedUsedSeconds + activeElapsedSeconds > 0
      ? formatAuxDurationText(totalUsedSeconds)
      : '0 mnt',
    remainingText: isOvertime
      ? `Overtime +${formatAuxDurationText(Math.abs(remainingSeconds))}`
      : formatAuxDurationText(remainingSeconds),
    progressPercent: Math.min(100, Math.max(0, Math.round((totalUsedSeconds / quotaSec) * 100))),
    targetEndClockString,
  };
}

function triggerLocalAuxAlert(milestone, metric) {
  const safeTag = `aux-status-${String(metric.key || 'aux').replace(/[^a-zA-Z0-9_-]/g, '_')}`;
  const remText = formatAuxDurationText(Math.max(0, metric.remainingSeconds));
  const endPart = metric.targetEndClockString ? ` (selesai ${metric.targetEndClockString} WIB)` : '';

  if (milestone === 'overtime') {
    showLocalAuxNotification({
      title: `Waktu AUX Habis: ${metric.label}`,
      body: `Kuota ${metric.quotaMinutes} menit telah selesai${endPart}. Segera klik Selesai & Catat AUX.`,
      tag: safeTag,
      renotify: true,
      requireInteraction: true,
      type: 'aux-overtime',
      url: '/agent-dashboard?aux=open',
    });
    return;
  }

  if (milestone === 'warn3m') {
    showLocalAuxNotification({
      title: `Sisa ${remText} AUX: ${metric.label}`,
      body: `Waktu AUX mendekati batas 3 menit terakhir${endPart}. Bersiap kembali bertugas.`,
      tag: safeTag,
      renotify: true,
      requireInteraction: true,
      type: 'aux-warning-3m',
      url: '/agent-dashboard?aux=open',
    });
  }
}

function checkChimesAndTick() {
  const now = Date.now();
  nowTick.value = now;
  let stateChanged = false;
  buckets.value.forEach((b) => {
    if (b.status !== 'running') return;
    const m = computeBucketMetrics(b, now);

    if (!b.hasWarned3m && m.remainingSeconds > 0 && m.remainingSeconds <= 180) {
      b.hasWarned3m = true;
      playWarningChime();
      triggerLocalAuxAlert('warn3m', m);
      stateChanged = true;
    }

    if (!b.hasChimed && m.remainingSeconds <= 0) {
      b.hasChimed = true;
      b.hasWarned3m = true;
      playGentleChime();
      triggerLocalAuxAlert('overtime', m);
      stateChanged = true;
    }
  });
  if (stateChanged) {
    persistLocalState();
  }
}

function ensureTicker() {
  const anyRunning = buckets.value.some((b) => b.status === 'running');
  if (anyRunning && !tickerId) {
    nowTick.value = Date.now();
    tickerId = setInterval(checkChimesAndTick, 1000);
  } else if (!anyRunning && tickerId) {
    clearInterval(tickerId);
    tickerId = null;
  }
}

function pruneTodayLogs(logs) {
  const todayKey = getWibDateKey();
  return (Array.isArray(logs) ? logs : []).filter((entry) => entry && entry.dateKey === todayKey);
}

function persistLocalState() {
  if (typeof localStorage === 'undefined') return;
  const todayKey = getWibDateKey();
  auxLogs.value = pruneTodayLogs(auxLogs.value);
  const payload = {
    dateKey: todayKey,
    buckets: buckets.value,
    auxLogs: auxLogs.value,
    soundEnabled: soundEnabled.value,
    updatedAt: Date.now(),
  };
  localStorage.setItem(getStorageKey(), JSON.stringify(payload));
}

function restoreLocalState() {
  if (tickerId) {
    clearInterval(tickerId);
    tickerId = null;
  }
  const todayKey = getWibDateKey();
  buckets.value = createDefaultBuckets();
  auxLogs.value = [];

  if (typeof localStorage === 'undefined') return;
  try {
    const raw = localStorage.getItem(getStorageKey());
    if (raw) {
      const parsed = JSON.parse(raw);
      const isSameDay = parsed.dateKey === todayKey;
      if (Array.isArray(parsed.buckets) && parsed.buckets.length) {
        buckets.value = normalizeBucketsList(parsed.buckets).map((b) => (
          isSameDay
            ? b
            : {
                ...b,
                status: 'idle',
                startTimestamp: null,
                pausedElapsedMs: 0,
                loggedUsedSeconds: 0,
                hasChimed: false,
              }
        ));
      }
      auxLogs.value = isSameDay ? pruneTodayLogs(parsed.auxLogs) : [];
      if (selectedLogDate.value === todayKey) {
        historicalLogs.value = auxLogs.value;
      }
      if (typeof parsed.soundEnabled === 'boolean') {
        soundEnabled.value = parsed.soundEnabled;
      }
    }
  } catch (err) {
    console.warn('Gagal memulihkan state AUX dari localStorage:', err);
  }
  ensureTicker();
}

restoreLocalState();

async function pushStateToServer() {
  const { hasToken } = readCookieAuth();
  if (!hasToken) return;
  try {
    await api.put('/aux-timer/state', {
      date_key: getWibDateKey(),
      buckets: buckets.value,
      sound_enabled: soundEnabled.value,
    });
  } catch {
    // Tetap berjalan lokal jika jaringan lambat / offline
  }
}

async function fetchServerAuxState(targetDate = null) {
  const { hasToken } = readCookieAuth();
  if (!hasToken) return;
  const todayKey = getWibDateKey();
  const reqDate = targetDate || todayKey;
  syncingServer.value = true;
  try {
    const { data } = await api.get('/aux-timer', { params: { date: reqDate } });
    if (!data?.success) return;

    if (Array.isArray(data.available_dates)) {
      availableLogDates.value = data.available_dates;
    }

    const mappedLogs = (Array.isArray(data.logs) ? data.logs : []).map((log) => ({
      ...log,
      durationLabel: formatAuxDurationText(log.actualSeconds),
      actualDurationFormatted: formatTimeClock(log.actualSeconds),
    }));

    if (reqDate === todayKey) {
      const serverHasActiveOrUsage =
        data.has_saved_state ||
        mappedLogs.length > 0 ||
        (Array.isArray(data.buckets) && data.buckets.length > 0);
      const localHasRunningOrLogs =
        buckets.value.some((b) => b.status !== 'idle' || (b.loggedUsedSeconds || 0) > 0) ||
        auxLogs.value.length > 0;

      if (data.has_saved_state || mappedLogs.length > 0 || !localHasRunningOrLogs) {
        if (serverHasActiveOrUsage) {
          buckets.value = normalizeBucketsList(data.buckets);
          auxLogs.value = mappedLogs;
          if (typeof data.sound_enabled === 'boolean') {
            soundEnabled.value = data.sound_enabled;
          }
          persistLocalState();
          ensureTicker();
        }
      } else {
        // Sinkronkan state lokal yang baru dimulai sebelum server terisi
        await pushStateToServer();
      }
      if (selectedLogDate.value === todayKey) {
        historicalLogs.value = auxLogs.value;
      }
    } else {
      historicalLogs.value = mappedLogs;
    }
    lastSyncNote.value = 'Tersinkron lintas perangkat (PC & Ponsel)';
  } catch {
    if (reqDate === todayKey && selectedLogDate.value === todayKey) {
      historicalLogs.value = auxLogs.value;
    }
  } finally {
    syncingServer.value = false;
  }
}

async function refreshPushStatus() {
  const env = getPushEnvironment();
  pushSupported.value = env.supported;
  pushPermission.value = env.permission;
  pushNeedsIosInstall.value = env.needsIosInstall;
  pushNeedsHttps.value = env.needsHttps;

  const { hasToken } = readCookieAuth();
  if (!hasToken || !env.supported) {
    pushSubscribed.value = false;
    return;
  }
  const syncRes = await syncExistingSubscriptionIfGranted(api);
  pushSubscribed.value = Boolean(syncRes.isSubscribed);
  pushPermission.value = getPushEnvironment().permission;
}

async function enablePhonePush() {
  pushBusy.value = true;
  pushMessage.value = '';
  try {
    const res = await enableWebPush(api);
    const env = getPushEnvironment();
    pushPermission.value = env.permission;
    pushSupported.value = env.supported;
    pushSubscribed.value = Boolean(res.ok);
    pushMessage.value = res.ok
      ? 'Notifikasi HP & layar kunci berhasil diaktifkan!'
      : (res.message || 'Gagal mengaktifkan notifikasi.');
  } finally {
    pushBusy.value = false;
    if (pushMessage.value) {
      setTimeout(() => { pushMessage.value = ''; }, 4500);
    }
  }
}

async function disablePhonePush() {
  pushBusy.value = true;
  pushMessage.value = '';
  try {
    const res = await disableWebPush(api);
    pushSubscribed.value = false;
    pushMessage.value = res.ok ? 'Notifikasi HP dinonaktifkan.' : 'Gagal menonaktifkan notifikasi.';
  } finally {
    pushBusy.value = false;
    if (pushMessage.value) {
      setTimeout(() => { pushMessage.value = ''; }, 3500);
    }
  }
}

async function testPhonePush() {
  pushBusy.value = true;
  pushMessage.value = '';
  try {
    const res = await sendTestPush(api);
    pushMessage.value = res.ok
      ? `Notif tes terkirim (${res.delivered} perangkat)! Cek bar notifikasi HP/PC Anda.`
      : (res.message || 'Gagal mengirim notifikasi tes.');
  } finally {
    pushBusy.value = false;
    if (pushMessage.value) {
      setTimeout(() => { pushMessage.value = ''; }, 4500);
    }
  }
}

function syncUserScope(userId) {
  const nextScope = userId ? `u_${userId}` : 'guest';
  if (nextScope !== activeUserScope.value) {
    activeUserScope.value = nextScope;
    restoreLocalState();
  }
  if (userId) {
    fetchServerAuxState();
    refreshPushStatus();
  } else {
    pushSubscribed.value = false;
  }
}

function openModal(initialTab = null) {
  if (initialTab && ['timers', 'setup', 'logs'].includes(initialTab)) {
    activeModalTab.value = initialTab;
  }
  isModalOpen.value = true;
  fetchServerAuxState();
}

function closeModal() {
  isModalOpen.value = false;
}

function toggleModal() {
  if (isModalOpen.value) {
    closeModal();
  } else {
    openModal();
  }
}

function setModalTab(tabName) {
  activeModalTab.value = tabName;
  if (tabName === 'logs') {
    fetchServerAuxState(selectedLogDate.value || getWibDateKey());
  }
}

function changeSelectedLogDate(dateKey) {
  selectedLogDate.value = dateKey || getWibDateKey();
  if (selectedLogDate.value === getWibDateKey()) {
    historicalLogs.value = auxLogs.value;
  }
  fetchServerAuxState(selectedLogDate.value);
}

// ─── Multi-Timer Operations Per Bucket ─────────────────────────────────────
function findBucket(bucketKey) {
  return buckets.value.find((b) => b.key === bucketKey);
}

function startBucket(bucketKey) {
  const b = findBucket(bucketKey);
  if (!b) return;
  const now = Date.now();
  if (b.status === 'idle') {
    b.pausedElapsedMs = 0;
  }
  b.startTimestamp = now;
  b.status = 'running';
  b.enabled = true;
  const m = computeBucketMetrics(b, now);
  b.hasWarned3m = m.remainingSeconds <= 180;
  b.hasChimed = m.remainingSeconds <= 0;

  ensureTicker();
  persistLocalState();
  pushStateToServer();
}

function pauseBucket(bucketKey) {
  const b = findBucket(bucketKey);
  if (!b || b.status !== 'running') return;
  const now = Date.now();
  b.pausedElapsedMs = Math.max(0, (Number(b.pausedElapsedMs) || 0) + (now - (b.startTimestamp || now)));
  b.startTimestamp = null;
  b.status = 'paused';
  ensureTicker();
  persistLocalState();
  pushStateToServer();
}

function resumeBucket(bucketKey) {
  const b = findBucket(bucketKey);
  if (!b || b.status !== 'paused') return;
  b.startTimestamp = Date.now();
  b.status = 'running';
  ensureTicker();
  persistLocalState();
  pushStateToServer();
}

async function finishBucket(bucketKey) {
  const b = findBucket(bucketKey);
  if (!b || b.status === 'idle') return;
  const now = Date.now();
  let sessionMs = Number(b.pausedElapsedMs) || 0;
  if (b.status === 'running' && b.startTimestamp) {
    sessionMs += Math.max(0, now - b.startTimestamp);
  }
  const actualSeconds = Math.max(1, Math.round(sessionMs / 1000));
  const newLoggedUsed = (Number(b.loggedUsedSeconds) || 0) + actualSeconds;
  const quotaSec = Math.max(1, Number(b.quotaMinutes) || 1) * 60;
  const remainingSecAfter = quotaSec - newLoggedUsed;

  const estStartTs = b.status === 'running' && b.startTimestamp
    ? now - sessionMs
    : now - actualSeconds * 1000;

  const timeStartStr = new Date(estStartTs).toLocaleTimeString('id-ID', {
    hour: '2-digit',
    minute: '2-digit',
    timeZone: 'Asia/Jakarta',
  });
  const timeEndStr = new Date(now).toLocaleTimeString('id-ID', {
    hour: '2-digit',
    minute: '2-digit',
    timeZone: 'Asia/Jakarta',
  });

  const todayKey = getWibDateKey(now);
  const clientLogId = `${now}_${b.key}_${Math.random().toString(36).slice(2, 6)}`;
  const record = {
    id: clientLogId,
    dateKey: todayKey,
    bucketKey: b.key,
    type: b.key,
    label: b.label,
    targetMinutes: b.quotaMinutes,
    actualSeconds,
    remainingSeconds: remainingSecAfter,
    durationLabel: formatAuxDurationText(actualSeconds),
    actualDurationFormatted: formatTimeClock(actualSeconds),
    startTime: timeStartStr,
    endTime: timeEndStr,
    wasOvertime: remainingSecAfter < 0,
  };

  b.loggedUsedSeconds = newLoggedUsed;
  b.status = 'idle';
  b.startTimestamp = null;
  b.pausedElapsedMs = 0;
  b.hasWarned3m = remainingSecAfter <= 180;
  b.hasChimed = remainingSecAfter <= 0;

  auxLogs.value = [record, ...pruneTodayLogs(auxLogs.value)];
  if (selectedLogDate.value === todayKey) {
    historicalLogs.value = auxLogs.value;
  }

  ensureTicker();
  persistLocalState();

  const { hasToken } = readCookieAuth();
  if (hasToken) {
    try {
      await api.post('/aux-timer/logs', {
        client_log_id: clientLogId,
        date_key: todayKey,
        bucket_key: b.key,
        label: b.label,
        quota_minutes: b.quotaMinutes,
        used_seconds: actualSeconds,
        remaining_seconds: remainingSecAfter,
        was_overtime: record.wasOvertime,
        started_at_wib: timeStartStr,
        ended_at_wib: timeEndStr,
        buckets: buckets.value,
      });
      if (!availableLogDates.value.includes(todayKey)) {
        availableLogDates.value = [todayKey, ...availableLogDates.value];
      }
    } catch {
      // tetap tersimpan lokal
    }
  }
}

function cancelBucket(bucketKey) {
  const b = findBucket(bucketKey);
  if (!b) return;
  b.status = 'idle';
  b.startTimestamp = null;
  b.pausedElapsedMs = 0;
  ensureTicker();
  persistLocalState();
  pushStateToServer();
}

function resetBucketQuota(bucketKey) {
  const b = findBucket(bucketKey);
  if (!b) return;
  b.status = 'idle';
  b.startTimestamp = null;
  b.pausedElapsedMs = 0;
  b.loggedUsedSeconds = 0;
  b.hasWarned3m = false;
  b.hasChimed = false;
  ensureTicker();
  persistLocalState();
  pushStateToServer();
}

// ─── Setup Configuration Methods ───────────────────────────────────────────
function toggleBucketEnabled(bucketKey) {
  const b = findBucket(bucketKey);
  if (!b) return;
  if (b.enabled && b.status !== 'idle') {
    pauseBucket(bucketKey);
  }
  b.enabled = !b.enabled;
  ensureTicker();
  persistLocalState();
  pushStateToServer();
}

function updateBucketQuota(bucketKey, minutes) {
  const b = findBucket(bucketKey);
  if (!b) return;
  const parsed = Math.max(1, Math.min(360, Math.round(Number(minutes) || 1)));
  b.quotaMinutes = parsed;
  const m = computeBucketMetrics(b);
  b.hasWarned3m = m.remainingSeconds <= 180;
  b.hasChimed = m.remainingSeconds <= 0;
  persistLocalState();
  pushStateToServer();
}

function addCustomBucket(label, minutes = 15) {
  const cleanLabel = String(label || '').trim().slice(0, 60);
  if (!cleanLabel) return null;
  const parsedMin = Math.max(1, Math.min(360, Math.round(Number(minutes) || 15)));
  const slug = cleanLabel.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '').slice(0, 24) || 'custom';
  const key = `${slug}_${Date.now().toString(36).slice(-4)}`;
  const newBucket = {
    key,
    label: cleanLabel,
    shortLabel: cleanLabel.length > 14 ? `${cleanLabel.slice(0, 12)}..` : cleanLabel,
    desc: `Timer AUX custom (${parsedMin} mnt)`,
    quotaMinutes: parsedMin,
    enabled: true,
    isDefault: false,
    status: 'idle',
    startTimestamp: null,
    pausedElapsedMs: 0,
    loggedUsedSeconds: 0,
    hasWarned3m: false,
    hasChimed: false,
  };
  buckets.value = [...buckets.value, newBucket];
  persistLocalState();
  pushStateToServer();
  return newBucket;
}

function removeCustomBucket(bucketKey) {
  const target = findBucket(bucketKey);
  if (!target || target.isDefault) return;
  buckets.value = buckets.value.filter((b) => b.key !== bucketKey);
  ensureTicker();
  persistLocalState();
  pushStateToServer();
}

function restoreDefaultSetup() {
  const usageMap = new Map(buckets.value.map((b) => [b.key, b]));
  buckets.value = createDefaultBuckets().map((def) => {
    const prev = usageMap.get(def.key);
    return prev
      ? { ...def, loggedUsedSeconds: prev.loggedUsedSeconds || 0, status: prev.status, startTimestamp: prev.startTimestamp, pausedElapsedMs: prev.pausedElapsedMs }
      : def;
  });
  ensureTicker();
  persistLocalState();
  pushStateToServer();
}

async function removeAuxLog(logId) {
  const todayKey = getWibDateKey();
  const target = auxLogs.value.find((e) => e.id === logId);
  if (target) {
    const b = findBucket(target.bucketKey || target.type);
    if (b) {
      b.loggedUsedSeconds = Math.max(0, (Number(b.loggedUsedSeconds) || 0) - (Number(target.actualSeconds) || 0));
      const m = computeBucketMetrics(b);
      b.hasWarned3m = m.remainingSeconds <= 180;
      b.hasChimed = m.remainingSeconds <= 0;
    }
    auxLogs.value = auxLogs.value.filter((e) => e.id !== logId);
  }
  if (selectedLogDate.value === todayKey) {
    historicalLogs.value = auxLogs.value;
  } else {
    historicalLogs.value = historicalLogs.value.filter((e) => e.id !== logId);
  }
  persistLocalState();

  const { hasToken } = readCookieAuth();
  if (hasToken) {
    try {
      await api.delete(`/aux-timer/logs/${encodeURIComponent(logId)}`);
      await pushStateToServer();
    } catch {
      // tetap konsisten lokal
    }
  }
}

async function clearTodayAuxLogs() {
  const todayKey = getWibDateKey();
  auxLogs.value = [];
  buckets.value.forEach((b) => {
    b.loggedUsedSeconds = 0;
    b.status = 'idle';
    b.startTimestamp = null;
    b.pausedElapsedMs = 0;
    b.hasWarned3m = false;
    b.hasChimed = false;
  });
  if (selectedLogDate.value === todayKey) {
    historicalLogs.value = [];
  }
  ensureTicker();
  persistLocalState();

  const { hasToken } = readCookieAuth();
  if (hasToken) {
    try {
      await api.post('/aux-timer/logs/clear', { date_key: todayKey });
    } catch {
      // ignore
    }
  }
}

function toggleSound() {
  soundEnabled.value = !soundEnabled.value;
  if (typeof localStorage !== 'undefined') {
    localStorage.setItem('agent_break_sound', String(soundEnabled.value));
  }
  pushStateToServer();
}

// ─── Backward-Compatible Helpers + Global Computeds ────────────────────────
const bucketViews = computed(() => {
  const tick = nowTick.value;
  return buckets.value.map((b) => computeBucketMetrics(b, tick));
});

const enabledBucketViews = computed(() => bucketViews.value.filter((b) => b.enabled));
const activeTimers = computed(() => bucketViews.value.filter((b) => b.status === 'running' || b.status === 'paused'));
const runningTimers = computed(() => bucketViews.value.filter((b) => b.status === 'running'));
const pausedTimers = computed(() => bucketViews.value.filter((b) => b.status === 'paused'));

const primaryActiveTimer = computed(() => {
  const running = runningTimers.value;
  if (running.length > 0) {
    return [...running].sort((a, b) => a.remainingSeconds - b.remainingSeconds)[0];
  }
  return pausedTimers.value[0] || null;
});

const isRunning = computed(() => activeTimers.value.length > 0);
const isPaused = computed(() => runningTimers.value.length === 0 && pausedTimers.value.length > 0);
const breakLabel = computed(() => primaryActiveTimer.value?.label || 'AUX');
const displayCountdown = computed(() => primaryActiveTimer.value?.countdownFormatted || '00:00');
const urgencyStatus = computed(() => {
  if (!primaryActiveTimer.value) return 'idle';
  if (primaryActiveTimer.value.isOvertime) return 'overtime';
  if (primaryActiveTimer.value.isWarning) return 'warning';
  if (primaryActiveTimer.value.status === 'paused') return 'paused';
  return 'normal';
});

const totalSetupQuotaMinutes = computed(() =>
  enabledBucketViews.value.reduce((sum, b) => sum + b.quotaMinutes, 0)
);
const totalSetupQuotaSeconds = computed(() => totalSetupQuotaMinutes.value * 60);
const totalSetupUsedSeconds = computed(() =>
  enabledBucketViews.value.reduce((sum, b) => sum + b.totalUsedSeconds, 0)
);
const totalSetupRemainingSeconds = computed(() =>
  totalSetupQuotaSeconds.value - totalSetupUsedSeconds.value
);

const totalSetupUsedDisplay = computed(() =>
  totalSetupUsedSeconds.value > 0 ? formatAuxDurationText(totalSetupUsedSeconds.value) : '0 mnt'
);
const totalSetupRemainingDisplay = computed(() => {
  const rem = totalSetupRemainingSeconds.value;
  if (rem < 0) return `Overtime +${formatAuxDurationText(Math.abs(rem))}`;
  return formatAuxDurationText(rem);
});

const todayAuxLogs = computed(() => pruneTodayLogs(auxLogs.value));
const totalAuxSecondsToday = computed(() =>
  todayAuxLogs.value.reduce((sum, entry) => sum + (Number(entry.actualSeconds) || 0), 0)
);
const totalAuxMinutesDisplay = computed(() =>
  totalSetupUsedSeconds.value > 0
    ? formatAuxDurationText(totalSetupUsedSeconds.value)
    : '0 mnt'
);
const liveTotalAuxMinutesDisplay = computed(() =>
  formatAuxDurationText(totalSetupUsedSeconds.value)
);

const titleSnippet = computed(() => {
  const p = primaryActiveTimer.value;
  if (!p) return '';
  if (p.isOvertime) return `${p.countdownFormatted} Overtime AUX`;
  const multiTag = runningTimers.value.length > 1 ? ` (${runningTimers.value.length} AUX)` : ' Sisa AUX';
  return `${p.countdownFormatted}${multiTag}`;
});

// Compat aliases for existing single-timer actions
function finishBreak() {
  if (primaryActiveTimer.value) {
    return finishBucket(primaryActiveTimer.value.key);
  }
}

export function useAgentBreakTimer() {
  return {
    AUX_TEMPLATES,
    getWibDateKey,
    isModalOpen,
    activeModalTab,
    openModal,
    closeModal,
    toggleModal,
    setModalTab,

    buckets: bucketViews,
    enabledBuckets: enabledBucketViews,
    activeTimers,
    runningTimers,
    pausedTimers,
    primaryActiveTimer,

    isRunning,
    isPaused,
    breakLabel,
    displayCountdown,
    urgencyStatus,
    titleSnippet,

    soundEnabled,
    pushSupported,
    pushPermission,
    pushSubscribed,
    pushBusy,
    pushMessage,
    pushNeedsIosInstall,
    pushNeedsHttps,
    syncingServer,
    lastSyncNote,
    auxLogs: todayAuxLogs,
    availableLogDates,
    selectedLogDate,
    historicalLogs,

    totalSetupQuotaMinutes,
    totalSetupQuotaSeconds,
    totalSetupUsedSeconds,
    totalSetupRemainingSeconds,
    totalSetupUsedDisplay,
    totalSetupRemainingDisplay,
    totalAuxSecondsToday,
    totalAuxMinutesDisplay,
    liveTotalAuxMinutesDisplay,

    syncUserScope,
    fetchServerAuxState,
    changeSelectedLogDate,
    startBucket,
    pauseBucket,
    resumeBucket,
    finishBucket,
    finishBreak,
    cancelBucket,
    resetBucketQuota,
    toggleBucketEnabled,
    updateBucketQuota,
    addCustomBucket,
    removeCustomBucket,
    restoreDefaultSetup,
    removeAuxLog,
    clearTodayAuxLogs,
    toggleSound,
    refreshPushStatus,
    enablePhonePush,
    disablePhonePush,
    testPhonePush,
    formatTime: formatTimeClock,
    formatAuxDurationText,
  };
}
