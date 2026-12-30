<script setup>
import { ref, computed, onMounted, onBeforeUnmount, watch } from 'vue';
import { useAgentBreakTimer, formatAuxDurationText, getWibDateKey } from '../composables/useAgentBreakTimer';

const timer = useAgentBreakTimer();
const newCustomName = ref('');
const newCustomMinutes = ref(15);
const copiedNotice = ref('');

const displayedLogs = computed(() => {
  if (timer.selectedLogDate.value === getWibDateKey()) {
    return timer.auxLogs.value;
  }
  return timer.historicalLogs.value || [];
});

const displayedLogTotalSeconds = computed(() =>
  displayedLogs.value.reduce((sum, item) => sum + (Number(item.actualSeconds) || 0), 0)
);

function handleAddCustomBucket() {
  const name = newCustomName.value.trim();
  if (!name) return;
  const mins = Math.max(1, Math.min(360, Math.round(Number(newCustomMinutes.value) || 15)));
  timer.addCustomBucket(name, mins);
  newCustomName.value = '';
  newCustomMinutes.value = 15;
}

async function copyDailyReport() {
  const dateLabel = timer.selectedLogDate.value || getWibDateKey();
  const lines = [
    `REKAP AUX HARIAN (${dateLabel})`,
    `Setup Kuota: ${timer.totalSetupQuotaMinutes.value} menit`,
    `Sudah Terpakai: ${formatAuxDurationText(displayedLogTotalSeconds.value)}`,
  ];
  if (dateLabel === getWibDateKey()) {
    lines.push(`Sisa AUX Hari Ini: ${timer.totalSetupRemainingDisplay.value}`);
  }
  lines.push('');
  if (displayedLogs.value.length === 0) {
    lines.push('(Belum ada sesi tercatat)');
  } else {
    displayedLogs.value.forEach((log, idx) => {
      const remPart = typeof log.remainingSeconds === 'number'
        ? (log.remainingSeconds < 0
            ? `Overtime +${formatAuxDurationText(Math.abs(log.remainingSeconds))}`
            : `Sisa ${formatAuxDurationText(log.remainingSeconds)}`)
        : '';
      lines.push(
        `${idx + 1}. ${log.label} (${log.startTime || '-'} - ${log.endTime || '-'} WIB) -> Terpakai ${formatAuxDurationText(log.actualSeconds)}${remPart ? ` | ${remPart}` : ''}`
      );
    });
  }

  try {
    await navigator.clipboard.writeText(lines.join('\n'));
    copiedNotice.value = 'Rekap disalin!';
    setTimeout(() => { copiedNotice.value = ''; }, 2200);
  } catch {
    copiedNotice.value = 'Gagal menyalin';
    setTimeout(() => { copiedNotice.value = ''; }, 2200);
  }
}

function downloadDailyCsv() {
  const dateLabel = timer.selectedLogDate.value || getWibDateKey();
  const header = ['Tanggal', 'Kategori AUX', 'Kuota (Menit)', 'Mulai WIB', 'Selesai WIB', 'Terpakai (Detik)', 'Sisa (Detik)', 'Overtime'];
  const rows = displayedLogs.value.map((log) => [
    log.dateKey || dateLabel,
    `"${String(log.label || '').replace(/"/g, '""')}"`,
    log.targetMinutes || 0,
    log.startTime || '',
    log.endTime || '',
    log.actualSeconds || 0,
    log.remainingSeconds ?? 0,
    log.wasOvertime ? 'YA' : 'TIDAK',
  ]);
  const csv = [header.join(','), ...rows.map((r) => r.join(','))].join('\n');
  const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = `Log_AUX_${dateLabel}.csv`;
  a.click();
  URL.revokeObjectURL(url);
}

function formatDateOptionLabel(dateKey) {
  const today = getWibDateKey();
  if (dateKey === today) return `Hari Ini (${dateKey})`;
  return dateKey;
}

function handleEscape(e) {
  if (e.key === 'Escape' && timer.isModalOpen.value) {
    timer.closeModal();
  }
}

onMounted(() => {
  window.addEventListener('keydown', handleEscape);
});

onBeforeUnmount(() => {
  window.removeEventListener('keydown', handleEscape);
  if (typeof document !== 'undefined') {
    document.body.style.overflow = '';
  }
});

watch(
  () => timer.isModalOpen.value,
  (opened) => {
    if (typeof document !== 'undefined') {
      document.body.style.overflow = opened ? 'hidden' : '';
    }
    if (opened) {
      timer.refreshPushStatus();
    }
  }
);
</script>

<template>
  <Teleport to="body">
    <Transition name="aux-modal-fade">
      <div
        v-if="timer.isModalOpen.value"
        class="aux-modal-backdrop"
        @click.self="timer.closeModal()"
        role="dialog"
        aria-modal="true"
        aria-labelledby="auxModalTitle"
      >
        <div class="aux-modal-card">
          <!-- Sticky Header -->
          <div class="aux-modal-head">
            <div class="aux-head-left">
              <span class="aux-head-icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                  <circle cx="12" cy="13" r="8"></circle>
                  <path d="M12 9v4l2.5 2.5"></path>
                  <path d="M5 3L2 6"></path>
                  <path d="M22 6l-3-3"></path>
                  <line x1="10" y1="2" x2="14" y2="2"></line>
                </svg>
              </span>
              <div class="aux-head-text-col">
                <h3 id="auxModalTitle" class="aux-modal-title">Multi-Timer &amp; Monitor AUX</h3>
                <p class="aux-modal-sub">
                  {{ timer.runningTimers.value.length > 0
                    ? `${timer.runningTimers.value.length} timer aktif berjalan`
                    : 'Setup kuota AUX, pantau sisa & log harian' }}
                </p>
              </div>
            </div>

            <div class="aux-head-actions">
              <button
                type="button"
                class="aux-icon-btn aux-push-bell-btn"
                :class="{
                  'is-push-on': timer.pushSubscribed.value,
                  'is-muted': !timer.pushSubscribed.value,
                }"
                :disabled="timer.pushBusy.value || !timer.pushSupported.value"
                @click="timer.pushSubscribed.value ? timer.disablePhonePush() : timer.enablePhonePush()"
                :title="timer.pushSubscribed.value ? 'Notif HP & Layar Kunci Aktif (klik untuk nonaktifkan)' : 'Aktifkan Notif Layar Kunci HP (Alert 3 mnt)'"
                aria-label="Toggle Notifikasi HP AUX"
              >
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                  <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                </svg>
                <span v-if="timer.pushSubscribed.value" class="aux-bell-dot" aria-hidden="true"></span>
              </button>
              <button
                type="button"
                class="aux-icon-btn"
                :class="{ 'is-muted': !timer.soundEnabled.value }"
                @click="timer.toggleSound()"
                :title="timer.soundEnabled.value ? 'Matikan suara alarm selesai' : 'Aktifkan suara alarm selesai'"
                aria-label="Toggle suara alarm AUX"
              >
                <svg v-if="timer.soundEnabled.value" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                  <polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"></polygon>
                  <path d="M15.54 8.46a5 5 0 0 1 0 7.07"></path>
                  <path d="M19.07 4.93a10 10 0 0 1 0 14.14"></path>
                </svg>
                <svg v-else width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                  <polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"></polygon>
                  <line x1="23" y1="9" x2="17" y2="15"></line>
                  <line x1="17" y1="9" x2="23" y2="15"></line>
                </svg>
              </button>
              <button
                type="button"
                class="aux-close-btn"
                @click="timer.closeModal()"
                title="Tutup popup (timer tetap berjalan & dapat dimonitor)"
                aria-label="Tutup popup Stopwatch AUX"
              >
                &times;
              </button>
            </div>
          </div>

          <!-- Pinned Global Balance Strip + Segmented Tabs (Selalu Terlihat di Mobile & Desktop) -->
          <div class="aux-sticky-top">
            <div class="aux-balance-grid">
              <div class="aux-bal-card is-quota">
                <span class="bal-lbl">Kuota AUX</span>
                <strong class="bal-val">{{ timer.totalSetupQuotaMinutes.value }} mnt</strong>
              </div>
              <div class="aux-bal-card is-used">
                <span class="bal-lbl">Terpakai</span>
                <strong class="bal-val">{{ timer.totalSetupUsedDisplay.value }}</strong>
              </div>
              <div
                class="aux-bal-card is-rem"
                :class="{
                  'is-overtime': timer.totalSetupRemainingSeconds.value < 0,
                  'is-warning': timer.totalSetupRemainingSeconds.value >= 0 && timer.totalSetupRemainingSeconds.value <= 180,
                }"
              >
                <span class="bal-lbl">Sisa AUX</span>
                <strong class="bal-val">{{ timer.totalSetupRemainingDisplay.value }}</strong>
              </div>
            </div>

            <div class="aux-seg-tabs" role="tablist">
              <button
                type="button"
                role="tab"
                class="aux-seg-btn"
                :class="{ active: timer.activeModalTab.value === 'timers' }"
                @click="timer.setModalTab('timers')"
              >
                <span>Multi Timer</span>
                <span v-if="timer.activeTimers.value.length > 0" class="seg-badge is-live">
                  {{ timer.activeTimers.value.length }}
                </span>
              </button>
              <button
                type="button"
                role="tab"
                class="aux-seg-btn"
                :class="{ active: timer.activeModalTab.value === 'setup' }"
                @click="timer.setModalTab('setup')"
              >
                <span>Setup AUX</span>
                <span class="seg-badge">{{ timer.enabledBuckets.value.length }}</span>
              </button>
              <button
                type="button"
                role="tab"
                class="aux-seg-btn"
                :class="{ active: timer.activeModalTab.value === 'logs' }"
                @click="timer.setModalTab('logs')"
              >
                <span>Log Harian</span>
                <span class="seg-badge">{{ timer.auxLogs.value.length }}</span>
              </button>
            </div>
          </div>

          <!-- Scrollable Content Body -->
          <div class="aux-modal-scroll-area">
            <!-- ─── TAB 1: MULTI TIMER AUX ─── -->
            <div v-if="timer.activeModalTab.value === 'timers'" class="aux-tab-pane">
              <!-- Panel Status Notifikasi HP & Layar Kunci -->
              <div
                class="aux-push-strip"
                :class="{
                  'is-active': timer.pushSubscribed.value,
                  'is-blocked': timer.pushPermission.value === 'denied' || timer.pushNeedsHttps.value || timer.pushNeedsIosInstall.value,
                }"
              >
                <div class="aps-info">
                  <span
                    class="aps-dot"
                    :class="timer.pushSubscribed.value ? 'dot-on' : 'dot-off'"
                    aria-hidden="true"
                  ></span>
                  <div class="aps-text-col">
                    <strong class="aps-title">
                      <template v-if="timer.pushSubscribed.value">
                        Notif HP &amp; Layar Kunci Aktif
                      </template>
                      <template v-else-if="timer.pushNeedsIosInstall.value">
                        iPhone: Tambah ke Layar Utama dulu
                      </template>
                      <template v-else-if="timer.pushNeedsHttps.value">
                        Butuh HTTPS untuk Notif HP
                      </template>
                      <template v-else-if="timer.pushPermission.value === 'denied'">
                        Izin Notifikasi Browser Diblokir
                      </template>
                      <template v-else>
                        Notif Layar HP Nonaktif
                      </template>
                    </strong>
                    <span class="aps-sub">
                      <template v-if="timer.pushMessage.value">
                        {{ timer.pushMessage.value }}
                      </template>
                      <template v-else-if="timer.pushSubscribed.value">
                        Alert push otomatis saat AUX sisa 3 menit &amp; habis
                      </template>
                      <template v-else-if="timer.pushNeedsIosInstall.value">
                        Tap Share lalu Add to Home Screen di Safari agar notifikasi masuk iOS
                      </template>
                      <template v-else-if="timer.pushPermission.value === 'denied'">
                        Buka Site Settings di ikon gembok address bar lalu pilih Allow Notifications
                      </template>
                      <template v-else>
                        Aktifkan agar alarm sisa 3 mnt muncul di notifikasi HP saat layar mati
                      </template>
                    </span>
                  </div>
                </div>

                <div v-if="timer.pushSupported.value" class="aps-actions">
                  <template v-if="timer.pushSubscribed.value">
                    <button
                      type="button"
                      class="aps-btn aps-btn-test"
                      :disabled="timer.pushBusy.value"
                      @click="timer.testPhonePush()"
                    >
                      {{ timer.pushBusy.value ? '...' : 'Tes' }}
                    </button>
                    <button
                      type="button"
                      class="aps-btn aps-btn-off"
                      :disabled="timer.pushBusy.value"
                      @click="timer.disablePhonePush()"
                    >
                      Off
                    </button>
                  </template>
                  <button
                    v-else-if="timer.pushPermission.value !== 'denied'"
                    type="button"
                    class="aps-btn aps-btn-on"
                    :disabled="timer.pushBusy.value"
                    @click="timer.enablePhonePush()"
                  >
                    {{ timer.pushBusy.value ? 'Mengaktifkan...' : 'Aktifkan Notif HP' }}
                  </button>
                </div>
              </div>

              <div v-if="timer.enabledBuckets.value.length === 0" class="aux-empty-setup">
                <p>Belum ada template AUX yang diaktifkan.</p>
                <button type="button" class="aux-primary-sm" @click="timer.setModalTab('setup')">
                  Buka Setup AUX
                </button>
              </div>

              <div v-else class="aux-multi-list">
                <div
                  v-for="b in timer.enabledBuckets.value"
                  :key="'mt-' + b.key"
                  class="aux-timer-card"
                  :class="{
                    'is-running': b.status === 'running',
                    'is-paused': b.status === 'paused',
                    'is-warning': b.isWarning,
                    'is-overtime': b.isOvertime,
                  }"
                >
                  <div class="atc-top">
                    <div class="atc-title-wrap">
                      <span class="atc-name">{{ b.label }}</span>
                      <span class="atc-quota-tag">{{ b.quotaMinutes }} mnt</span>
                    </div>
                    <div class="atc-status-wrap">
                      <span
                        class="atc-status-pill"
                        :class="{
                          'st-running': b.status === 'running' && !b.isWarning && !b.isOvertime,
                          'st-paused': b.status === 'paused',
                          'st-warning': b.isWarning,
                          'st-overtime': b.isOvertime,
                        }"
                      >
                        <span v-if="b.status === 'running'" class="aux-live-dot"></span>
                        <template v-if="b.isOvertime">Overtime</template>
                        <template v-else-if="b.status === 'running'">Berjalan</template>
                        <template v-else-if="b.status === 'paused'">Dijeda</template>
                        <template v-else-if="b.totalUsedSeconds > 0">Tersisa</template>
                        <template v-else>Siap</template>
                      </span>

                      <button
                        v-if="b.totalUsedSeconds > 0 && b.status === 'idle'"
                        type="button"
                        class="atc-reset-btn"
                        @click="timer.resetBucketQuota(b.key)"
                        title="Reset pemakaian sesi ini ke kuota penuh"
                        aria-label="Reset kuota timer ini"
                      >
                        &#8634;
                      </button>
                    </div>
                  </div>

                  <div class="atc-mid">
                    <div class="atc-digits-col">
                      <div class="atc-digits" :class="{ 'is-overtime': b.isOvertime, 'is-warning': b.isWarning }">
                        {{ b.countdownFormatted }}
                      </div>
                      <span v-if="b.status === 'running' && b.targetEndClockString" class="atc-end-clock">
                        Habis pkl {{ b.targetEndClockString }} WIB
                      </span>
                    </div>

                    <div class="atc-metrics-col">
                      <div class="atc-metric-row">
                        <span>Terpakai:</span>
                        <strong>{{ b.usedText }}</strong>
                      </div>
                      <div class="atc-metric-row">
                        <span>Sisa:</span>
                        <strong :class="{ 'txt-danger': b.isOvertime }">{{ b.remainingText }}</strong>
                      </div>
                      <div v-if="b.status !== 'idle'" class="atc-metric-row is-sub">
                        <span>Sesi ini:</span>
                        <span>{{ b.activeElapsedFormatted }}</span>
                      </div>
                    </div>
                  </div>

                  <div class="atc-progress-track">
                    <div
                      class="atc-progress-fill"
                      :class="{ 'is-warning': b.isWarning, 'is-overtime': b.isOvertime }"
                      :style="{ width: b.progressPercent + '%' }"
                    ></div>
                  </div>

                  <div class="atc-actions">
                    <template v-if="b.status === 'idle'">
                      <button
                        type="button"
                        class="atc-btn is-start"
                        @click="timer.startBucket(b.key)"
                      >
                        {{ b.loggedUsedSeconds > 0 ? `▶ Lanjut (Sisa ${b.countdownFormatted})` : `▶ Mulai ${b.label}` }}
                      </button>
                    </template>

                    <template v-else>
                      <button
                        v-if="b.status === 'running'"
                        type="button"
                        class="atc-btn is-pause"
                        @click="timer.pauseBucket(b.key)"
                      >
                        ⏸ Jeda
                      </button>
                      <button
                        v-else
                        type="button"
                        class="atc-btn is-resume"
                        @click="timer.resumeBucket(b.key)"
                      >
                        ▶ Lanjut
                      </button>

                      <button
                        type="button"
                        class="atc-btn is-finish"
                        @click="timer.finishBucket(b.key)"
                      >
                        ✓ Simpan Log
                      </button>

                      <button
                        type="button"
                        class="atc-btn is-cancel"
                        @click="timer.cancelBucket(b.key)"
                        title="Batalkan sesi aktif ini tanpa mencatat ke log"
                      >
                        Batal
                      </button>
                    </template>
                  </div>
                </div>
              </div>
            </div>

            <!-- ─── TAB 2: SETUP KUOTA & TEMPLATE AUX ─── -->
            <div v-else-if="timer.activeModalTab.value === 'setup'" class="aux-tab-pane">
              <div class="aux-setup-intro">
                <span>Pilih &amp; atur durasi AUX untuk shift Anda hari ini:</span>
                <button
                  type="button"
                  class="aux-link-btn"
                  @click="timer.restoreDefaultSetup()"
                  title="Kembalikan preset default (45 / 30 / 30 / 17 menit)"
                >
                  ↺ Default
                </button>
              </div>

              <div class="aux-setup-list">
                <div
                  v-for="b in timer.buckets.value"
                  :key="'st-' + b.key"
                  class="aux-setup-row"
                  :class="{ 'is-off': !b.enabled }"
                >
                  <label class="asr-check-wrap">
                    <input
                      type="checkbox"
                      :checked="b.enabled"
                      @change="timer.toggleBucketEnabled(b.key)"
                      class="asr-checkbox"
                    />
                    <div class="asr-info">
                      <span class="asr-name">{{ b.label }}</span>
                      <span class="asr-usage">
                        Terpakai {{ b.usedText }} &bull; Sisa {{ b.remainingText }}
                      </span>
                    </div>
                  </label>

                  <div class="asr-controls">
                    <input
                      type="number"
                      min="1"
                      max="360"
                      :value="b.quotaMinutes"
                      @change="timer.updateBucketQuota(b.key, $event.target.value)"
                      class="asr-min-input"
                      aria-label="Kuota menit"
                    />
                    <span class="asr-unit">mnt</span>
                    <button
                      v-if="!b.isDefault"
                      type="button"
                      class="asr-del-btn"
                      @click="timer.removeCustomBucket(b.key)"
                      title="Hapus timer custom ini"
                      aria-label="Hapus timer custom"
                    >
                      &times;
                    </button>
                  </div>
                </div>
              </div>

              <div class="aux-add-custom-box">
                <span class="acb-title">Tambah Timer AUX Custom</span>
                <div class="acb-form">
                  <input
                    v-model="newCustomName"
                    type="text"
                    maxlength="40"
                    placeholder="Contoh: Sholat / Briefing"
                    class="acb-input-name"
                    @keyup.enter="handleAddCustomBucket"
                  />
                  <input
                    v-model.number="newCustomMinutes"
                    type="number"
                    min="1"
                    max="360"
                    class="acb-input-min"
                    @keyup.enter="handleAddCustomBucket"
                  />
                  <button
                    type="button"
                    class="acb-add-btn"
                    :disabled="!newCustomName.trim()"
                    @click="handleAddCustomBucket"
                  >
                    + Tambah
                  </button>
                </div>
              </div>
            </div>

            <!-- ─── TAB 3: MONITORING LOG HARIAN ─── -->
            <div v-else-if="timer.activeModalTab.value === 'logs'" class="aux-tab-pane">
              <div class="aux-logs-toolbar">
                <select
                  :value="timer.selectedLogDate.value"
                  @change="timer.changeSelectedLogDate($event.target.value)"
                  class="aux-date-select"
                  aria-label="Pilih tanggal log harian"
                >
                  <option
                    v-for="d in timer.availableLogDates.value"
                    :key="'dt-' + d"
                    :value="d"
                  >
                    {{ formatDateOptionLabel(d) }}
                  </option>
                </select>

                <div class="aux-logs-actions">
                  <button
                    type="button"
                    class="aux-sm-btn"
                    @click="copyDailyReport"
                  >
                    {{ copiedNotice || 'Salin Rekap' }}
                  </button>
                  <button
                    type="button"
                    class="aux-sm-btn"
                    :disabled="displayedLogs.length === 0"
                    @click="downloadDailyCsv"
                  >
                    CSV
                  </button>
                  <button
                    v-if="timer.selectedLogDate.value === getWibDateKey() && timer.auxLogs.value.length > 0"
                    type="button"
                    class="aux-sm-btn is-danger"
                    @click="timer.clearTodayAuxLogs()"
                  >
                    Reset
                  </button>
                </div>
              </div>

              <div class="aux-log-summary-bar">
                <span>Tercatat: <strong>{{ displayedLogs.length }} sesi</strong></span>
                <span>&bull;</span>
                <span>Total Terpakai: <strong>{{ formatAuxDurationText(displayedLogTotalSeconds) }}</strong></span>
              </div>

              <div v-if="displayedLogs.length > 0" class="aux-logs-list">
                <div
                  v-for="log in displayedLogs"
                  :key="log.id"
                  class="aux-log-row"
                >
                  <div class="aux-log-info">
                    <span class="aux-log-name">{{ log.label }}</span>
                    <span class="aux-log-time">
                      {{ log.startTime || '-' }} - {{ log.endTime || '-' }} WIB
                      <template v-if="typeof log.remainingSeconds === 'number'">
                        &bull;
                        <span :class="{ 'txt-danger': log.remainingSeconds < 0 }">
                          {{ log.remainingSeconds < 0
                            ? `Overtime +${formatAuxDurationText(Math.abs(log.remainingSeconds))}`
                            : `Sisa ${formatAuxDurationText(log.remainingSeconds)}` }}
                        </span>
                      </template>
                    </span>
                  </div>
                  <div class="aux-log-right">
                    <span v-if="log.wasOvertime" class="aux-overtime-tag">Overtime</span>
                    <span class="aux-log-dur">{{ formatAuxDurationText(log.actualSeconds) }}</span>
                    <button
                      type="button"
                      class="aux-log-del"
                      @click="timer.removeAuxLog(log.id)"
                      title="Hapus catatan ini"
                      aria-label="Hapus catatan AUX"
                    >
                      &times;
                    </button>
                  </div>
                </div>
              </div>
              <div v-else class="aux-logs-empty">
                Belum ada log AUX tersimpan pada tanggal ini. Mulai timer pada tab <strong>Multi Timer</strong> lalu tekan <strong>✓ Simpan Log</strong> saat selesai.
              </div>
            </div>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.aux-modal-backdrop {
  position: fixed;
  inset: 0;
  z-index: 1450;
  background: rgba(15, 23, 42, 0.56);
  backdrop-filter: blur(3px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 16px;
}

.aux-modal-card {
  width: 100%;
  max-width: 540px;
  max-height: 90vh;
  background: #ffffff;
  border-radius: 18px;
  border: 1px solid #e2e8f0;
  box-shadow: 0 24px 52px rgba(15, 23, 42, 0.28);
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.aux-modal-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 12px 16px;
  background: #f8fafc;
  border-bottom: 1px solid #e2e8f0;
  flex-shrink: 0;
}

.aux-head-left {
  display: flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
}

.aux-head-text-col {
  min-width: 0;
}

.aux-head-icon {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  color: #1d4ed8;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.aux-modal-title {
  margin: 0;
  font-size: 0.94rem;
  font-weight: 800;
  color: #0f172a;
}

.aux-modal-sub {
  margin: 1px 0 0;
  font-size: 0.72rem;
  color: #64748b;
  font-weight: 600;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.aux-head-actions {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
}

.aux-icon-btn,
.aux-close-btn {
  width: 32px;
  height: 32px;
  padding: 0;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
}

.aux-icon-btn:hover,
.aux-close-btn:hover {
  background: #f1f5f9;
  color: #0f172a;
}

.aux-icon-btn.is-muted {
  color: #94a3b8;
  background: #f8fafc;
}

.aux-push-bell-btn {
  position: relative;
}

.aux-push-bell-btn.is-push-on {
  color: #047857;
  border-color: #6ee7b7;
  background: #ecfdf5;
}

.aux-bell-dot {
  position: absolute;
  top: 4px;
  right: 4px;
  width: 6px;
  height: 6px;
  border-radius: 999px;
  background: #10b981;
  box-shadow: 0 0 0 1.5px #ffffff;
}

/* Strip Notifikasi HP (Push Alert 3 mnt & Habis) */
.aux-push-strip {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 8px 11px;
  border-radius: 10px;
  border: 1px solid #dbeafe;
  background: #eff6ff;
  margin-bottom: 10px;
}

.aux-push-strip.is-active {
  background: #ecfdf5;
  border-color: #a7f3d0;
}

.aux-push-strip.is-blocked {
  background: #fffbeb;
  border-color: #fde68a;
}

.aps-info {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  min-width: 0;
  flex: 1;
}

.aps-dot {
  width: 8px;
  height: 8px;
  border-radius: 999px;
  margin-top: 4px;
  flex-shrink: 0;
}

.aps-dot.dot-on {
  background: #10b981;
  box-shadow: 0 0 0 3px rgba(16, 185, 129, 0.2);
}

.aps-dot.dot-off {
  background: #94a3b8;
}

.aps-text-col {
  display: flex;
  flex-direction: column;
  gap: 1px;
  min-width: 0;
}

.aps-title {
  font-size: 0.74rem;
  font-weight: 800;
  color: #0f172a;
  line-height: 1.25;
}

.aps-sub {
  font-size: 0.67rem;
  color: #475569;
  font-weight: 500;
  line-height: 1.3;
}

.aps-actions {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  flex-shrink: 0;
}

.aps-btn {
  border-radius: 7px;
  font-size: 0.71rem;
  font-weight: 700;
  padding: 5px 10px;
  border: 1px solid transparent;
  cursor: pointer;
  white-space: nowrap;
}

.aps-btn:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.aps-btn-on {
  background: #2563eb;
  color: #ffffff;
}

.aps-btn-on:hover:not(:disabled) {
  background: #1d4ed8;
}

.aps-btn-test {
  background: #ffffff;
  color: #047857;
  border-color: #6ee7b7;
}

.aps-btn-test:hover:not(:disabled) {
  background: #d1fae5;
}

.aps-btn-off {
  background: #ffffff;
  color: #64748b;
  border-color: #cbd5e1;
}

.aps-btn-off:hover:not(:disabled) {
  background: #f1f5f9;
  color: #0f172a;
}

.aux-close-btn {
  font-size: 1.3rem;
  line-height: 1;
}

/* Pinned Balance Strip & Tabs */
.aux-sticky-top {
  padding: 12px 16px 10px;
  background: #ffffff;
  border-bottom: 1px solid #e2e8f0;
  display: flex;
  flex-direction: column;
  gap: 10px;
  flex-shrink: 0;
}

.aux-balance-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 8px;
}

.aux-bal-card {
  padding: 8px 10px;
  border-radius: 10px;
  border: 1px solid #e2e8f0;
  background: #f8fafc;
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.aux-bal-card.is-used {
  background: #eff6ff;
  border-color: #bfdbfe;
}

.aux-bal-card.is-rem {
  background: #ecfdf5;
  border-color: #a7f3d0;
}

.aux-bal-card.is-rem.is-warning {
  background: #fffbeb;
  border-color: #fde68a;
}

.aux-bal-card.is-rem.is-overtime {
  background: #fef2f2;
  border-color: #fecaca;
}

.bal-lbl {
  font-size: 0.66rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.03em;
  color: #64748b;
}

.bal-val {
  font-size: 0.9rem;
  font-weight: 900;
  color: #0f172a;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.aux-bal-card.is-used .bal-val { color: #1d4ed8; }
.aux-bal-card.is-rem .bal-val { color: #047857; }
.aux-bal-card.is-rem.is-warning .bal-val { color: #b45309; }
.aux-bal-card.is-rem.is-overtime .bal-val { color: #dc2626; }

.aux-seg-tabs {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 6px;
  background: #f1f5f9;
  padding: 4px;
  border-radius: 10px;
}

.aux-seg-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  height: 34px;
  padding: 0 8px;
  border: none;
  border-radius: 8px;
  background: transparent;
  color: #475569;
  font-size: 0.76rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
  transition: all 0.15s ease;
}

.aux-seg-btn.active {
  background: #ffffff;
  color: #0f172a;
  font-weight: 800;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.08);
}

.seg-badge {
  font-size: 0.65rem;
  font-weight: 800;
  padding: 1px 6px;
  border-radius: 999px;
  background: #e2e8f0;
  color: #334155;
}

.seg-badge.is-live {
  background: #2563eb;
  color: #ffffff;
}

/* Scrollable Body */
.aux-modal-scroll-area {
  padding: 12px 16px 16px;
  overflow-y: auto;
  flex: 1;
  min-height: 0;
  -webkit-overflow-scrolling: touch;
}

.aux-tab-pane {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.aux-empty-setup {
  text-align: center;
  padding: 20px 12px;
  border: 1px dashed #cbd5e1;
  border-radius: 12px;
  color: #64748b;
  font-size: 0.82rem;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
}

.aux-primary-sm {
  padding: 8px 14px;
  border-radius: 8px;
  border: none;
  background: #2563eb;
  color: #ffffff;
  font-size: 0.78rem;
  font-weight: 700;
  cursor: pointer;
}

/* Multi-Timer Cards */
.aux-multi-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.aux-timer-card {
  padding: 11px 13px;
  border-radius: 13px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  display: flex;
  flex-direction: column;
  gap: 8px;
  transition: border-color 0.15s ease, background 0.15s ease;
}

.aux-timer-card.is-running {
  background: linear-gradient(135deg, #f8fafc 0%, #eff6ff 100%);
  border-color: #60a5fa;
}

.aux-timer-card.is-paused {
  background: #fff7ed;
  border-color: #fdba74;
}

.aux-timer-card.is-warning {
  background: #fffbeb;
  border-color: #f59e0b;
}

.aux-timer-card.is-overtime {
  background: #fef2f2;
  border-color: #ef4444;
}

.atc-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.atc-title-wrap {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
}

.atc-name {
  font-size: 0.86rem;
  font-weight: 800;
  color: #0f172a;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.atc-quota-tag {
  font-size: 0.68rem;
  font-weight: 800;
  padding: 1px 7px;
  border-radius: 999px;
  background: #f1f5f9;
  border: 1px solid #cbd5e1;
  color: #475569;
  flex-shrink: 0;
}

.atc-status-wrap {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  flex-shrink: 0;
}

.atc-status-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  font-size: 0.67rem;
  font-weight: 800;
  padding: 2px 8px;
  border-radius: 999px;
  background: #f1f5f9;
  color: #475569;
}

.atc-status-pill.st-running { background: #dbeafe; color: #1d4ed8; }
.atc-status-pill.st-paused { background: #ffedd5; color: #c2410c; }
.atc-status-pill.st-warning { background: #fef3c7; color: #92400e; }
.atc-status-pill.st-overtime { background: #fee2e2; color: #b91c1c; }

.aux-live-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentColor;
  animation: auxPulse 1.3s ease-in-out infinite;
}

@keyframes auxPulse {
  0%, 100% { opacity: 1; }
  50% { opacity: 0.35; }
}

.atc-reset-btn {
  width: 24px;
  height: 24px;
  padding: 0;
  border-radius: 6px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #475569;
  font-size: 0.85rem;
  line-height: 1;
  cursor: pointer;
}

.atc-mid {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.atc-digits-col {
  display: flex;
  flex-direction: column;
  gap: 1px;
}

.atc-digits {
  font-size: 1.75rem;
  font-weight: 900;
  font-variant-numeric: tabular-nums;
  line-height: 1.05;
  color: #0f172a;
}

.atc-digits.is-warning { color: #b45309; }
.atc-digits.is-overtime { color: #dc2626; }

.atc-end-clock {
  font-size: 0.68rem;
  font-weight: 600;
  color: #475569;
}

.atc-metrics-col {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 2px;
  font-size: 0.72rem;
  color: #475569;
}

.atc-metric-row {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.atc-metric-row strong {
  color: #0f172a;
  font-weight: 800;
}

.atc-metric-row.is-sub {
  font-size: 0.66rem;
  color: #64748b;
}

.txt-danger { color: #dc2626 !important; }

.atc-progress-track {
  width: 100%;
  height: 6px;
  border-radius: 999px;
  background: rgba(148, 163, 184, 0.24);
  overflow: hidden;
}

.atc-progress-fill {
  height: 100%;
  border-radius: 999px;
  background: #2563eb;
  transition: width 0.35s ease;
}

.atc-progress-fill.is-warning { background: #f59e0b; }
.atc-progress-fill.is-overtime { background: #dc2626; }

.atc-actions {
  display: flex;
  align-items: center;
  gap: 6px;
}

.atc-btn {
  min-height: 36px;
  padding: 6px 10px;
  border-radius: 9px;
  font-size: 0.76rem;
  font-weight: 800;
  border: 1px solid #cbd5e1;
  cursor: pointer;
  transition: all 0.15s ease;
}

.atc-btn.is-start {
  flex: 1;
  background: #eff6ff;
  border-color: #93c5fd;
  color: #1d4ed8;
}

.atc-btn.is-start:hover {
  background: #2563eb;
  border-color: #2563eb;
  color: #ffffff;
}

.atc-btn.is-pause {
  background: #fff7ed;
  border-color: #fdba74;
  color: #9a3412;
}

.atc-btn.is-resume {
  background: #eff6ff;
  border-color: #93c5fd;
  color: #1d4ed8;
}

.atc-btn.is-finish {
  flex: 1;
  background: #10b981;
  border-color: #059669;
  color: #ffffff;
}

.atc-btn.is-cancel {
  background: #ffffff;
  border-color: #e2e8f0;
  color: #64748b;
}

/* Setup Tab */
.aux-setup-intro {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  font-size: 0.76rem;
  color: #475569;
  font-weight: 600;
}

.aux-link-btn {
  padding: 3px 8px;
  border-radius: 6px;
  border: 1px solid #cbd5e1;
  background: #f8fafc;
  color: #334155;
  font-size: 0.72rem;
  font-weight: 700;
  cursor: pointer;
}

.aux-setup-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.aux-setup-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 9px 11px;
  border-radius: 11px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
}

.aux-setup-row.is-off {
  opacity: 0.6;
  background: #f8fafc;
}

.asr-check-wrap {
  display: flex;
  align-items: center;
  gap: 9px;
  flex: 1;
  min-width: 0;
  cursor: pointer;
}

.asr-checkbox {
  width: 17px;
  height: 17px;
  accent-color: #2563eb;
  flex-shrink: 0;
}

.asr-info {
  display: flex;
  flex-direction: column;
  gap: 1px;
  min-width: 0;
}

.asr-name {
  font-size: 0.82rem;
  font-weight: 800;
  color: #0f172a;
}

.asr-usage {
  font-size: 0.68rem;
  color: #64748b;
  font-weight: 600;
}

.asr-controls {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  flex-shrink: 0;
}

.asr-min-input {
  width: 58px;
  height: 32px;
  padding: 0 6px;
  border-radius: 7px;
  border: 1px solid #cbd5e1;
  font-size: 0.8rem;
  font-weight: 800;
  text-align: center;
  color: #0f172a;
}

.asr-unit {
  font-size: 0.72rem;
  font-weight: 700;
  color: #64748b;
}

.asr-del-btn {
  width: 24px;
  height: 24px;
  padding: 0;
  border: none;
  border-radius: 6px;
  background: #fee2e2;
  color: #dc2626;
  font-size: 1rem;
  cursor: pointer;
}

.aux-add-custom-box {
  padding: 10px 12px;
  border-radius: 11px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.acb-title {
  font-size: 0.75rem;
  font-weight: 800;
  color: #334155;
}

.acb-form {
  display: flex;
  align-items: center;
  gap: 6px;
}

.acb-input-name {
  flex: 1;
  min-width: 0;
  height: 34px;
  padding: 0 10px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  font-size: 0.8rem;
  background: #ffffff;
}

.acb-input-min {
  width: 58px;
  height: 34px;
  padding: 0 6px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  font-size: 0.8rem;
  font-weight: 700;
  text-align: center;
  background: #ffffff;
}

.acb-add-btn {
  height: 34px;
  padding: 0 12px;
  border-radius: 8px;
  border: 1px solid #93c5fd;
  background: #eff6ff;
  color: #1d4ed8;
  font-size: 0.76rem;
  font-weight: 800;
  cursor: pointer;
  white-space: nowrap;
}

.acb-add-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

/* Logs Tab */
.aux-logs-toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}

.aux-date-select {
  height: 32px;
  padding: 0 10px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  font-size: 0.78rem;
  font-weight: 700;
  color: #0f172a;
}

.aux-logs-actions {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.aux-sm-btn {
  height: 32px;
  padding: 0 10px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
  font-size: 0.74rem;
  font-weight: 700;
  cursor: pointer;
}

.aux-sm-btn.is-danger {
  border-color: #fecaca;
  color: #dc2626;
}

.aux-log-summary-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  padding: 8px 10px;
  border-radius: 9px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  font-size: 0.76rem;
  color: #475569;
}

.aux-log-summary-bar strong {
  color: #0f172a;
}

.aux-logs-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.aux-log-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 8px 10px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
}

.aux-log-info {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.aux-log-name {
  font-size: 0.8rem;
  font-weight: 800;
  color: #0f172a;
}

.aux-log-time {
  font-size: 0.69rem;
  color: #64748b;
  font-weight: 600;
}

.aux-log-right {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
}

.aux-overtime-tag {
  font-size: 0.63rem;
  font-weight: 800;
  padding: 1px 6px;
  border-radius: 999px;
  background: #fee2e2;
  color: #b91c1c;
}

.aux-log-dur {
  font-size: 0.76rem;
  font-weight: 800;
  color: #047857;
}

.aux-log-del {
  width: 24px;
  height: 24px;
  padding: 0;
  border: none;
  border-radius: 6px;
  background: #f1f5f9;
  color: #64748b;
  font-size: 1rem;
  line-height: 1;
  cursor: pointer;
}

.aux-log-del:hover {
  background: #fee2e2;
  color: #dc2626;
}

.aux-logs-empty {
  font-size: 0.76rem;
  color: #64748b;
  padding: 16px 10px;
  text-align: center;
  border: 1px dashed #cbd5e1;
  border-radius: 10px;
}

.aux-modal-fade-enter-active,
.aux-modal-fade-leave-active {
  transition: opacity 0.14s ease;
}

.aux-modal-fade-enter-from,
.aux-modal-fade-leave-to {
  opacity: 0;
}

/* Mobile-First Responsive (360px - 640px Phones) */
@media (max-width: 640px) {
  .aux-modal-backdrop {
    padding: 0;
    align-items: flex-end;
  }
  .aux-modal-card {
    max-width: 100%;
    height: 92dvh;
    max-height: 92dvh;
    border-radius: 18px 18px 0 0;
    border-bottom: none;
  }
  .aux-modal-head {
    padding: 11px 14px;
  }
  .aux-modal-title {
    font-size: 0.9rem;
  }
  .aux-sticky-top {
    padding: 10px 12px 9px;
  }
  .aux-balance-grid {
    gap: 6px;
  }
  .aux-bal-card {
    padding: 6px 8px;
  }
  .bal-lbl {
    font-size: 0.58rem;
  }
  .bal-val {
    font-size: 0.72rem;
    letter-spacing: -0.02em;
  }
  .aux-seg-btn {
    font-size: 0.71rem;
    padding: 0 4px;
    gap: 4px;
  }
  .aux-modal-scroll-area {
    padding: 10px 12px 20px;
  }
  .aux-push-strip {
    flex-wrap: wrap;
    padding: 8px 10px;
    gap: 7px;
  }
  .aps-actions {
    width: 100%;
    justify-content: flex-end;
  }
  .aps-btn-on {
    flex: 1;
    min-height: 32px;
  }
  .atc-digits {
    font-size: 1.5rem;
  }
  .atc-btn {
    min-height: 38px;
    font-size: 0.74rem;
    padding: 6px 8px;
  }
  .aux-setup-row {
    padding: 8px 9px;
  }
  .asr-name {
    font-size: 0.78rem;
  }
  .acb-form {
    flex-wrap: wrap;
  }
  .acb-input-name {
    flex: 1 1 100%;
  }
  .acb-input-min {
    flex: 1;
  }
  .acb-add-btn {
    flex: 1;
  }
}
</style>
