import { ref, computed } from 'vue';

export const AUX_TEMPLATES = [
  { key: 'makan_1', label: 'Makan Section 1', shortLabel: 'Makan S1', minutes: 45, desc: 'Istirahat makan sesi 1' },
  { key: 'makan_2', label: 'Makan Section 2', shortLabel: 'Makan S2', minutes: 30, desc: 'Istirahat makan sesi 2' },
  { key: 'toilet', label: 'Toilet', shortLabel: 'Toilet', minutes: 30, desc: 'Keperluan toilet' },
  { key: 'etc', label: 'Etc', shortLabel: 'Etc', minutes: 17, desc: 'Keperluan lain-lain' },
];

const STORAGE_PREFIX = 'agent_aux_timer_v2';

function getWibDateKey(ts = Date.now()) {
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

function readCookieUserId() {
  if (typeof document === 'undefined') return 'guest';
  try {
    const match = document.cookie.match(/(?:^|;\s*)auth_user=([^;]+)/);
    if (!match) return 'guest';
    const userObj = JSON.parse(decodeURIComponent(match[1]));
    return userObj?.id ? `u_${userObj.id}` : 'guest';
  } catch {
    return 'guest';
  }
}

function getStorageKey(userScope = activeUserScope.value) {
  return `${STORAGE_PREFIX}_${userScope || 'guest'}`;
}

// Shared singleton state for agent AUX countdown timer
const activeUserScope = ref(readCookieUserId());
const isModalOpen = ref(false);
const isRunning = ref(false);
const isPaused = ref(false);
const mode = ref('countdown'); // 'countdown' | 'stopwatch'
const breakType = ref('makan_1');
const breakLabel = ref('Makan Section 1');
const targetMinutes = ref(45);

// Timestamps and time values (in milliseconds)
const startTimestamp = ref(null);
const targetEndTime = ref(null);
const pausedRemainingMs = ref(0);
const elapsedMs = ref(0);
const remainingMs = ref(0);

// Sound alert preference
const soundEnabled = ref(
  typeof localStorage !== 'undefined' ? localStorage.getItem('agent_break_sound') !== 'false' : true
);

// Daily AUX logs & last completed record
const auxLogs = ref([]);
const lastBreakRecord = ref(null);

let intervalId = null;
let hasChimed = false;

// Audio Chime using Web Audio API (No external file needed)
function playGentleChime() {
  if (!soundEnabled.value || typeof window === 'undefined') return;
  try {
    const AudioCtx = window.AudioContext || window.webkitAudioContext;
    if (!AudioCtx) return;
    const ctx = new AudioCtx();

    const notes = [
      { freq: 587.33, start: 0, dur: 0.6 },
      { freq: 880.0, start: 0.15, dur: 0.8 },
      { freq: 1174.66, start: 0.35, dur: 1.2 },
    ];

    notes.forEach((note) => {
      const osc = ctx.createOscillator();
      const gain = ctx.createGain();
      osc.type = 'sine';
      osc.frequency.setValueAtTime(note.freq, ctx.currentTime + note.start);

      gain.gain.setValueAtTime(0, ctx.currentTime + note.start);
      gain.gain.linearRampToValueAtTime(0.22, ctx.currentTime + note.start + 0.04);
      gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + note.start + note.dur);

      osc.connect(gain);
      gain.connect(ctx.destination);

      osc.start(ctx.currentTime + note.start);
      osc.stop(ctx.currentTime + note.start + note.dur + 0.1);
    });
  } catch (err) {
    console.warn('Web Audio not supported or autoplay blocked:', err);
  }
}

// Format milliseconds to MM:SS or HH:MM:SS
function formatTime(ms) {
  const totalSeconds = Math.max(0, Math.floor(Math.abs(ms) / 1000));
  const hrs = Math.floor(totalSeconds / 3600);
  const mins = Math.floor((totalSeconds % 3600) / 60);
  const secs = totalSeconds % 60;

  const mm = String(mins).padStart(2, '0');
  const ss = String(secs).padStart(2, '0');

  if (hrs > 0) {
    const hh = String(hrs).padStart(2, '0');
    return `${hh}:${mm}:${ss}`;
  }
  return `${mm}:${ss}`;
}

export function formatAuxDurationText(totalSeconds) {
  const sec = Math.max(0, Math.floor(Number(totalSeconds) || 0));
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

// Tick calculations
function tick() {
  if (!isRunning.value) return;

  const now = Date.now();

  if (mode.value === 'countdown') {
    if (isPaused.value) {
      remainingMs.value = pausedRemainingMs.value;
      elapsedMs.value = (targetMinutes.value * 60 * 1000) - pausedRemainingMs.value;
    } else {
      const diff = targetEndTime.value - now;
      remainingMs.value = diff;
      elapsedMs.value = (targetMinutes.value * 60 * 1000) - diff;

      if (diff <= 0 && !hasChimed) {
        hasChimed = true;
        playGentleChime();
        persistState();
      }
    }
  } else {
    if (isPaused.value) {
      elapsedMs.value = pausedRemainingMs.value;
    } else {
      elapsedMs.value = now - startTimestamp.value;
    }
    remainingMs.value = 0;
  }
}

function startTicker() {
  if (!intervalId) {
    intervalId = setInterval(tick, 1000);
  }
  tick();
}

function stopTicker() {
  if (intervalId) {
    clearInterval(intervalId);
    intervalId = null;
  }
}

function pruneTodayLogs(logs) {
  const todayKey = getWibDateKey();
  return (Array.isArray(logs) ? logs : []).filter((entry) => entry && entry.dateKey === todayKey);
}

// Save state to localStorage for persistence
function persistState() {
  if (typeof localStorage === 'undefined') return;
  const cleanedLogs = pruneTodayLogs(auxLogs.value);
  auxLogs.value = cleanedLogs;

  const state = {
    isRunning: isRunning.value,
    isPaused: isPaused.value,
    mode: mode.value,
    breakType: breakType.value,
    breakLabel: breakLabel.value,
    targetMinutes: targetMinutes.value,
    startTimestamp: startTimestamp.value,
    targetEndTime: targetEndTime.value,
    pausedRemainingMs: pausedRemainingMs.value,
    hasChimed,
    auxLogs: cleanedLogs,
    lastBreakRecord: lastBreakRecord.value,
  };
  localStorage.setItem(getStorageKey(), JSON.stringify(state));
}

// Load state from localStorage on init / user scope switch
function restoreState() {
  stopTicker();
  isRunning.value = false;
  isPaused.value = false;
  hasChimed = false;
  auxLogs.value = [];
  lastBreakRecord.value = null;
  elapsedMs.value = 0;
  remainingMs.value = 0;

  if (typeof localStorage === 'undefined') return;
  try {
    const raw = localStorage.getItem(getStorageKey());
    if (raw) {
      const state = JSON.parse(raw);
      isRunning.value = !!state.isRunning;
      isPaused.value = !!state.isPaused;
      mode.value = state.mode || 'countdown';
      breakType.value = state.breakType || 'makan_1';
      breakLabel.value = state.breakLabel || 'Makan Section 1';
      targetMinutes.value = Number(state.targetMinutes) || 45;
      startTimestamp.value = state.startTimestamp || null;
      targetEndTime.value = state.targetEndTime || null;
      pausedRemainingMs.value = state.pausedRemainingMs || 0;
      hasChimed = !!state.hasChimed;
      auxLogs.value = pruneTodayLogs(state.auxLogs);
      lastBreakRecord.value = state.lastBreakRecord && state.lastBreakRecord.dateKey === getWibDateKey()
        ? state.lastBreakRecord
        : (auxLogs.value[0] || null);

      if (isRunning.value) {
        startTicker();
      }
    }
  } catch (err) {
    console.error('Failed to restore AUX timer state:', err);
  }
}

restoreState();

function syncUserScope(userId) {
  const nextScope = userId ? `u_${userId}` : readCookieUserId();
  if (nextScope !== activeUserScope.value) {
    activeUserScope.value = nextScope;
    restoreState();
  }
}

function openModal() {
  isModalOpen.value = true;
}

function closeModal() {
  isModalOpen.value = false;
}

function toggleModal() {
  isModalOpen.value = !isModalOpen.value;
}

/**
 * Start a break / AUX countdown
 */
function startBreak(minutes = 45, label = 'Makan Section 1', type = 'makan_1') {
  const parsedMin = Math.max(1, Math.min(240, Math.round(Number(minutes) || 1)));
  const now = Date.now();
  mode.value = 'countdown';
  targetMinutes.value = parsedMin;
  breakLabel.value = label;
  breakType.value = type;
  startTimestamp.value = now;
  targetEndTime.value = now + (parsedMin * 60 * 1000);
  isPaused.value = false;
  isRunning.value = true;
  hasChimed = false;
  pausedRemainingMs.value = 0;

  startTicker();
  persistState();
}

function startAuxTemplate(templateKey, customMinutes = null) {
  const preset = AUX_TEMPLATES.find((t) => t.key === templateKey);
  if (preset) {
    startBreak(preset.minutes, preset.label, preset.key);
    return;
  }
  const mins = Math.max(1, Math.min(240, Math.round(Number(customMinutes) || 15)));
  startBreak(mins, `Custom (${mins} Menit)`, 'custom');
}

/**
 * Start a free count-up stopwatch
 */
function startStopwatch(label = 'Stopwatch AUX') {
  const now = Date.now();
  mode.value = 'stopwatch';
  targetMinutes.value = 0;
  breakLabel.value = label;
  breakType.value = 'stopwatch';
  startTimestamp.value = now;
  targetEndTime.value = null;
  isPaused.value = false;
  isRunning.value = true;
  hasChimed = false;
  pausedRemainingMs.value = 0;

  startTicker();
  persistState();
}

/**
 * Pause running timer (preserves overtime delta safely)
 */
function pauseBreak() {
  if (!isRunning.value || isPaused.value) return;
  const now = Date.now();
  isPaused.value = true;
  if (mode.value === 'countdown') {
    pausedRemainingMs.value = targetEndTime.value - now;
  } else {
    pausedRemainingMs.value = now - startTimestamp.value;
  }
  tick();
  persistState();
}

/**
 * Resume paused timer
 */
function resumeBreak() {
  if (!isRunning.value || !isPaused.value) return;
  const now = Date.now();
  isPaused.value = false;
  if (mode.value === 'countdown') {
    targetEndTime.value = now + pausedRemainingMs.value;
    pausedRemainingMs.value = 0;
  } else {
    startTimestamp.value = now - pausedRemainingMs.value;
    pausedRemainingMs.value = 0;
  }
  tick();
  persistState();
}

/**
 * Finish AUX and append to daily log
 */
function finishBreak() {
  if (!isRunning.value) return;

  const now = Date.now();
  const actualDurationMs = mode.value === 'countdown'
    ? (isPaused.value ? (targetMinutes.value * 60 * 1000) - pausedRemainingMs.value : now - startTimestamp.value)
    : (isPaused.value ? pausedRemainingMs.value : now - startTimestamp.value);

  const safeMs = Math.max(0, actualDurationMs);
  const actualSeconds = Math.max(1, Math.round(safeMs / 1000));
  const durationMinutes = Number((actualSeconds / 60).toFixed(2));

  const timeStartStr = new Date(startTimestamp.value || now).toLocaleTimeString('id-ID', {
    hour: '2-digit',
    minute: '2-digit',
    timeZone: 'Asia/Jakarta',
  });
  const timeEndStr = new Date(now).toLocaleTimeString('id-ID', {
    hour: '2-digit',
    minute: '2-digit',
    timeZone: 'Asia/Jakarta',
  });

  const record = {
    id: `${now}_${Math.random().toString(36).slice(2, 7)}`,
    label: breakLabel.value,
    type: breakType.value,
    targetMinutes: targetMinutes.value,
    actualSeconds,
    durationMinutes,
    durationLabel: formatAuxDurationText(actualSeconds),
    actualDurationFormatted: formatTime(safeMs),
    startTime: timeStartStr,
    endTime: timeEndStr,
    dateKey: getWibDateKey(now),
    date: new Date(now).toLocaleDateString('id-ID', {
      day: 'numeric',
      month: 'short',
      timeZone: 'Asia/Jakarta',
    }),
    wasOvertime: mode.value === 'countdown' && safeMs > (targetMinutes.value * 60 * 1000),
  };

  lastBreakRecord.value = record;
  auxLogs.value = [record, ...pruneTodayLogs(auxLogs.value)];

  isRunning.value = false;
  isPaused.value = false;
  hasChimed = false;
  elapsedMs.value = 0;
  remainingMs.value = 0;
  stopTicker();
  persistState();
}

/**
 * Cancel current timer without recording
 */
function cancelBreak() {
  isRunning.value = false;
  isPaused.value = false;
  hasChimed = false;
  elapsedMs.value = 0;
  remainingMs.value = 0;
  stopTicker();
  persistState();
}

function removeAuxLog(logId) {
  auxLogs.value = pruneTodayLogs(auxLogs.value).filter((entry) => entry.id !== logId);
  lastBreakRecord.value = auxLogs.value[0] || null;
  persistState();
}

function clearTodayAuxLogs() {
  auxLogs.value = [];
  lastBreakRecord.value = null;
  persistState();
}

function toggleSound() {
  soundEnabled.value = !soundEnabled.value;
  if (typeof localStorage !== 'undefined') {
    localStorage.setItem('agent_break_sound', String(soundEnabled.value));
  }
}

// Computed displays
const formattedRemaining = computed(() => {
  if (mode.value === 'stopwatch') {
    return formatTime(elapsedMs.value);
  }
  return formatTime(remainingMs.value);
});

const isOvertime = computed(() => {
  return mode.value === 'countdown' && isRunning.value && remainingMs.value < 0;
});

const overtimeFormatted = computed(() => {
  if (!isOvertime.value) return '';
  return '+' + formatTime(Math.abs(remainingMs.value));
});

const displayCountdown = computed(() => {
  if (isOvertime.value) return overtimeFormatted.value;
  return formattedRemaining.value;
});

const formattedElapsed = computed(() => {
  return formatTime(elapsedMs.value);
});

const targetEndClockString = computed(() => {
  if (!isRunning.value || mode.value !== 'countdown' || !targetEndTime.value) return '';
  const refTs = isPaused.value ? Date.now() + pausedRemainingMs.value : targetEndTime.value;
  return new Date(refTs).toLocaleTimeString('id-ID', {
    hour: '2-digit',
    minute: '2-digit',
    timeZone: 'Asia/Jakarta',
  });
});

// Progress percentage (0 to 100)
const progressPercent = computed(() => {
  if (mode.value === 'stopwatch') return 100;
  if (!targetMinutes.value) return 0;
  const totalMs = targetMinutes.value * 60 * 1000;
  if (totalMs <= 0) return 0;
  const p = (elapsedMs.value / totalMs) * 100;
  return Math.min(100, Math.max(0, Math.round(p)));
});

// Urgency badge: 'idle' | 'normal' | 'warning' (< 2 mins) | 'overtime' | 'stopwatch'
const urgencyStatus = computed(() => {
  if (!isRunning.value) return 'idle';
  if (mode.value === 'stopwatch') return 'stopwatch';
  if (isOvertime.value) return 'overtime';
  if (remainingMs.value <= 2 * 60 * 1000) return 'warning';
  return 'normal';
});

const todayAuxLogs = computed(() => pruneTodayLogs(auxLogs.value));

const totalAuxSecondsToday = computed(() => {
  return todayAuxLogs.value.reduce((sum, entry) => sum + (Number(entry.actualSeconds) || 0), 0);
});

const liveSessionSeconds = computed(() => {
  if (!isRunning.value) return 0;
  return Math.max(0, Math.floor(Math.max(0, elapsedMs.value) / 1000));
});

const liveTotalAuxSecondsToday = computed(() => {
  return totalAuxSecondsToday.value + liveSessionSeconds.value;
});

const totalAuxMinutesWhole = computed(() => Math.floor(totalAuxSecondsToday.value / 60));
const totalAuxMinutesDisplay = computed(() => formatAuxDurationText(totalAuxSecondsToday.value));
const liveTotalAuxMinutesDisplay = computed(() => formatAuxDurationText(liveTotalAuxSecondsToday.value));

const auxBreakdownByTemplate = computed(() => {
  const map = new Map();
  AUX_TEMPLATES.forEach((tpl) => {
    map.set(tpl.key, {
      key: tpl.key,
      label: tpl.label,
      shortLabel: tpl.shortLabel,
      count: 0,
      seconds: 0,
    });
  });

  todayAuxLogs.value.forEach((entry) => {
    const k = map.has(entry.type) ? entry.type : 'other';
    if (!map.has(k)) {
      map.set(k, {
        key: k,
        label: entry.label || 'Custom',
        shortLabel: 'Custom',
        count: 0,
        seconds: 0,
      });
    }
    const bucket = map.get(k);
    bucket.count += 1;
    bucket.seconds += Number(entry.actualSeconds) || 0;
  });

  return Array.from(map.values()).map((b) => ({
    ...b,
    minutesWhole: Math.floor(b.seconds / 60),
    durationText: b.seconds > 0 ? formatAuxDurationText(b.seconds) : '0 mnt',
  }));
});

// Short string suitable for browser tab title
const titleSnippet = computed(() => {
  if (!isRunning.value) return '';
  if (mode.value === 'stopwatch') {
    return `${formattedElapsed.value} AUX`;
  }
  if (isOvertime.value) {
    return `${overtimeFormatted.value} Overtime AUX`;
  }
  return `${formattedRemaining.value} Sisa AUX`;
});

export function useAgentBreakTimer() {
  return {
    // Constants
    AUX_TEMPLATES,

    // Modal state
    isModalOpen,
    openModal,
    closeModal,
    toggleModal,

    // State
    isRunning,
    isPaused,
    mode,
    breakType,
    breakLabel,
    targetMinutes,
    remainingMs,
    elapsedMs,
    soundEnabled,
    auxLogs: todayAuxLogs,
    lastBreakRecord,

    // Computeds
    formattedRemaining,
    formattedElapsed,
    displayCountdown,
    targetEndClockString,
    isOvertime,
    overtimeFormatted,
    progressPercent,
    urgencyStatus,
    titleSnippet,
    totalAuxSecondsToday,
    liveTotalAuxSecondsToday,
    totalAuxMinutesWhole,
    totalAuxMinutesDisplay,
    liveTotalAuxMinutesDisplay,
    auxBreakdownByTemplate,

    // Methods
    syncUserScope,
    startBreak,
    startAuxTemplate,
    startStopwatch,
    pauseBreak,
    resumeBreak,
    finishBreak,
    cancelBreak,
    removeAuxLog,
    clearTodayAuxLogs,
    toggleSound,
    playGentleChime,
    formatTime,
    formatAuxDurationText,
  };
}
