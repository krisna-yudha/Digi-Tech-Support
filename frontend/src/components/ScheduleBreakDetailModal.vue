<script setup>
import { computed, onBeforeUnmount, onMounted, watch } from 'vue';
import {
  classifyFinalShiftCode,
  getBreakStatusLabel,
  getBreakSwapBadgeLabel,
  getDisplayBreakNote,
  getFinalShiftBadgeClass,
  getFinalShiftLabel,
  isOffSwapEntry,
} from '../utils/finalScheduleHelper';

const props = defineProps({
  open: {
    type: Boolean,
    default: false,
  },
  naker: {
    type: Object,
    default: null,
  },
  day: {
    type: Object,
    default: null,
  },
  shiftCode: {
    type: String,
    default: '',
  },
  breakInfo: {
    type: Object,
    default: null,
  },
});

const emit = defineEmits(['close']);

const formattedDateLabel = computed(() => {
  const iso = props.day?.date || props.breakInfo?.date;
  if (!iso) return '-';
  try {
    const dt = new Date(`${String(iso).slice(0, 10)}T00:00:00`);
    if (Number.isNaN(dt.getTime())) return iso;
    return dt.toLocaleDateString('id-ID', {
      weekday: 'long',
      day: 'numeric',
      month: 'long',
      year: 'numeric',
    });
  } catch {
    return iso;
  }
});

const effectiveShiftCode = computed(() => {
  return String(props.shiftCode || props.breakInfo?.shift_code || '').trim().toUpperCase();
});

const effectiveStatusCategory = computed(() => {
  if (props.breakInfo?.status_category) return props.breakInfo.status_category;
  const cls = classifyFinalShiftCode(effectiveShiftCode.value);
  if (cls === 'OFF') return 'OFF';
  if (cls === 'CUTI' || cls === 'CTD' || cls === 'CTSK' || cls === 'RESIGN') return cls;
  if (cls === 'SHIFT' || cls === 'TRAINING') return 'ON_DUTY';
  return 'OFF';
});

const swapBadgeText = computed(() => {
  if (!props.breakInfo?.is_shift_swapped) return '';
  return getBreakSwapBadgeLabel({
    ...props.breakInfo,
    shift_code: effectiveShiftCode.value,
  });
});

const displayNote = computed(() => getDisplayBreakNote(props.breakInfo));

const hasBreakSlotInfo = computed(() => {
  const b = props.breakInfo;
  if (!b) return false;
  return Boolean(
    b.cubicle
    || b.break1_start
    || b.break2_start
    || b.actual_break1_start
    || b.actual_break2_start
  );
});

function handleKeydown(e) {
  if (e.key === 'Escape' && props.open) {
    emit('close');
  }
}

watch(
  () => props.open,
  (val) => {
    if (typeof document !== 'undefined') {
      document.body.style.overflow = val ? 'hidden' : '';
    }
  }
);

onMounted(() => {
  window.addEventListener('keydown', handleKeydown);
});

onBeforeUnmount(() => {
  window.removeEventListener('keydown', handleKeydown);
  if (typeof document !== 'undefined') {
    document.body.style.overflow = '';
  }
});
</script>

<template>
  <Teleport to="body">
    <Transition name="sbdm-fade">
      <div
        v-if="open"
        class="sbdm-backdrop"
        role="dialog"
        aria-modal="true"
        aria-labelledby="sbdmTitle"
        @click.self="emit('close')"
      >
        <div class="sbdm-sheet">
          <div class="sbdm-drag-handle" aria-hidden="true"></div>

          <!-- Header -->
          <div class="sbdm-head">
            <div class="sbdm-head-left">
              <div class="sbdm-date-row">
                <span class="sbdm-date-pill">{{ formattedDateLabel }}</span>
                <span v-if="day?.is_today" class="sbdm-today-pill">Hari Ini</span>
                <span v-if="naker?.is_me" class="sbdm-me-pill">Anda</span>
              </div>
              <h3 id="sbdmTitle" class="sbdm-name">{{ naker?.nama || '-' }}</h3>
              <p class="sbdm-sub">
                {{ naker?.layanan || '-' }}
                <template v-if="naker?.team_leader"> &bull; TL: {{ naker.team_leader }}</template>
              </p>
            </div>
            <button
              type="button"
              class="sbdm-close-btn"
              @click="emit('close')"
              aria-label="Tutup detail jadwal"
            >
              &times;
            </button>
          </div>

          <!-- Body -->
          <div class="sbdm-body">
            <!-- Kartu Shift & Status Utama -->
            <div class="sbdm-hero-card">
              <div class="sbdm-shift-col">
                <span class="sbdm-lbl">SHIFT / JADWAL</span>
                <div class="sbdm-shift-row">
                  <span
                    v-if="breakInfo?.is_shift_swapped && breakInfo?.original_shift_code"
                    class="sbdm-orig-shift"
                  >
                    {{ breakInfo.original_shift_code }} &rarr;
                  </span>
                  <span
                    v-if="effectiveShiftCode"
                    class="fs-badge sbdm-shift-badge"
                    :class="getFinalShiftBadgeClass(effectiveShiftCode)"
                  >
                    {{ effectiveShiftCode }}
                  </span>
                  <span class="sbdm-shift-desc">{{ getFinalShiftLabel(effectiveShiftCode) }}</span>
                </div>
              </div>

              <div class="sbdm-status-col">
                <span
                  class="sbdm-status-pill"
                  :class="effectiveStatusCategory === 'ON_DUTY' ? 'st-duty' : 'st-off'"
                >
                  {{ getBreakStatusLabel(effectiveStatusCategory) }}
                </span>
              </div>
            </div>

            <!-- Banner Tukar OFF / Tukar Shift -->
            <div
              v-if="breakInfo?.is_shift_swapped"
              class="sbdm-swap-box"
              :class="{ 'is-off-swap': isOffSwapEntry(breakInfo) }"
            >
              <div class="sbdm-swap-title">{{ swapBadgeText }}</div>
              <div class="sbdm-swap-sub">
                <template v-if="breakInfo.original_shift_code && effectiveShiftCode">
                  Jadwal awal <strong>{{ breakInfo.original_shift_code }}</strong> berubah ke <strong>{{ effectiveShiftCode }}</strong>
                </template>
                <template v-else>
                  Perubahan jadwal tercatat pada Jadwal Break Harian DC
                </template>
              </div>
            </div>

            <!-- Banner Penyesuaian Jam Break -->
            <div v-if="breakInfo?.is_break_swapped" class="sbdm-swap-box is-brk-swap">
              <div class="sbdm-swap-title">Penyesuaian / Tukar Jam Break</div>
              <div class="sbdm-swap-sub">Mengikuti jam istirahat terbaru dari Desk Control.</div>
            </div>

            <!-- Grid Cubicle & Break 1 / Break 2 -->
            <div v-if="hasBreakSlotInfo" class="sbdm-info-grid">
              <div class="sbdm-info-card is-cub">
                <span class="sbdm-lbl">CUBICLE / MEJA</span>
                <strong class="sbdm-cub-val">{{ breakInfo.cubicle || '-' }}</strong>
              </div>

              <div class="sbdm-info-card is-sip">
                <span class="sbdm-lbl">SIP / FINGER</span>
                <strong class="sbdm-val-sm">{{ naker?.username_sip || '-' }}</strong>
                <span v-if="naker?.finger_id" class="sbdm-meta-xs">Finger {{ naker.finger_id }}</span>
              </div>

              <div class="sbdm-info-card is-brk1">
                <div class="sbdm-brk-head">
                  <span class="sbdm-lbl">BREAK 1</span>
                  <span v-if="breakInfo.break1_duration" class="sbdm-dur-pill">{{ breakInfo.break1_duration }}</span>
                </div>
                <strong class="sbdm-brk-time">
                  {{ breakInfo.break1_start ? `${breakInfo.break1_start} – ${breakInfo.break1_end || '?'}` : '-' }}
                </strong>
                <span
                  v-if="breakInfo.is_break_swapped && breakInfo.forecast_break1_start && breakInfo.forecast_break1_start !== breakInfo.break1_start"
                  class="sbdm-meta-xs"
                >
                  Awal: {{ breakInfo.forecast_break1_start }}–{{ breakInfo.forecast_break1_end }}
                </span>
                <span v-if="breakInfo.actual_break1_start" class="sbdm-actual-line">
                  Actual: {{ breakInfo.actual_break1_start }}–{{ breakInfo.actual_break1_end || '?' }}
                  <template v-if="breakInfo.actual_break1_status">({{ breakInfo.actual_break1_status }})</template>
                </span>
              </div>

              <div class="sbdm-info-card is-brk2">
                <div class="sbdm-brk-head">
                  <span class="sbdm-lbl">BREAK 2</span>
                  <span v-if="breakInfo.break2_duration" class="sbdm-dur-pill">{{ breakInfo.break2_duration }}</span>
                </div>
                <strong class="sbdm-brk-time">
                  {{ breakInfo.break2_start ? `${breakInfo.break2_start} – ${breakInfo.break2_end || '?'}` : '-' }}
                </strong>
                <span
                  v-if="breakInfo.is_break_swapped && breakInfo.forecast_break2_start && breakInfo.forecast_break2_start !== breakInfo.break2_start"
                  class="sbdm-meta-xs"
                >
                  Awal: {{ breakInfo.forecast_break2_start }}–{{ breakInfo.forecast_break2_end }}
                </span>
                <span v-if="breakInfo.actual_break2_start" class="sbdm-actual-line">
                  Actual: {{ breakInfo.actual_break2_start }}–{{ breakInfo.actual_break2_end || '?' }}
                  <template v-if="breakInfo.actual_break2_status">({{ breakInfo.actual_break2_status }})</template>
                </span>
              </div>
            </div>

            <!-- Info ringkas saat belum ada slot break / libur -->
            <div v-else class="sbdm-empty-break">
              <template v-if="effectiveStatusCategory !== 'ON_DUTY'">
                Naker berstatus <strong>{{ getBreakStatusLabel(effectiveStatusCategory) }}</strong> pada tanggal ini, sehingga tidak memiliki jadwal Break / Cubicle.
              </template>
              <template v-else-if="breakInfo">
                Terdaftar pada Jadwal Break tanggal ini, namun jam Break 1 &amp; Break 2 belum terisi.
              </template>
              <template v-else>
                Menampilkan jadwal dari <strong>Jadwal Final DC</strong>. Jadwal Break Harian tanggal ini belum diunggah Desk Control.
              </template>
            </div>

            <div v-if="displayNote" class="sbdm-note-box">
              <span class="sbdm-lbl">CATATAN DC</span>
              <p class="sbdm-note-text">{{ displayNote }}</p>
            </div>
          </div>

          <!-- Footer -->
          <div class="sbdm-foot">
            <RouterLink
              v-if="naker?.is_me"
              to="/jadwal-break"
              class="sbdm-btn-link"
              @click="emit('close')"
            >
              Buka Halaman Jadwal Break
            </RouterLink>
            <button type="button" class="sbdm-btn-close" @click="emit('close')">
              Tutup
            </button>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.sbdm-backdrop {
  position: fixed;
  inset: 0;
  z-index: 1200;
  background: rgba(15, 23, 42, 0.52);
  backdrop-filter: blur(2px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 16px;
}

.sbdm-sheet {
  width: 100%;
  max-width: 470px;
  max-height: 88dvh;
  background: #ffffff;
  border-radius: 16px;
  border: 1px solid #e2e8f0;
  box-shadow: 0 20px 44px rgba(15, 23, 42, 0.24);
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.sbdm-drag-handle {
  display: none;
}

.sbdm-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  padding: 14px 16px 12px;
  background: #f8fafc;
  border-bottom: 1px solid #e2e8f0;
}

.sbdm-head-left {
  min-width: 0;
  flex: 1;
}

.sbdm-date-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 5px;
  margin-bottom: 5px;
}

.sbdm-date-pill {
  padding: 2px 8px;
  border-radius: 999px;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  color: #1d4ed8;
  font-size: 0.68rem;
  font-weight: 800;
}

.sbdm-today-pill {
  padding: 2px 7px;
  border-radius: 999px;
  background: #fef08a;
  color: #854d0e;
  font-size: 0.64rem;
  font-weight: 900;
}

.sbdm-me-pill {
  padding: 2px 7px;
  border-radius: 999px;
  background: #1d4ed8;
  color: #ffffff;
  font-size: 0.64rem;
  font-weight: 800;
}

.sbdm-name {
  margin: 0;
  font-size: 0.98rem;
  font-weight: 800;
  color: #0f172a;
  line-height: 1.25;
}

.sbdm-sub {
  margin: 2px 0 0;
  font-size: 0.72rem;
  color: #64748b;
  font-weight: 600;
}

.sbdm-close-btn {
  width: 30px;
  height: 30px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #475569;
  font-size: 1.25rem;
  line-height: 1;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  flex-shrink: 0;
}

.sbdm-close-btn:hover {
  background: #f1f5f9;
  color: #0f172a;
}

.sbdm-body {
  padding: 14px 16px;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.sbdm-hero-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 10px 12px;
  border-radius: 12px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
}

.sbdm-lbl {
  display: block;
  font-size: 0.62rem;
  font-weight: 800;
  color: #64748b;
  letter-spacing: 0.04em;
}

.sbdm-shift-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 4px;
}

.sbdm-orig-shift {
  font-size: 0.78rem;
  font-weight: 800;
  color: #b45309;
}

.sbdm-shift-badge {
  min-width: 32px;
  padding: 3px 9px;
  border-radius: 6px;
  font-size: 0.78rem;
  font-weight: 800;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

.sbdm-shift-desc {
  font-size: 0.78rem;
  font-weight: 700;
  color: #1e293b;
}

.sbdm-status-pill {
  padding: 4px 10px;
  border-radius: 999px;
  font-size: 0.71rem;
  font-weight: 800;
  white-space: nowrap;
}

.sbdm-status-pill.st-duty {
  background: #ecfdf5;
  color: #047857;
  border: 1px solid #a7f3d0;
}

.sbdm-status-pill.st-off {
  background: #e2e8f0;
  color: #334155;
}

.sbdm-swap-box {
  padding: 9px 12px;
  border-radius: 10px;
  background: #fffbeb;
  border: 1px solid #fcd34d;
}

.sbdm-swap-box.is-off-swap {
  background: #f1f5f9;
  border-color: #cbd5e1;
}

.sbdm-swap-box.is-brk-swap {
  background: #f5f3ff;
  border-color: #ddd6fe;
}

.sbdm-swap-title {
  font-size: 0.78rem;
  font-weight: 800;
  color: #92400e;
}

.sbdm-swap-box.is-off-swap .sbdm-swap-title {
  color: #1e293b;
}

.sbdm-swap-box.is-brk-swap .sbdm-swap-title {
  color: #5b21b6;
}

.sbdm-swap-sub {
  margin-top: 2px;
  font-size: 0.72rem;
  color: #475569;
}

.sbdm-info-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}

.sbdm-info-card {
  padding: 9px 11px;
  border-radius: 10px;
  border: 1px solid #e2e8f0;
  background: #ffffff;
  display: flex;
  flex-direction: column;
  gap: 3px;
  min-width: 0;
}

.sbdm-info-card.is-cub {
  background: #eff6ff;
  border-color: #bfdbfe;
}

.sbdm-info-card.is-brk1 {
  background: #f0fdfa;
  border-color: #99f6e4;
}

.sbdm-info-card.is-brk2 {
  background: #eff6ff;
  border-color: #dbeafe;
}

.sbdm-cub-val {
  font-size: 1rem;
  font-weight: 900;
  color: #1e3a8a;
}

.sbdm-val-sm {
  font-size: 0.78rem;
  font-weight: 800;
  color: #0f172a;
  word-break: break-word;
}

.sbdm-brk-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 4px;
}

.sbdm-dur-pill {
  font-size: 0.62rem;
  font-weight: 800;
  padding: 1px 5px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.85);
  color: #334155;
  border: 1px solid #cbd5e1;
}

.sbdm-brk-time {
  font-size: 0.88rem;
  font-weight: 800;
  color: #0f172a;
  white-space: nowrap;
}

.sbdm-meta-xs {
  font-size: 0.66rem;
  color: #64748b;
  font-weight: 600;
}

.sbdm-actual-line {
  font-size: 0.66rem;
  font-weight: 700;
  color: #047857;
}

.sbdm-empty-break {
  padding: 10px 12px;
  border-radius: 10px;
  border: 1px dashed #cbd5e1;
  background: #f8fafc;
  font-size: 0.75rem;
  color: #475569;
  line-height: 1.45;
}

.sbdm-note-box {
  padding: 9px 11px;
  border-radius: 10px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
}

.sbdm-note-text {
  margin: 3px 0 0;
  font-size: 0.75rem;
  color: #334155;
  font-weight: 600;
}

.sbdm-foot {
  padding: 10px 16px 12px;
  border-top: 1px solid #e2e8f0;
  background: #f8fafc;
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 8px;
}

.sbdm-btn-link {
  padding: 8px 13px;
  border-radius: 9px;
  background: #ffffff;
  border: 1px solid #99f6e4;
  color: #0f766e;
  font-size: 0.76rem;
  font-weight: 800;
  text-decoration: none;
}

.sbdm-btn-link:hover {
  background: #f0fdfa;
}

.sbdm-btn-close {
  padding: 8px 16px;
  border-radius: 9px;
  border: none;
  background: #2563eb;
  color: #ffffff;
  font-size: 0.78rem;
  font-weight: 700;
  cursor: pointer;
}

.sbdm-btn-close:hover {
  background: #1d4ed8;
}

.sbdm-fade-enter-active,
.sbdm-fade-leave-active {
  transition: opacity 0.14s ease;
}

.sbdm-fade-enter-from,
.sbdm-fade-leave-to {
  opacity: 0;
}

/* Mobile Bottom-Sheet View (360px - 640px) */
@media (max-width: 640px) {
  .sbdm-backdrop {
    padding: 0;
    align-items: flex-end;
  }

  .sbdm-sheet {
    max-width: 100%;
    max-height: 86dvh;
    border-radius: 18px 18px 0 0;
    border-bottom: none;
  }

  .sbdm-drag-handle {
    display: block;
    width: 38px;
    height: 4px;
    border-radius: 999px;
    background: #cbd5e1;
    margin: 8px auto 0;
  }

  .sbdm-head {
    padding: 10px 14px 10px;
  }

  .sbdm-body {
    padding: 12px 14px;
  }

  .sbdm-foot {
    padding: 10px 14px 14px;
  }

  .sbdm-btn-link,
  .sbdm-btn-close {
    flex: 1;
    text-align: center;
    min-height: 38px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
  }
}
</style>
