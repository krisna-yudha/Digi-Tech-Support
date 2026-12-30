<script setup>
import { ref, onMounted, onBeforeUnmount, watch } from 'vue';
import { useAgentBreakTimer, AUX_TEMPLATES } from '../composables/useAgentBreakTimer';

const timer = useAgentBreakTimer();
const customMinutes = ref(15);

function handleStartPreset(preset) {
  if (timer.isRunning.value) return;
  timer.startAuxTemplate(preset.key);
}

function handleStartCustom() {
  if (timer.isRunning.value) return;
  const mins = Math.max(1, Math.min(240, Math.round(Number(customMinutes.value) || 15)));
  customMinutes.value = mins;
  timer.startAuxTemplate('custom', mins);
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
});

watch(
  () => timer.isModalOpen.value,
  (opened) => {
    if (typeof document !== 'undefined') {
      document.body.style.overflow = opened ? 'hidden' : '';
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
          <!-- Header Popup -->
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
              <div>
                <h3 id="auxModalTitle" class="aux-modal-title">Stopwatch AUX (Hitung Mundur)</h3>
                <p class="aux-modal-sub">Pilih template AUX lalu tutup popup untuk pantau tetap berjalan</p>
              </div>
            </div>

            <div class="aux-head-actions">
              <button
                type="button"
                class="aux-icon-btn"
                :class="{ 'is-muted': !timer.soundEnabled.value }"
                @click="timer.toggleSound()"
                :title="timer.soundEnabled.value ? 'Matikan suara alarm selesai' : 'Aktifkan suara alarm selesai'"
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

          <div class="aux-modal-body">
            <!-- Panel Monitor Hitung Mundur Aktif -->
            <div class="aux-monitor-stage" :class="'status-' + timer.urgencyStatus.value">
              <div class="aux-stage-top">
                <span class="aux-status-pill" :class="'pill-' + timer.urgencyStatus.value">
                  <span v-if="timer.isRunning.value && !timer.isPaused.value" class="aux-live-dot"></span>
                  <template v-if="!timer.isRunning.value">Siap Mulai AUX</template>
                  <template v-else-if="timer.isOvertime.value">Overtime • {{ timer.breakLabel.value }}</template>
                  <template v-else-if="timer.isPaused.value">Dijeda • {{ timer.breakLabel.value }}</template>
                  <template v-else>{{ timer.breakLabel.value }}</template>
                </span>

                <span v-if="timer.isRunning.value && timer.targetEndClockString.value" class="aux-target-clock">
                  Selesai {{ timer.targetEndClockString.value }} WIB
                </span>
                <span v-else class="aux-target-clock">
                  Total AUX: {{ timer.totalAuxMinutesDisplay.value }}
                </span>
              </div>

              <div class="aux-countdown-readout">
                <div class="aux-digits-main" :class="{ 'is-overtime': timer.isOvertime.value }">
                  {{ timer.isRunning.value ? timer.displayCountdown.value : '00:00' }}
                </div>
                <div v-if="timer.isRunning.value" class="aux-sub-metrics">
                  <span>Target: <strong>{{ timer.targetMinutes.value }} menit</strong></span>
                  <span>&bull;</span>
                  <span>Berjalan: <strong>{{ timer.formattedElapsed.value }}</strong></span>
                </div>
                <div v-else class="aux-sub-metrics">
                  <span>Pilih salah satu template di bawah untuk mulai hitung mundur</span>
                </div>
              </div>

              <div v-if="timer.isRunning.value" class="aux-progress-track">
                <div
                  class="aux-progress-fill"
                  :class="'fill-' + timer.urgencyStatus.value"
                  :style="{ width: timer.progressPercent.value + '%' }"
                ></div>
              </div>

              <div v-if="timer.isRunning.value" class="aux-control-row">
                <button
                  v-if="!timer.isPaused.value"
                  type="button"
                  class="aux-ctrl-btn is-pause"
                  @click="timer.pauseBreak()"
                >
                  Jeda
                </button>
                <button
                  v-else
                  type="button"
                  class="aux-ctrl-btn is-resume"
                  @click="timer.resumeBreak()"
                >
                  Lanjut
                </button>

                <button
                  type="button"
                  class="aux-ctrl-btn is-finish"
                  @click="timer.finishBreak()"
                >
                  Selesai &amp; Catat AUX
                </button>

                <button
                  type="button"
                  class="aux-ctrl-btn is-cancel"
                  @click="timer.cancelBreak()"
                  title="Batalkan sesi ini tanpa menambah total AUX"
                >
                  Batal
                </button>
              </div>
            </div>

            <!-- Template Pilihan AUX Cepat -->
            <div class="aux-section-block">
              <div class="aux-section-head">
                <span class="aux-section-title">Template AUX Hitung Mundur</span>
                <span v-if="timer.isRunning.value" class="aux-lock-note">Selesaikan sesi aktif untuk ganti template</span>
              </div>

              <div class="aux-presets-grid">
                <button
                  v-for="tpl in AUX_TEMPLATES"
                  :key="tpl.key"
                  type="button"
                  class="aux-preset-card"
                  :class="{
                    'is-active': timer.isRunning.value && timer.breakType.value === tpl.key,
                    'is-disabled': timer.isRunning.value && timer.breakType.value !== tpl.key,
                  }"
                  :disabled="timer.isRunning.value"
                  @click="handleStartPreset(tpl)"
                >
                  <div class="apc-top">
                    <span class="apc-name">{{ tpl.label }}</span>
                    <span class="apc-min-badge">{{ tpl.minutes }} Menit</span>
                  </div>
                  <span class="apc-desc">{{ tpl.desc }}</span>
                </button>
              </div>

              <!-- Custom Hitung Mundur -->
              <div class="aux-custom-row">
                <label class="aux-custom-label" for="auxCustomMinInput">Custom (menit):</label>
                <input
                  id="auxCustomMinInput"
                  v-model.number="customMinutes"
                  type="number"
                  min="1"
                  max="240"
                  class="aux-custom-input"
                  :disabled="timer.isRunning.value"
                  @keyup.enter="handleStartCustom"
                />
                <button
                  type="button"
                  class="aux-custom-btn"
                  :disabled="timer.isRunning.value"
                  @click="handleStartCustom"
                >
                  Mulai {{ customMinutes || 15 }}m
                </button>
              </div>
            </div>

            <!-- Ringkasan Total & Log AUX Hari Ini -->
            <div class="aux-section-block aux-summary-card">
              <div class="aux-summary-header">
                <div>
                  <span class="aux-section-title">Monitoring Total AUX Hari Ini</span>
                  <div class="aux-total-line">
                    <strong class="aux-total-big">{{ timer.totalAuxMinutesDisplay.value }}</strong>
                    <span class="aux-total-count">({{ timer.auxLogs.value.length }} sesi selesai)</span>
                    <span v-if="timer.isRunning.value" class="aux-live-running-chip">
                      +{{ timer.formattedElapsed.value }} berjalan (Live total: {{ timer.liveTotalAuxMinutesDisplay.value }})
                    </span>
                  </div>
                </div>

                <button
                  v-if="timer.auxLogs.value.length > 0"
                  type="button"
                  class="aux-reset-btn"
                  @click="timer.clearTodayAuxLogs()"
                  title="Hapus seluruh catatan AUX hari ini"
                >
                  Reset Hari Ini
                </button>
              </div>

              <!-- Breakdown per Template -->
              <div class="aux-breakdown-row">
                <span
                  v-for="item in timer.auxBreakdownByTemplate.value"
                  :key="'bd-' + item.key"
                  class="aux-bd-pill"
                  :class="{ 'has-usage': item.seconds > 0 }"
                >
                  {{ item.shortLabel }}: <strong>{{ item.durationText }}</strong>
                </span>
              </div>

              <!-- Riwayat Sesi Hari Ini -->
              <div v-if="timer.auxLogs.value.length > 0" class="aux-logs-list">
                <div
                  v-for="log in timer.auxLogs.value"
                  :key="log.id"
                  class="aux-log-row"
                >
                  <div class="aux-log-info">
                    <span class="aux-log-name">{{ log.label }}</span>
                    <span class="aux-log-time">{{ log.startTime }} - {{ log.endTime }} WIB</span>
                  </div>
                  <div class="aux-log-right">
                    <span v-if="log.wasOvertime" class="aux-overtime-tag">Overtime</span>
                    <span class="aux-log-dur">{{ log.durationLabel }}</span>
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
                Belum ada riwayat AUX selesai hari ini. Pilih template di atas, lalu klik <strong>Selesai &amp; Catat AUX</strong> setelah istirahat selesai.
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
  z-index: 1200;
  background: rgba(15, 23, 42, 0.52);
  backdrop-filter: blur(3px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 16px;
}

.aux-modal-card {
  width: 100%;
  max-width: 520px;
  max-height: 92vh;
  background: #ffffff;
  border-radius: 18px;
  border: 1px solid #e2e8f0;
  box-shadow: 0 24px 48px rgba(15, 23, 42, 0.25);
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.aux-modal-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 14px 18px;
  background: #f8fafc;
  border-bottom: 1px solid #e2e8f0;
}

.aux-head-left {
  display: flex;
  align-items: center;
  gap: 10px;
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
  font-size: 0.96rem;
  font-weight: 800;
  color: #0f172a;
}

.aux-modal-sub {
  margin: 2px 0 0;
  font-size: 0.72rem;
  color: #64748b;
  font-weight: 600;
}

.aux-head-actions {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
}

.aux-icon-btn,
.aux-close-btn {
  width: 30px;
  height: 30px;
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

.aux-close-btn {
  font-size: 1.25rem;
  line-height: 1;
}

.aux-modal-body {
  padding: 16px 18px;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.aux-monitor-stage {
  background: linear-gradient(135deg, #f8fafc 0%, #eff6ff 100%);
  border: 1px solid #dbeafe;
  border-radius: 14px;
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.aux-monitor-stage.status-warning {
  background: linear-gradient(135deg, #fffbeb 0%, #fef3c7 100%);
  border-color: #fde68a;
}

.aux-monitor-stage.status-overtime {
  background: linear-gradient(135deg, #fef2f2 0%, #fee2e2 100%);
  border-color: #fecaca;
}

.aux-stage-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
}

.aux-status-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 0.72rem;
  font-weight: 800;
  padding: 3px 10px;
  border-radius: 999px;
  background: #ffffff;
  border: 1px solid #cbd5e1;
  color: #334155;
}

.aux-status-pill.pill-normal {
  background: #dbeafe;
  border-color: #93c5fd;
  color: #1e40af;
}

.aux-status-pill.pill-warning {
  background: #fef3c7;
  border-color: #f59e0b;
  color: #92400e;
}

.aux-status-pill.pill-overtime {
  background: #fee2e2;
  border-color: #ef4444;
  color: #b91c1c;
}

.aux-live-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: currentColor;
  animation: auxPulse 1.4s ease-in-out infinite;
}

@keyframes auxPulse {
  0%, 100% { opacity: 1; }
  50% { opacity: 0.35; }
}

.aux-target-clock {
  font-size: 0.74rem;
  font-weight: 700;
  color: #475569;
}

.aux-countdown-readout {
  text-align: center;
  padding: 2px 0;
}

.aux-digits-main {
  font-variant-numeric: tabular-nums;
  font-size: 2.55rem;
  font-weight: 900;
  letter-spacing: -0.02em;
  color: #0f172a;
  line-height: 1.05;
}

.aux-digits-main.is-overtime {
  color: #dc2626;
}

.aux-sub-metrics {
  margin-top: 4px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-wrap: wrap;
  gap: 6px;
  font-size: 0.74rem;
  color: #475569;
}

.aux-progress-track {
  width: 100%;
  height: 7px;
  border-radius: 999px;
  background: rgba(148, 163, 184, 0.25);
  overflow: hidden;
}

.aux-progress-fill {
  height: 100%;
  border-radius: 999px;
  background: #2563eb;
  transition: width 0.35s ease;
}

.aux-progress-fill.fill-warning {
  background: #f59e0b;
}

.aux-progress-fill.fill-overtime {
  background: #dc2626;
}

.aux-control-row {
  display: grid;
  grid-template-columns: auto 1fr auto;
  gap: 8px;
}

.aux-ctrl-btn {
  padding: 8px 12px;
  border-radius: 9px;
  font-size: 0.78rem;
  font-weight: 800;
  border: 1px solid #cbd5e1;
  cursor: pointer;
  transition: all 0.15s ease;
}

.aux-ctrl-btn.is-pause {
  background: #fff7ed;
  border-color: #fdba74;
  color: #9a3412;
}

.aux-ctrl-btn.is-resume {
  background: #eff6ff;
  border-color: #93c5fd;
  color: #1d4ed8;
}

.aux-ctrl-btn.is-finish {
  background: #10b981;
  border-color: #059669;
  color: #ffffff;
}

.aux-ctrl-btn.is-finish:hover {
  background: #059669;
}

.aux-ctrl-btn.is-cancel {
  background: #ffffff;
  border-color: #e2e8f0;
  color: #64748b;
}

.aux-section-block {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.aux-section-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}

.aux-section-title {
  font-size: 0.78rem;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: 0.03em;
  color: #334155;
}

.aux-lock-note {
  font-size: 0.7rem;
  font-weight: 600;
  color: #d97706;
}

.aux-presets-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}

.aux-preset-card {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 3px;
  padding: 10px 12px;
  border-radius: 12px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  text-align: left;
  cursor: pointer;
  transition: all 0.15s ease;
}

.aux-preset-card:hover:not(:disabled) {
  border-color: #2563eb;
  background: #eff6ff;
}

.aux-preset-card.is-active {
  border-color: #2563eb;
  background: #dbeafe;
}

.aux-preset-card:disabled:not(.is-active) {
  opacity: 0.52;
  cursor: not-allowed;
}

.apc-top {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
}

.apc-name {
  font-size: 0.82rem;
  font-weight: 800;
  color: #0f172a;
}

.apc-min-badge {
  font-size: 0.7rem;
  font-weight: 800;
  padding: 2px 7px;
  border-radius: 999px;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  color: #1d4ed8;
  white-space: nowrap;
}

.apc-desc {
  font-size: 0.7rem;
  color: #64748b;
  font-weight: 600;
}

.aux-custom-row {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  border-radius: 10px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
}

.aux-custom-label {
  font-size: 0.76rem;
  font-weight: 700;
  color: #334155;
  white-space: nowrap;
}

.aux-custom-input {
  width: 72px;
  height: 30px;
  padding: 0 8px;
  border-radius: 7px;
  border: 1px solid #cbd5e1;
  font-size: 0.82rem;
  font-weight: 700;
  color: #0f172a;
  background: #ffffff;
}

.aux-custom-btn {
  margin-left: auto;
  height: 30px;
  padding: 0 12px;
  border-radius: 8px;
  border: 1px solid #bfdbfe;
  background: #eff6ff;
  color: #1d4ed8;
  font-size: 0.76rem;
  font-weight: 800;
  cursor: pointer;
}

.aux-custom-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.aux-summary-card {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 12px 14px;
}

.aux-summary-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
  flex-wrap: wrap;
}

.aux-total-line {
  display: flex;
  align-items: baseline;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 2px;
}

.aux-total-big {
  font-size: 1.15rem;
  font-weight: 900;
  color: #0f172a;
}

.aux-total-count {
  font-size: 0.74rem;
  color: #64748b;
  font-weight: 600;
}

.aux-live-running-chip {
  font-size: 0.7rem;
  font-weight: 700;
  color: #1d4ed8;
  background: #dbeafe;
  padding: 1px 7px;
  border-radius: 999px;
}

.aux-reset-btn {
  padding: 4px 8px;
  border-radius: 7px;
  border: 1px solid #fecaca;
  background: #ffffff;
  color: #dc2626;
  font-size: 0.7rem;
  font-weight: 700;
  cursor: pointer;
}

.aux-reset-btn:hover {
  background: #fee2e2;
}

.aux-breakdown-row {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.aux-bd-pill {
  font-size: 0.7rem;
  font-weight: 600;
  color: #475569;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 999px;
  padding: 2px 8px;
}

.aux-bd-pill.has-usage {
  border-color: #93c5fd;
  background: #eff6ff;
  color: #1e40af;
}

.aux-logs-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
  max-height: 155px;
  overflow-y: auto;
}

.aux-log-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 7px 10px;
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 9px;
}

.aux-log-info {
  display: flex;
  flex-direction: column;
  gap: 1px;
  min-width: 0;
}

.aux-log-name {
  font-size: 0.78rem;
  font-weight: 800;
  color: #0f172a;
}

.aux-log-time {
  font-size: 0.68rem;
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
  font-size: 0.64rem;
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
  width: 22px;
  height: 22px;
  padding: 0;
  border: none;
  border-radius: 6px;
  background: #f1f5f9;
  color: #64748b;
  font-size: 0.95rem;
  line-height: 1;
  cursor: pointer;
}

.aux-log-del:hover {
  background: #fee2e2;
  color: #dc2626;
}

.aux-logs-empty {
  font-size: 0.72rem;
  color: #64748b;
  padding: 6px 2px;
}

.aux-modal-fade-enter-active,
.aux-modal-fade-leave-active {
  transition: opacity 0.16s ease;
}

.aux-modal-fade-enter-from,
.aux-modal-fade-leave-to {
  opacity: 0;
}

@media (max-width: 640px) {
  .aux-modal-backdrop {
    padding: 8px;
    align-items: flex-end;
  }
  .aux-modal-card {
    max-height: 88vh;
    border-radius: 16px;
  }
  .aux-digits-main {
    font-size: 2.15rem;
  }
  .aux-control-row {
    grid-template-columns: 1fr 1fr;
  }
  .aux-ctrl-btn.is-finish {
    grid-column: 1 / -1;
    order: -1;
  }
}
</style>
