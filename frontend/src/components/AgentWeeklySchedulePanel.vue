<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import api from '../services/api';
import { useAuthStore } from '../stores/auth';
import ScheduleBreakDetailModal from './ScheduleBreakDetailModal.vue';
import {
  buildMonthWeeksFallback,
  computeWeeklyDailySummary,
  computeWeeklyRowCounts,
  getFinalShiftBadgeClass,
  getFinalShiftLabel,
  isOffSwapEntry,
  resolveShiftCodeForDate,
} from '../utils/finalScheduleHelper';
import {
  exportAgentPersonalScheduleExcel,
  exportFinalScheduleLayananExcel,
  exportTeamLeaderUnderTeamExcel,
} from '../utils/finalScheduleExcelExport';

const props = defineProps({
  embedded: {
    type: Boolean,
    default: false,
  },
  showPersonalStrip: {
    type: Boolean,
    default: true,
  },
  submissionPeriod: {
    type: Object,
    default: null,
  },
});

const emit = defineEmits(['state-change']);

const auth = useAuthStore();

const monthNamesFullId = [
  'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
  'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
];
const monthOptions = monthNamesFullId.map((label, idx) => ({ value: idx + 1, label }));

const nowDate = new Date();
const currentYearDefault = nowDate.getFullYear();
const currentMonthDefault = nowDate.getMonth() + 1;

function getDefaultNextPeriod() {
  const start = new Date(nowDate.getFullYear(), nowDate.getMonth() + 1, 1);
  return {
    year: start.getFullYear(),
    month: start.getMonth() + 1,
    label: `${monthNamesFullId[start.getMonth()]} ${start.getFullYear()}`,
  };
}

const nextPeriod = computed(() => props.submissionPeriod || getDefaultNextPeriod());

const finalMonth = ref(currentMonthDefault);
const finalYear = ref(currentYearDefault);
const finalWeekIndex = ref(1);
const finalWeekKey = ref('');
const finalViewMode = ref('weekly'); // 'weekly' | 'full'
const finalSearch = ref('');
const finalTlFilter = ref('');
const showBreakInWeekly = ref(true);
const finalLoading = ref(false);
const finalLoadedOnce = ref(false);
const exportingScope = ref(''); // '' | 'self' | 'layanan'
const exportNotice = ref('');

const initialFallback = buildMonthWeeksFallback(currentYearDefault, currentMonthDefault, {
  cumulativeUpToCurrent: false,
});
finalWeekKey.value = initialFallback.defaultWeekKey;
const finalData = ref({
  has_schedule: false,
  schedule_locked: false,
  lock_message: '',
  schedule: null,
  available_periods: [],
  month: currentMonthDefault,
  year: currentYearDefault,
  month_name: `${monthNamesFullId[currentMonthDefault - 1]} ${currentYearDefault}`,
  days_in_month: initialFallback.dates.length,
  dates: initialFallback.dates,
  weeks: initialFallback.weeks,
  default_week_index: initialFallback.defaultWeekIndex,
  default_week_key: initialFallback.defaultWeekKey,
  is_h2_window: false,
  is_month_end_h2: false,
  is_week_locked: false,
  user_layanan: auth.userLayanan || '',
  total_in_layanan: 0,
  is_layanan_locked: true,
  is_pure_agent: auth.hasRole('Agent') && !auth.hasRole('TS') && !auth.hasRole('DC') && !auth.hasRole('SPV') && !auth.hasRole('Admin'),
  is_team_leader: false,
  under_team_count: 0,
  under_team_layanans: [],
  under_team_nakers: [],
  my_entry: null,
  layanans: [],
  team_leaders: [],
  shift_codes: [],
  nakers: [],
});

const scheduleScope = ref('layanan'); // 'layanan' | 'under_team'
const underTeamLayananFilter = ref('');

const isPureAgent = computed(() => {
  if (typeof finalData.value?.is_pure_agent === 'boolean') {
    return finalData.value.is_pure_agent;
  }
  const hasTlJab = String(auth.userLayanan || '').toUpperCase().includes('TEAM LEADER');
  return auth.hasRole('Agent')
    && !auth.hasRole('TS')
    && !auth.hasRole('DC')
    && !auth.hasRole('SPV')
    && !auth.hasRole('Admin')
    && !hasTlJab;
});

const underTeamNakers = computed(() => finalData.value?.under_team_nakers || []);
const isTeamLeader = computed(() => Boolean(finalData.value?.is_team_leader) || underTeamNakers.value.length > 0);
const activeScopeTotalCount = computed(() => (
  scheduleScope.value === 'under_team' && underTeamNakers.value.length > 0
    ? underTeamNakers.value.length
    : (finalData.value?.total_in_layanan || (finalData.value?.nakers || []).length)
));
const activeScopeLayananLabel = computed(() => (
  scheduleScope.value === 'under_team' && underTeamNakers.value.length > 0
    ? `Under Team ${auth.user?.name || 'Saya'}`
    : (finalData.value?.user_layanan || '-')
));

const hasNextMonthUploaded = computed(() => {
  const nY = Number(nextPeriod.value.year);
  const nM = Number(nextPeriod.value.month);
  return (finalData.value?.available_periods || []).some(
    ap => Number(ap.tahun) === nY && Number(ap.bulan) === nM
  );
});

const isFinalCurrentMonth = computed(
  () => Number(finalMonth.value) === currentMonthDefault && Number(finalYear.value) === currentYearDefault
);
const isFinalNextMonth = computed(
  () => Number(finalMonth.value) === Number(nextPeriod.value.month) && Number(finalYear.value) === Number(nextPeriod.value.year)
);

function getWeekIdentifier(wk) {
  if (!wk) return '';
  return wk.week_key || String(wk.week_index);
}

const activeFinalWeek = computed(() => {
  const weeks = finalData.value?.weeks || [];
  if (!weeks.length) return null;
  if (finalWeekKey.value) {
    const byKey = weeks.find(w => getWeekIdentifier(w) === finalWeekKey.value);
    if (byKey) return byKey;
  }
  return weeks.find(w => w.week_index === finalWeekIndex.value) || weeks[0];
});

const activeFinalWeekDates = computed(() => {
  const dates = finalData.value?.dates || [];
  const wk = activeFinalWeek.value;
  if (!wk) return [];
  if (wk.week_key && dates.some(d => d.week_key)) {
    return dates.filter(d => d.week_key === wk.week_key);
  }
  const days = wk.days || [];
  if (!days.length) return [];
  const daySet = new Set(days);
  return dates.filter(d => daySet.has(d.day));
});

const displayedFinalDates = computed(() => {
  if (finalViewMode.value === 'full') {
    return finalData.value?.dates || [];
  }
  return activeFinalWeekDates.value;
});

const displayedFinalDayNumbers = computed(() => {
  return displayedFinalDates.value.map(d => d.day);
});

const filteredFinalNakers = computed(() => {
  const isUnderTeam = scheduleScope.value === 'under_team' && underTeamNakers.value.length > 0;
  let list = isUnderTeam ? underTeamNakers.value : (finalData.value?.nakers || []);
  const wkKey = finalViewMode.value === 'weekly' ? activeFinalWeek.value?.week_key : null;
  if (wkKey) {
    list = list.filter(nk => !Array.isArray(nk.visible_in_weeks) || nk.visible_in_weeks.includes(wkKey));
  }
  if (isUnderTeam) {
    if (underTeamLayananFilter.value) {
      const targetLay = underTeamLayananFilter.value.trim().toLowerCase();
      list = list.filter(nk => (nk.layanan || '').trim().toLowerCase() === targetLay);
    }
  } else if (!isPureAgent.value && finalTlFilter.value) {
    const tlTarget = finalTlFilter.value.trim().toLowerCase();
    list = list.filter(nk => (nk.team_leader || '').trim().toLowerCase() === tlTarget);
  }
  const q = finalSearch.value.trim().toLowerCase();
  if (q) {
    list = list.filter(nk =>
      (nk.nama || '').toLowerCase().includes(q)
      || (nk.username_sip || '').toLowerCase().includes(q)
      || (isUnderTeam && (nk.layanan || '').toLowerCase().includes(q))
      || (!isPureAgent.value && (nk.team_leader || '').toLowerCase().includes(q))
    );
  }
  const meRows = [];
  const otherRows = [];
  for (const nk of list) {
    if (nk.is_me) {
      meRows.push(nk);
    } else {
      otherRows.push(nk);
    }
  }
  return [...meRows, ...otherRows];
});

const finalWeeklyDailySummary = computed(() => {
  return computeWeeklyDailySummary(filteredFinalNakers.value, displayedFinalDates.value);
});

const myFinalWeekSummary = computed(() => {
  const me = finalData.value?.my_entry;
  if (!me || !activeFinalWeek.value || activeFinalWeek.value.has_schedule === false) return null;
  return computeWeeklyRowCounts(me, activeFinalWeek.value.days || [], activeFinalWeekDates.value);
});

const myDisplayedSummary = computed(() => {
  const me = finalData.value?.my_entry;
  if (!me || !displayedFinalDates.value.length) return null;
  return computeWeeklyRowCounts(me, displayedFinalDayNumbers.value, displayedFinalDates.value);
});

const activePeriodLabel = computed(() => {
  if (finalData.value?.month_name) {
    return finalData.value.month_name;
  }
  const wk = activeFinalWeek.value;
  if (wk?.year && wk?.month && monthNamesFullId[wk.month - 1]) {
    return `${monthNamesFullId[wk.month - 1]} ${wk.year}`;
  }
  return `${monthNamesFullId[finalMonth.value - 1]} ${finalYear.value}`;
});

function selectWeekTab(wk) {
  if (!wk) return;
  finalWeekKey.value = getWeekIdentifier(wk);
  finalWeekIndex.value = wk.week_index;
}

async function fetchFinalTeamMatrix({ auto = false, weekMode = 'default' } = {}) {
  finalLoading.value = true;
  try {
    const params = {
      month: finalMonth.value,
      year: finalYear.value,
      auto: auto ? 1 : 0,
    };
    const { data } = await api.get('/cuti/final-schedules/matrix', { params });
    if (data) {
      finalData.value = data;
      finalLoadedOnce.value = true;
      if (data.month) finalMonth.value = Number(data.month);
      if (data.year) finalYear.value = Number(data.year);

      const weeks = data.weeks || [];
      if (weekMode === 'last' && weeks.length > 0) {
        selectWeekTab(weeks[weeks.length - 1]);
      } else if (weekMode === 'first' && weeks.length > 0) {
        selectWeekTab(weeks[0]);
      } else {
        const defKey = data.default_week_key;
        const matched = (defKey && weeks.find(w => getWeekIdentifier(w) === defKey))
          || weeks.find(w => w.week_index === Number(data.default_week_index))
          || weeks[0];
        if (matched) {
          selectWeekTab(matched);
        } else {
          finalWeekKey.value = '';
          finalWeekIndex.value = Number(data.default_week_index) || 1;
        }
      }
      finalTlFilter.value = '';
      underTeamLayananFilter.value = '';
      if (!(data.under_team_nakers || []).length) {
        scheduleScope.value = 'layanan';
      }
    }
  } catch (err) {
    console.error('Failed to load weekly final schedule matrix:', err);
  } finally {
    finalLoading.value = false;
  }
}

function onFinalPeriodChanged() {
  fetchFinalTeamMatrix({ auto: false, weekMode: 'default' });
}

function prevFinalMonth() {
  if (finalMonth.value <= 1) {
    finalMonth.value = 12;
    finalYear.value -= 1;
  } else {
    finalMonth.value -= 1;
  }
  fetchFinalTeamMatrix({ auto: false, weekMode: 'default' });
}

function nextFinalMonth() {
  if (finalMonth.value >= 12) {
    finalMonth.value = 1;
    finalYear.value += 1;
  } else {
    finalMonth.value += 1;
  }
  fetchFinalTeamMatrix({ auto: false, weekMode: 'default' });
}

function jumpToFinalCurrentMonth() {
  finalMonth.value = currentMonthDefault;
  finalYear.value = currentYearDefault;
  fetchFinalTeamMatrix({ auto: false, weekMode: 'default' });
}

function jumpToFinalNextMonth() {
  finalMonth.value = Number(nextPeriod.value.month);
  finalYear.value = Number(nextPeriod.value.year);
  fetchFinalTeamMatrix({ auto: false, weekMode: 'first' });
}

function jumpToUploadedPeriod(period) {
  if (!period) return;
  finalMonth.value = Number(period.bulan);
  finalYear.value = Number(period.tahun);
  fetchFinalTeamMatrix({ auto: false, weekMode: 'default' });
}

function jumpToCurrentWeek() {
  jumpToFinalCurrentMonth();
}

async function handleExportPersonalSchedule() {
  if (exportingScope.value || !finalData.value?.my_entry) return;
  exportingScope.value = 'self';
  exportNotice.value = '';
  try {
    const fileName = await exportAgentPersonalScheduleExcel({
      matrixData: finalData.value,
      myEntry: finalData.value.my_entry,
      activeWeek: activeFinalWeek.value,
      viewMode: finalViewMode.value,
    });
    exportNotice.value = `Berhasil unduh ${fileName}`;
    setTimeout(() => { exportNotice.value = ''; }, 4000);
  } catch (err) {
    console.error('Export personal schedule error:', err);
    exportNotice.value = 'Gagal mengekspor jadwal pribadi ke Excel.';
  } finally {
    exportingScope.value = '';
  }
}

async function handleExportLayananSchedule() {
  if (exportingScope.value || !(finalData.value?.nakers || []).length) return;
  exportingScope.value = 'layanan';
  exportNotice.value = '';
  try {
    const fileName = await exportFinalScheduleLayananExcel({
      matrixData: finalData.value,
      nakers: finalData.value.nakers || [],
      layananLabel: finalData.value.user_layanan || auth.userLayanan || 'LAYANAN',
      activeWeek: activeFinalWeek.value,
      viewMode: finalViewMode.value,
      splitByLayanan: false,
    });
    exportNotice.value = `Berhasil unduh ${fileName}`;
    setTimeout(() => { exportNotice.value = ''; }, 4000);
  } catch (err) {
    console.error('Export layanan schedule error:', err);
    exportNotice.value = 'Gagal mengekspor jadwal layanan ke Excel.';
  } finally {
    exportingScope.value = '';
  }
}

async function handleExportUnderTeamSchedule() {
  if (exportingScope.value || !underTeamNakers.value.length) return;
  exportingScope.value = 'under_team';
  exportNotice.value = '';
  try {
    const fileName = await exportTeamLeaderUnderTeamExcel({
      matrixData: finalData.value,
      underTeamNakers: underTeamNakers.value,
      tlName: auth.user?.name || 'Team Leader',
      activeWeek: activeFinalWeek.value,
      viewMode: finalViewMode.value,
    });
    exportNotice.value = `Berhasil unduh ${fileName}`;
    setTimeout(() => { exportNotice.value = ''; }, 4000);
  } catch (err) {
    console.error('Export under-team schedule error:', err);
    exportNotice.value = 'Gagal mengekspor jadwal under team ke Excel.';
  } finally {
    exportingScope.value = '';
  }
}

function getBreakOverrideForDate(nk, d) {
  if (!nk || !d?.date) return null;
  return nk.break_daily_by_date?.[d.date] || null;
}

const hasBreakDataInDisplayedDates = computed(() => {
  const list = filteredFinalNakers.value || [];
  const dates = displayedFinalDates.value || [];
  for (const d of dates) {
    if (!d?.date) continue;
    for (const nk of list) {
      if (nk?.break_daily_by_date?.[d.date]) return true;
    }
  }
  return false;
});

function formatMatrixCellTooltip(nk, d) {
  const code = resolveShiftCodeForDate(nk, d);
  const ov = getBreakOverrideForDate(nk, d);
  let base = `${nk.nama} • ${d.date} • ${getFinalShiftLabel(code)}`;
  if (!ov) return base;
  const parts = [base];
  if (ov.is_shift_swapped) {
    const origTxt = ov.original_shift_code ? ` (Awal: ${ov.original_shift_code} -> ${ov.shift_code || code})` : '';
    parts.push(`Tukar ${isOffSwapEntry(ov) ? 'OFF' : 'Shift'}${ov.swapped_with ? ' dengan ' + ov.swapped_with : ''}${origTxt}`);
  }
  if (ov.cubicle) parts.push(`Cubicle: ${ov.cubicle}`);
  if (ov.break1_start) parts.push(`Break 1: ${ov.break1_start}-${ov.break1_end || ''}`);
  if (ov.break2_start) parts.push(`Break 2: ${ov.break2_start}-${ov.break2_end || ''}`);
  parts.push('Klik untuk detail modal');
  return parts.join(' • ');
}

const breakModalState = ref({
  open: false,
  naker: null,
  day: null,
  shiftCode: '',
  breakInfo: null,
});

function openCellBreakModal(nk, d) {
  if (!nk || !d) return;
  const code = resolveShiftCodeForDate(nk, d);
  const ov = getBreakOverrideForDate(nk, d);
  if (!code && !ov) return;
  breakModalState.value = {
    open: true,
    naker: nk,
    day: d,
    shiftCode: code,
    breakInfo: ov,
  };
}

function closeCellBreakModal() {
  breakModalState.value.open = false;
}

defineExpose({
  refresh: () => fetchFinalTeamMatrix({ auto: !finalLoadedOnce.value, weekMode: 'default' }),
  exportPersonal: handleExportPersonalSchedule,
  exportLayanan: handleExportLayananSchedule,
  exportUnderTeam: handleExportUnderTeamSchedule,
});

watch(
  [finalLoading, finalLoadedOnce, finalData, activeFinalWeek, activeFinalWeekDates, myFinalWeekSummary, finalMonth, finalYear],
  () => {
    const curWkHasSched = activeFinalWeek.value ? activeFinalWeek.value.has_schedule !== false : false;
    emit('state-change', {
      loading: finalLoading.value,
      loadedOnce: finalLoadedOnce.value,
      hasSchedule: Boolean(finalData.value?.has_schedule) && curWkHasSched,
      monthName: activePeriodLabel.value,
      activeWeek: activeFinalWeek.value
        ? {
            week_index: activeFinalWeek.value.week_index,
            week_key: activeFinalWeek.value.week_key,
            label: activeFinalWeek.value.label,
            range_label: activeFinalWeek.value.range_label,
          }
        : null,
      activeWeekDates: activeFinalWeekDates.value || [],
      myEntryDays: finalData.value?.my_entry?.days || null,
      myEntryDaysByDate: finalData.value?.my_entry?.days_by_date || null,
      myEntryBreakDailyByDate: finalData.value?.my_entry?.break_daily_by_date || null,
      myWeekSummary: myFinalWeekSummary.value,
    });
  },
  { immediate: true, deep: true }
);

onMounted(() => {
  fetchFinalTeamMatrix({ auto: true, weekMode: 'default' });
});
</script>

<template>
  <section :class="embedded ? 'awsp-embedded' : 'awsp-card'">
    <!-- Header Utama (jika di layer utama dashboard agent) -->
    <div class="awsp-head">
      <div class="awsp-head-left">
        <div class="awsp-title-row">
          <span class="awsp-badge">{{ finalViewMode === 'full' ? '📅 JADWAL FULL BULAN' : '📅 JADWAL MINGGUAN' }}</span>
          <span class="awsp-layanan-chip">
            Layanan: <strong>{{ finalData.user_layanan || auth.userLayanan || '-' }}</strong>
            <template v-if="finalData.has_schedule"> ({{ finalData.total_in_layanan || 0 }} Naker)</template>
          </span>
        </div>
        <p v-if="!embedded" class="awsp-sub">
          <template v-if="showPersonalStrip">Jadwal kerja Anda &amp; rekan satu layanan</template>
          <template v-else>Jadwal kerja tim satu layanan</template>
          dari <strong>Jadwal Final DC</strong>
          <template v-if="finalData.schedule"> &bull; {{ finalData.schedule.title }}</template>
        </p>
      </div>

      <div class="awsp-month-controls">
        <button type="button" class="awsp-nav-btn is-prev" @click="prevFinalMonth" title="Bulan Sebelumnya">&larr;</button>
        <select v-model="finalMonth" @change="onFinalPeriodChanged" class="awsp-select-sm" title="Pilih Bulan Jadwal">
          <option v-for="m in monthOptions" :key="'awm-' + m.value" :value="m.value">{{ m.label }}</option>
        </select>
        <input
          v-model.number="finalYear"
          @change="onFinalPeriodChanged"
          type="number"
          min="2020"
          max="2050"
          class="awsp-year-input"
          title="Pilih Tahun Jadwal"
        />
        <button type="button" class="awsp-nav-btn is-next" @click="nextFinalMonth" title="Bulan Berikutnya">&rarr;</button>
        <button
          type="button"
          class="awsp-quick-btn"
          :class="{ active: isFinalCurrentMonth }"
          @click="jumpToFinalCurrentMonth"
        >
          Bulan Ini
        </button>
        <button
          type="button"
          class="awsp-quick-btn"
          :class="{ active: isFinalNextMonth, 'has-uploaded': hasNextMonthUploaded }"
          @click="jumpToFinalNextMonth"
          :title="`Lihat jadwal ${nextPeriod.label}${hasNextMonthUploaded ? ' (Sudah Diupload DC)' : ''}`"
        >
          <span v-if="hasNextMonthUploaded" class="wk-now-dot" title="Sudah diunggah DC"></span>
          <span>Bulan Depan</span>
        </button>
        <div class="awsp-mode-switch" role="group" aria-label="Mode tampilan jadwal">
          <button
            type="button"
            class="awsp-mode-btn"
            :class="{ active: finalViewMode === 'weekly' }"
            @click="finalViewMode = 'weekly'"
          >
            Per Minggu
          </button>
          <button
            type="button"
            class="awsp-mode-btn"
            :class="{ active: finalViewMode === 'full' }"
            @click="finalViewMode = 'full'"
          >
            Full Bulan ({{ finalData.dates?.length || 0 }} Hari)
          </button>
        </div>
        <button
          type="button"
          class="awsp-nav-btn awsp-refresh-sq"
          @click="fetchFinalTeamMatrix({ auto: false, weekMode: 'default' })"
          :disabled="finalLoading"
          title="Muat ulang jadwal"
        >
          ↻
        </button>
      </div>
    </div>

    <div class="awsp-body">
      <div v-if="finalLoading" class="awsp-loading-box">
        Memuat jadwal mingguan layanan {{ finalData.user_layanan || auth.userLayanan || '' }}...
      </div>

      <div v-else-if="!finalData.has_schedule" class="awsp-empty-box">
        <div>
          <strong>
            {{ finalData.schedule_locked
              ? (finalData.lock_message || 'Periode jadwal bulan depan belum dibuka.')
              : `Belum ada Jadwal Final yang diunggah Desk Control untuk ${activePeriodLabel}.` }}
          </strong>
          <p class="awsp-empty-sub">
            Setelah DC mengunggah Jadwal Final, jadwal mingguan Anda dan rekan satu layanan akan tampil langsung di sini.
          </p>
        </div>
        <div v-if="finalData.available_periods?.length" class="awsp-period-jump-row">
          <span>Periode tersedia:</span>
          <button
            v-for="ap in finalData.available_periods"
            :key="'ap-' + ap.tahun + '-' + ap.bulan"
            type="button"
            class="awsp-jump-period-btn"
            @click="jumpToUploadedPeriod(ap)"
          >
            📅 Buka {{ ap.label }}
          </button>
        </div>
      </div>

      <template v-else>
        <!-- Switch Tampilan khusus Team Leader: Rekan TL vs Under Team Saya -->
        <div v-if="isTeamLeader && underTeamNakers.length > 0" class="awsp-tl-scope-bar">
          <div class="awsp-tl-scope-tabs" role="tablist" aria-label="Tampilan Tim">
            <button
              type="button"
              class="awsp-tl-tab"
              :class="{ active: scheduleScope === 'layanan' }"
              @click="scheduleScope = 'layanan'"
            >
              👥 Rekan Layanan ({{ finalData.total_in_layanan || 0 }})
            </button>
            <button
              type="button"
              class="awsp-tl-tab"
              :class="{ active: scheduleScope === 'under_team' }"
              @click="scheduleScope = 'under_team'"
            >
              🎯 Under Team Saya ({{ underTeamNakers.length }})
            </button>
          </div>
          <span v-if="finalData.under_team_layanans?.length" class="awsp-tl-meta">
            Bawahan pada {{ finalData.under_team_layanans.join(', ') }}
          </span>
        </div>

        <!-- Bar Pilihan Periode Terupload (Jika lebih dari 1 bulan telah diunggah DC) -->
        <div v-if="finalData.available_periods?.length > 1" class="awsp-uploaded-periods-strip">
          <span class="awsp-up-lbl">Arsip Jadwal Terunggah:</span>
          <button
            v-for="ap in finalData.available_periods"
            :key="'up-' + ap.tahun + '-' + ap.bulan"
            type="button"
            class="awsp-up-btn"
            :class="{ active: Number(ap.bulan) === Number(finalMonth) && Number(ap.tahun) === Number(finalYear) }"
            @click="jumpToUploadedPeriod(ap)"
          >
            📅 {{ ap.label }}
          </button>
        </div>

        <!-- Bar Pilihan Minggu / Info Full Bulan + Legenda -->
        <div class="awsp-week-bar">
          <div v-if="finalViewMode === 'weekly'" class="awsp-week-pills">
            <button
              v-for="wk in finalData.weeks"
              :key="'wk-' + getWeekIdentifier(wk)"
              type="button"
              class="awsp-week-btn"
              :class="{
                active: getWeekIdentifier(activeFinalWeek) === getWeekIdentifier(wk),
                'is-current': wk.is_current_week,
              }"
              @click="selectWeekTab(wk)"
            >
              <span v-if="wk.is_current_week" class="wk-now-dot" title="Minggu Ini"></span>
              <span>{{ wk.label }}</span>
              <small>({{ wk.range_label }})</small>
            </button>
          </div>
          <div v-else class="awsp-full-info">
            Menampilkan keseluruhan jadwal tanggal 1–{{ finalData.dates?.length || 31 }} (<strong>{{ activePeriodLabel }}</strong>) &bull; Geser tabel ke kanan untuk melihat seluruh tanggal.
          </div>

          <div class="awsp-week-right">
            <div class="awsp-legend-mini">
              <span class="leg-chip fs-badge-po">P/O</span>
              <span class="leg-chip fs-badge-fg">F/G</span>
              <span class="leg-chip fs-badge-ai">A/I</span>
              <span class="leg-chip fs-badge-off">L: OFF</span>
              <span class="leg-chip fs-badge-cuti">CUTI</span>
              <span class="leg-chip fs-badge-ctd">CTD</span>
            </div>
            <button
              v-if="finalViewMode === 'weekly'"
              type="button"
              class="awsp-quick-btn"
              :class="{ active: isFinalCurrentMonth && activeFinalWeek?.is_current_week }"
              @click="jumpToCurrentWeek"
            >
              Minggu Ini
            </button>
          </div>
        </div>

        <!-- Ringkasan Jadwal Pribadi -->
        <div v-if="showPersonalStrip && finalData.my_entry && displayedFinalDates.length && (finalViewMode === 'full' || !activeFinalWeek || activeFinalWeek.has_schedule !== false)" class="awsp-my-week-strip">
          <div class="mws-head">
            <span class="mws-title">
              👤 Jadwal Anda — {{ finalViewMode === 'full' ? activePeriodLabel : `${activeFinalWeek?.label || ''} (${activeFinalWeek?.range_label || ''})` }}
            </span>
            <span v-if="myDisplayedSummary" class="mws-stats">
              Shift: <strong>{{ myDisplayedSummary.shift }}</strong> &bull;
              OFF (L): <strong>{{ myDisplayedSummary.off }}</strong>
              <template v-if="myDisplayedSummary.cuti > 0"> &bull; Cuti: <strong>{{ myDisplayedSummary.cuti }}</strong></template>
            </span>
          </div>
          <div class="mws-days" :class="{ 'is-scroll': finalViewMode === 'full' }">
            <div
              v-for="d in displayedFinalDates"
              :key="'mws-' + d.date"
              class="mws-day-chip is-clickable-chip"
              :class="{ 'is-today': d.is_today, 'is-wknd': d.is_weekend }"
              role="button"
              tabindex="0"
              @click="openCellBreakModal(finalData.my_entry, d)"
              @keydown.enter.prevent="openCellBreakModal(finalData.my_entry, d)"
            >
              <span class="mws-d-lbl">{{ d.day_name }} {{ d.day }}</span>
              <span
                v-if="resolveShiftCodeForDate(finalData.my_entry, d)"
                class="fs-badge"
                :class="getFinalShiftBadgeClass(resolveShiftCodeForDate(finalData.my_entry, d))"
              >
                {{ resolveShiftCodeForDate(finalData.my_entry, d) }}
              </span>
              <span v-else class="mws-dash">-</span>
            </div>
          </div>
        </div>

        <div v-if="finalViewMode === 'weekly' && activeFinalWeek && activeFinalWeek.has_schedule === false" class="awsp-empty-box">
          <div>
            <strong>Jadwal {{ activeFinalWeek.label }} ({{ activeFinalWeek.range_label }}) belum diunggah Desk Control.</strong>
            <p class="awsp-empty-sub">
              Begitu Desk Control mengunggah Jadwal Final bulan berikutnya, jadwal {{ activeFinalWeek.label }} akan tampil otomatis di tab ini.
            </p>
          </div>
        </div>

        <template v-else>
          <!-- Filter Pencarian, TL (disembunyikan untuk Agent), & Tombol Export -->
        <div class="awsp-matrix-filters">
          <input
            v-model="finalSearch"
            type="text"
            :placeholder="isPureAgent ? 'Cari nama rekan satu layanan...' : (scheduleScope === 'under_team' ? 'Cari nama anggota tim / layanan...' : 'Cari nama rekan satu layanan / TL...')"
            class="awsp-search-input"
          />
          <select
            v-if="scheduleScope === 'under_team' && (finalData.under_team_layanans || []).length > 1"
            v-model="underTeamLayananFilter"
            class="awsp-select-sm awsp-select-layanan"
          >
            <option value="">Semua Layanan Tim ({{ underTeamNakers.length }})</option>
            <option v-for="lay in finalData.under_team_layanans" :key="'utl-' + lay" :value="lay">{{ lay }}</option>
          </select>
          <select
            v-else-if="!isPureAgent && finalData.team_leaders && finalData.team_leaders.length > 1"
            v-model="finalTlFilter"
            class="awsp-select-sm awsp-select-layanan"
          >
            <option value="">Semua Team Leader ({{ finalData.total_in_layanan || 0 }})</option>
            <option v-for="tl in finalData.team_leaders" :key="'ftl-' + tl" :value="tl">TL: {{ tl }}</option>
          </select>

          <div class="awsp-export-actions">
            <button
              type="button"
              class="awsp-export-btn is-self"
              :disabled="Boolean(exportingScope) || !finalData.my_entry"
              @click="handleExportPersonalSchedule"
              :title="finalData.my_entry ? 'Export jadwal pribadi Anda ke Excel (.xlsx)' : 'Data jadwal pribadi Anda tidak ditemukan pada jadwal layanan ini'"
            >
              {{ exportingScope === 'self' ? 'Menyiapkan...' : '📥 Export Jadwal Saya' }}
            </button>
            <button
              type="button"
              class="awsp-export-btn is-layanan"
              :disabled="Boolean(exportingScope) || !(finalData.nakers || []).length"
              @click="handleExportLayananSchedule"
              :title="`Export seluruh jadwal rekan layanan ${finalData.user_layanan || ''} ke Excel (.xlsx)`"
            >
              {{ exportingScope === 'layanan' ? 'Menyiapkan...' : '📊 Export Per Layanan' }}
            </button>
            <button
              v-if="isTeamLeader"
              type="button"
              class="awsp-export-btn is-under-team"
              :disabled="Boolean(exportingScope) || !underTeamNakers.length"
              @click="handleExportUnderTeamSchedule"
              :title="underTeamNakers.length ? `Download jadwal ${underTeamNakers.length} naker di bawah tim Anda ke Excel (.xlsx)` : 'Belum ada anggota under team yang terpetakan di jadwal ini'"
            >
              {{ exportingScope === 'under_team' ? 'Menyiapkan...' : `🎯 Export Under Team (${underTeamNakers.length})` }}
            </button>
            <button
              v-if="finalViewMode === 'weekly' && hasBreakDataInDisplayedDates"
              type="button"
              class="awsp-export-btn is-break-toggle"
              :class="{ 'is-on': showBreakInWeekly }"
              @click="showBreakInWeekly = !showBreakInWeekly"
              title="Tampilkan atau sembunyikan jam Break 1, Break 2 & Cubicle langsung pada tabel mingguan"
            >
              {{ showBreakInWeekly ? '☕ Break: Tampil' : '☕ Break: Sembunyi' }}
            </button>
            <RouterLink
              v-if="hasBreakDataInDisplayedDates"
              to="/jadwal-break"
              class="awsp-export-btn is-break-link"
              title="Buka halaman detail Jadwal Break Harian"
            >
              ☕ Detail Break
            </RouterLink>
            <span v-if="exportNotice" class="awsp-export-toast">{{ exportNotice }}</span>
          </div>

          <span class="awsp-team-counter">
            Menampilkan <strong>{{ filteredFinalNakers.length }}</strong> dari <strong>{{ activeScopeTotalCount }}</strong> naker ({{ activeScopeLayananLabel }})
          </span>
        </div>

        <div v-if="filteredFinalNakers.length === 0" class="awsp-empty-box">
          <template v-if="!finalData.user_layanan">
            Layanan akun Anda belum terhubung dengan data Jadwal Final ini. Hubungi Desk Control untuk sinkronisasi profil layanan.
          </template>
          <template v-else>
            Tidak ada rekan kerja di layanan <strong>{{ finalData.user_layanan }}</strong> yang cocok dengan pencarian Anda.
          </template>
        </div>

        <div v-else class="awsp-table-scroll" :class="{ 'is-compact': !embedded, 'is-full-month': finalViewMode === 'full' }">
          <table class="awsp-matrix-table">
            <thead>
              <tr>
                <th class="sticky-no">NO</th>
                <th class="sticky-nama">NAMA &amp; TEAM LEADER</th>
                <th
                  v-for="d in displayedFinalDates"
                  :key="'mh-' + d.date"
                  class="th-day th-week-day"
                  :class="{ 'is-wknd': d.is_weekend, 'is-today-col': d.is_today }"
                >
                  <div class="th-d-num">
                    {{ d.day }}
                    <span v-if="d.is_today" class="th-today-tag">HARI INI</span>
                  </div>
                  <div class="th-d-name">{{ d.day_name }}</div>
                </th>
                <th class="th-sum sum-shift">SHIFT</th>
                <th class="th-sum sum-l">L</th>
                <th class="th-sum sum-cuti">CUTI</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(nk, idx) in filteredFinalNakers"
                :key="'mr-' + (nk.id || nk.nama)"
                :class="{ 'is-me': nk.is_me }"
              >
                <td class="sticky-no">{{ idx + 1 }}</td>
                <td class="sticky-nama">
                  <div class="mn-name-row">
                    <span class="mn-name">{{ nk.nama }}</span>
                    <span v-if="nk.is_me" class="mn-me-badge">★ ANDA</span>
                  </div>
                  <div class="mn-lay">
                    {{ nk.layanan || '-' }}
                    <span v-if="nk.team_leader"> &bull; TL: {{ nk.team_leader }}</span>
                  </div>
                </td>
                <td
                  v-for="d in displayedFinalDates"
                  :key="'mc-' + (nk.id || nk.nama) + '-' + d.date"
                  class="td-day td-week-day"
                  :class="{
                    'is-wknd': d.is_weekend,
                    'is-today-col': d.is_today,
                    'is-break-swapped-col': getBreakOverrideForDate(nk, d)?.is_shift_swapped,
                    'is-cell-interactive': Boolean(resolveShiftCodeForDate(nk, d) || getBreakOverrideForDate(nk, d)),
                  }"
                  :title="formatMatrixCellTooltip(nk, d)"
                  @click="openCellBreakModal(nk, d)"
                >
                  <button
                    v-if="resolveShiftCodeForDate(nk, d) || getBreakOverrideForDate(nk, d)"
                    type="button"
                    class="td-cell-stack td-cell-btn"
                  >
                    <span
                      v-if="resolveShiftCodeForDate(nk, d)"
                      class="fs-badge"
                      :class="getFinalShiftBadgeClass(resolveShiftCodeForDate(nk, d))"
                    >
                      {{ resolveShiftCodeForDate(nk, d) }}
                      <span v-if="getBreakOverrideForDate(nk, d)?.is_shift_swapped" class="fs-swap-dot" aria-hidden="true">⇄</span>
                    </span>
                    <span v-else class="td-dash">-</span>

                    <template v-if="finalViewMode === 'weekly' && showBreakInWeekly && getBreakOverrideForDate(nk, d)">
                      <span
                        v-if="getBreakOverrideForDate(nk, d).is_shift_swapped && getBreakOverrideForDate(nk, d).original_shift_code"
                        class="cell-swap-trans"
                        :class="{ 'is-off-swap': isOffSwapEntry(getBreakOverrideForDate(nk, d)) }"
                      >
                        {{ getBreakOverrideForDate(nk, d).original_shift_code }}&rarr;{{ resolveShiftCodeForDate(nk, d) }}
                        <template v-if="isOffSwapEntry(getBreakOverrideForDate(nk, d))"> OFF</template>
                      </span>
                      <span v-if="getBreakOverrideForDate(nk, d).cubicle" class="cell-cub-mini">
                        {{ getBreakOverrideForDate(nk, d).cubicle }}
                      </span>
                      <span v-if="getBreakOverrideForDate(nk, d).break1_start" class="cell-brk-mini">
                        B1 {{ getBreakOverrideForDate(nk, d).break1_start }}–{{ getBreakOverrideForDate(nk, d).break1_end || '' }}
                      </span>
                      <span v-if="getBreakOverrideForDate(nk, d).break2_start" class="cell-brk-mini is-b2">
                        B2 {{ getBreakOverrideForDate(nk, d).break2_start }}–{{ getBreakOverrideForDate(nk, d).break2_end || '' }}
                      </span>
                      <span
                        v-if="getBreakOverrideForDate(nk, d).cubicle || getBreakOverrideForDate(nk, d).break1_start || getBreakOverrideForDate(nk, d).break2_start"
                        class="cell-brk-mobile-pill"
                        aria-hidden="true"
                      >
                        Break
                      </span>
                    </template>
                  </button>
                  <span v-else class="td-dash">-</span>
                </td>
                <td class="td-sum text-emerald">
                  {{ computeWeeklyRowCounts(nk, displayedFinalDayNumbers, displayedFinalDates).shift }}
                </td>
                <td class="td-sum text-off-dark">
                  {{ computeWeeklyRowCounts(nk, displayedFinalDayNumbers, displayedFinalDates).off }}
                </td>
                <td class="td-sum text-purple">
                  {{ computeWeeklyRowCounts(nk, displayedFinalDayNumbers, displayedFinalDates).cuti }}
                </td>
              </tr>
            </tbody>
            <tfoot>
              <tr class="awsp-wk-foot">
                <td class="sticky-no"></td>
                <td class="sticky-nama"><strong>ON DUTY / OFF (L) / CUTI</strong></td>
                <td
                  v-for="d in displayedFinalDates"
                  :key="'wf-' + d.date"
                  class="td-wk-foot"
                  :class="{ 'is-wknd': d.is_weekend, 'is-today-col': d.is_today }"
                >
                  <span class="text-emerald">{{ (finalWeeklyDailySummary[d.date] || finalWeeklyDailySummary[d.day])?.onDuty || 0 }}</span> /
                  <span class="text-off-dark">{{ (finalWeeklyDailySummary[d.date] || finalWeeklyDailySummary[d.day])?.off || 0 }}</span> /
                  <span class="text-purple">{{ (finalWeeklyDailySummary[d.date] || finalWeeklyDailySummary[d.day])?.leave || 0 }}</span>
                </td>
                <td colspan="3" class="td-wk-foot">Total: {{ filteredFinalNakers.length }} Org</td>
              </tr>
            </tfoot>
          </table>
        </div>
        </template>
      </template>
    </div>

    <ScheduleBreakDetailModal
      :open="breakModalState.open"
      :naker="breakModalState.naker"
      :day="breakModalState.day"
      :shift-code="breakModalState.shiftCode"
      :break-info="breakModalState.breakInfo"
      @close="closeCellBreakModal"
    />
  </section>
</template>

<style scoped>
.awsp-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 16px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
  display: flex;
  flex-direction: column;
  overflow: hidden;
  min-width: 0;
}
.awsp-embedded {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.awsp-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px 16px;
  padding: 12px 18px;
  background: #f8fafc;
  border-bottom: 1px solid #e2e8f0;
}
.awsp-embedded .awsp-head {
  padding: 8px 12px;
  border-radius: 10px;
  border: 1px solid #e2e8f0;
}
.awsp-head-left {
  display: flex;
  flex-direction: column;
  gap: 3px;
  min-width: 220px;
  flex: 1 1 280px;
}
.awsp-title-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.awsp-badge {
  display: inline-flex;
  align-items: center;
  padding: 3px 9px;
  border-radius: 999px;
  background: #ecfdf5;
  border: 1px solid #a7f3d0;
  color: #047857;
  font-size: 0.72rem;
  font-weight: 800;
}
.awsp-layanan-chip {
  font-size: 0.76rem;
  font-weight: 600;
  color: #1e3a8a;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  border-radius: 8px;
  padding: 3px 9px;
}
.awsp-sub {
  margin: 0;
  font-size: 0.76rem;
  color: #64748b;
}

.awsp-month-controls {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 5px;
  flex-shrink: 0;
  margin-left: auto;
}
.awsp-nav-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 30px;
  height: 30px;
  padding: 0;
  margin: 0;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
  font-weight: 800;
  cursor: pointer;
  flex-shrink: 0;
}
.awsp-refresh-sq {
  font-size: 0.95rem;
}
.awsp-nav-btn:hover:not(:disabled) {
  background: #f1f5f9;
}
.awsp-select-sm,
.awsp-year-input,
.awsp-search-input {
  width: auto;
  height: 30px;
  margin: 0;
  padding: 0 9px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  font-size: 0.78rem;
  font-weight: 700;
  color: #0f172a;
  background: #ffffff;
}
.awsp-select-sm {
  min-width: 112px;
}
.awsp-year-input {
  width: 68px;
  min-width: 68px;
  text-align: center;
}
.awsp-select-layanan {
  width: auto;
  max-width: 240px;
  text-overflow: ellipsis;
}
.awsp-search-input {
  width: 220px;
  font-weight: 600;
}
.awsp-quick-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  height: 30px;
  margin: 0;
  padding: 0 10px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #475569;
  font-size: 0.74rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}
.awsp-quick-btn.active {
  background: #2563eb;
  border-color: #2563eb;
  color: #ffffff;
}
.awsp-quick-btn.has-uploaded:not(.active) {
  border-color: #6ee7b7;
  background: #ecfdf5;
  color: #047857;
}
.awsp-mode-switch {
  display: inline-flex;
  align-items: center;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  overflow: hidden;
  background: #f8fafc;
}
.awsp-mode-btn {
  height: 28px;
  padding: 0 10px;
  border: none;
  background: transparent;
  color: #475569;
  font-size: 0.73rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
}
.awsp-mode-btn.active {
  background: #0f766e;
  color: #ffffff;
}
.awsp-uploaded-periods-strip {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  padding: 6px 10px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
}
.awsp-up-lbl {
  font-size: 0.72rem;
  font-weight: 700;
  color: #475569;
}
.awsp-up-btn {
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
  padding: 3px 9px;
  border-radius: 999px;
  font-size: 0.71rem;
  font-weight: 700;
  cursor: pointer;
}
.awsp-up-btn.active {
  background: #eff6ff;
  border-color: #2563eb;
  color: #1d4ed8;
  font-weight: 800;
}
.awsp-full-info {
  font-size: 0.75rem;
  color: #475569;
}
.mws-days.is-scroll {
  display: flex;
  overflow-x: auto;
  padding-bottom: 4px;
}
.mws-days.is-scroll .mws-day-chip {
  min-width: 66px;
  flex-shrink: 0;
}
.awsp-table-scroll.is-full-month .th-week-day {
  min-width: 44px;
}

.awsp-body {
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.awsp-embedded .awsp-body {
  padding: 0;
}

.awsp-loading-box,
.awsp-empty-box {
  padding: 20px 14px;
  text-align: center;
  color: #64748b;
  background: #f8fafc;
  border-radius: 10px;
  border: 1px dashed #cbd5e1;
  font-size: 0.8rem;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
}
.awsp-empty-sub {
  margin: 4px 0 0;
  font-size: 0.75rem;
  color: #64748b;
}
.awsp-period-jump-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  justify-content: center;
  gap: 8px;
  font-size: 0.74rem;
}
.awsp-jump-period-btn {
  border: 1px solid #93c5fd;
  background: #eff6ff;
  color: #1d4ed8;
  padding: 5px 11px;
  border-radius: 8px;
  font-size: 0.74rem;
  font-weight: 800;
  cursor: pointer;
}
.awsp-jump-period-btn:hover { background: #dbeafe; }

.awsp-my-week-strip {
  border: 1px solid #bfdbfe;
  background: #f0f7ff;
  border-radius: 10px;
  padding: 9px 12px;
  display: flex;
  flex-direction: column;
  gap: 7px;
}
.mws-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  font-size: 0.76rem;
}
.mws-title {
  font-weight: 800;
  color: #1e3a8a;
}
.mws-stats {
  color: #334155;
  font-size: 0.73rem;
}
.mws-days {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(72px, 1fr));
  gap: 6px;
}
.mws-day-chip {
  background: #ffffff;
  border: 1px solid #dbeafe;
  border-radius: 8px;
  padding: 5px 6px;
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
  gap: 3px;
}
.mws-day-chip.is-wknd {
  background: #fff8f8;
  border-color: #fecdd3;
}
.mws-day-chip.is-today {
  border-color: #2563eb;
  box-shadow: inset 0 0 0 1px #2563eb;
}
.mws-d-lbl {
  font-size: 0.66rem;
  font-weight: 700;
  color: #64748b;
}
.mws-dash {
  color: #94a3b8;
  font-size: 0.72rem;
}

.awsp-week-bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.awsp-week-pills {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px;
}
.awsp-week-btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #334155;
  padding: 4px 9px;
  border-radius: 7px;
  font-size: 0.72rem;
  font-weight: 700;
  cursor: pointer;
}
.awsp-week-btn small {
  font-weight: 600;
  opacity: 0.8;
}
.awsp-week-btn.is-current:not(.active) {
  border-color: #6ee7b7;
  background: #ecfdf5;
  color: #065f46;
}
.awsp-week-btn.active {
  background: #1d4ed8;
  border-color: #1d4ed8;
  color: #ffffff;
}
.wk-now-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #10b981;
  display: inline-block;
}
.awsp-week-btn.active .wk-now-dot {
  background: #a7f3d0;
}
.awsp-week-right {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-left: auto;
}
.awsp-legend-mini {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}
.leg-chip {
  font-size: 0.64rem;
  font-weight: 800;
  padding: 2px 6px;
  border-radius: 5px;
}

.awsp-matrix-filters {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.awsp-export-actions {
  display: inline-flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}
.awsp-export-btn {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  height: 30px;
  padding: 0 11px;
  border-radius: 8px;
  font-size: 0.73rem;
  font-weight: 800;
  cursor: pointer;
  white-space: nowrap;
  border: 1px solid transparent;
  transition: all 0.15s ease;
}
.awsp-export-btn.is-self {
  background: #eff6ff;
  border-color: #93c5fd;
  color: #1d4ed8;
}
.awsp-export-btn.is-self:hover:not(:disabled) {
  background: #dbeafe;
}
.awsp-export-btn.is-layanan {
  background: #ecfdf5;
  border-color: #6ee7b7;
  color: #047857;
}
.awsp-export-btn.is-layanan:hover:not(:disabled) {
  background: #d1fae5;
}
.awsp-export-btn.is-under-team {
  background: #eef2ff;
  border-color: #a5b4fc;
  color: #4338ca;
}
.awsp-export-btn.is-under-team:hover:not(:disabled) {
  background: #e0e7ff;
}
.awsp-tl-scope-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: 8px;
  padding: 6px 10px;
  border-radius: 9px;
  background: #eef2ff;
  border: 1px solid #c7d2fe;
}
.awsp-tl-scope-tabs {
  display: inline-flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px;
}
.awsp-tl-tab {
  border: 1px solid #c7d2fe;
  background: #ffffff;
  color: #3730a3;
  border-radius: 7px;
  padding: 4px 10px;
  font-size: 0.73rem;
  font-weight: 700;
  cursor: pointer;
}
.awsp-tl-tab.active {
  background: #4338ca;
  border-color: #4338ca;
  color: #ffffff;
}
.awsp-tl-meta {
  font-size: 0.71rem;
  font-weight: 600;
  color: #3730a3;
}
.awsp-export-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
.awsp-export-toast {
  font-size: 0.71rem;
  font-weight: 700;
  color: #047857;
  background: #ecfdf5;
  border: 1px solid #a7f3d0;
  padding: 3px 8px;
  border-radius: 999px;
}
.awsp-team-counter {
  margin-left: auto;
  font-size: 0.73rem;
  color: #64748b;
}

.awsp-table-scroll {
  overflow: auto;
  max-height: 600px;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding-bottom: 2px;
}
.awsp-table-scroll.is-compact {
  max-height: 600px;
}

.awsp-matrix-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  font-size: 0.77rem;
}
.awsp-matrix-table th,
.awsp-matrix-table td {
  border-right: 1px solid #e2e8f0;
  border-bottom: 1px solid #e2e8f0;
  padding: 6px 5px;
  text-align: center;
  white-space: nowrap;
}
.awsp-matrix-table thead th {
  position: sticky;
  top: 0;
  z-index: 3;
  background: #0f766e;
  color: #ffffff;
  font-weight: 800;
  padding: 6px 5px;
}
.awsp-matrix-table thead th.is-wknd {
  background: #be123c;
}
.awsp-matrix-table th.is-today-col {
  background: #1d4ed8 !important;
}
.awsp-matrix-table td.is-today-col {
  background: #eff6ff;
}
.th-week-day {
  min-width: 58px;
}
.th-d-num {
  font-size: 0.76rem;
}
.th-d-name {
  font-size: 0.62rem;
  opacity: 0.9;
}
.th-today-tag {
  display: inline-block;
  margin-left: 3px;
  padding: 1px 4px;
  border-radius: 4px;
  background: #fef08a;
  color: #854d0e;
  font-size: 0.55rem;
  font-weight: 900;
  vertical-align: middle;
}

.sticky-no {
  position: sticky;
  left: 0;
  z-index: 2;
  background: #ffffff;
  width: 34px;
  min-width: 34px;
}
.sticky-nama {
  position: sticky;
  left: 34px;
  z-index: 2;
  background: #ffffff;
  text-align: left !important;
  min-width: 215px;
  padding: 6px 10px !important;
}
.awsp-matrix-table thead .sticky-no,
.awsp-matrix-table thead .sticky-nama {
  z-index: 5;
  background: #0f766e;
}
.awsp-matrix-table tr.is-me td {
  background: #eff6ff;
  border-bottom: 2px solid #93c5fd;
}
.awsp-matrix-table tr.is-me td.is-wknd {
  background: #eef2ff;
}
.awsp-matrix-table tr.is-me td.is-today-col {
  background: #dbeafe;
}
.awsp-matrix-table tr.is-me .sticky-no {
  background: #dbeafe;
  color: #1d4ed8;
  font-weight: 900;
  border-left: 4px solid #2563eb;
}
.awsp-matrix-table tr.is-me .sticky-nama {
  background: #dbeafe;
}
.awsp-matrix-table tr.is-me .mn-name {
  color: #1e3a8a;
}
.mn-name-row {
  display: flex;
  align-items: center;
  gap: 6px;
}
.mn-name {
  font-weight: 800;
  color: #0f172a;
  line-height: 1.3;
}
.mn-me-badge {
  padding: 2px 7px;
  border-radius: 999px;
  background: #1d4ed8;
  color: #ffffff;
  font-size: 0.6rem;
  font-weight: 900;
  letter-spacing: 0.02em;
  flex-shrink: 0;
}
.mn-lay {
  font-size: 0.67rem;
  line-height: 1.3;
  color: #64748b;
  max-width: 360px;
  overflow: hidden;
  text-overflow: ellipsis;
}
.td-day.is-wknd {
  background: #fff5f5;
}
.td-dash {
  color: #cbd5e1;
}

.th-sum.sum-shift { background: #047857; }
.th-sum.sum-l { background: #000000; }
.th-sum.sum-cuti { background: #7030a0; }
.td-sum {
  font-weight: 800;
  background: #f8fafc;
}
.text-emerald { color: #047857; }
.text-off-dark { color: #0f172a; }
.text-purple { color: #7030a0; }

.awsp-wk-foot td {
  position: sticky;
  bottom: 0;
  z-index: 4;
  background: #f1f5f9 !important;
  font-size: 0.72rem;
  font-weight: 800;
  padding: 9px 6px 10px;
  line-height: 1.3;
  box-shadow: inset 0 2px 0 #cbd5e1;
}
.awsp-matrix-table tfoot .sticky-no,
.awsp-matrix-table tfoot .sticky-nama {
  z-index: 6;
  background: #f1f5f9 !important;
}

.td-cell-stack {
  display: inline-flex;
  flex-direction: column;
  align-items: center;
  gap: 2px;
}
.td-cell-btn {
  background: transparent;
  border: none;
  padding: 2px;
  margin: 0;
  width: 100%;
  cursor: pointer;
  border-radius: 6px;
}
.td-day.is-cell-interactive {
  cursor: pointer;
  transition: background-color 0.12s ease;
}
.td-day.is-cell-interactive:hover {
  background: #e0f2fe !important;
}
.mws-day-chip.is-clickable-chip {
  cursor: pointer;
  transition: border-color 0.12s ease, transform 0.12s ease;
}
.mws-day-chip.is-clickable-chip:hover {
  border-color: #3b82f6;
}
.cell-brk-mobile-pill {
  display: none;
}
.cell-swap-trans {
  font-size: 0.59rem;
  font-weight: 800;
  color: #b45309;
  background: #fef3c7;
  border: 1px solid #fcd34d;
  border-radius: 4px;
  padding: 0 4px;
  line-height: 1.3;
}
.cell-swap-trans.is-off-swap {
  color: #334155;
  background: #e2e8f0;
  border-color: #cbd5e1;
}
.cell-cub-mini {
  font-size: 0.59rem;
  font-weight: 800;
  color: #1e40af;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  border-radius: 4px;
  padding: 0 4px;
  line-height: 1.25;
}
.cell-brk-mini {
  font-size: 0.58rem;
  font-weight: 700;
  color: #0f766e;
  background: #f0fdfa;
  border: 1px solid #ccfbf1;
  border-radius: 4px;
  padding: 0 4px;
  line-height: 1.25;
  white-space: nowrap;
}
.cell-brk-mini.is-b2 {
  color: #1d4ed8;
  background: #eff6ff;
  border-color: #dbeafe;
}
.awsp-export-btn.is-break-toggle {
  background: #f8fafc;
  color: #475569;
  border-color: #cbd5e1;
}
.awsp-export-btn.is-break-toggle.is-on {
  background: #f0fdfa;
  color: #0f766e;
  border-color: #99f6e4;
}
.awsp-export-btn.is-break-link {
  background: #ffffff;
  color: #0f766e;
  border-color: #99f6e4;
  text-decoration: none;
}

.fs-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 3px;
  text-align: center;
  min-width: 31px;
  padding: 3px 8px;
  border-radius: 6px;
  font-size: 0.72rem;
  font-weight: 800;
  line-height: 1.25;
}
.td-day.is-break-swapped-col {
  box-shadow: inset 0 0 0 1px #f59e0b;
}
.fs-swap-dot {
  font-size: 0.65rem;
  font-weight: 900;
  opacity: 0.9;
}
.fs-badge-shift {
  background: #ecfdf5;
  color: #065f46;
  border: 1px solid #a7f3d0;
}
.fs-badge-po {
  background: #f97316;
  color: #000000;
  border: 1px solid #ea580c;
}
.fs-badge-fg {
  background: #fde047;
  color: #000000;
  border: 1px solid #eab308;
}
.fs-badge-ai {
  background: #ffffff;
  color: #0f172a;
  border: 1px solid #94a3b8;
}
.fs-badge-tr {
  background: #dbeafe;
  color: #1e40af;
  border: 1px solid #93c5fd;
}
.fs-badge-off {
  background: #000000;
  color: #ffffff;
  border: 1px solid #000000;
}
.fs-badge-cuti {
  background: #7030a0;
  color: #ffffff;
}
.fs-badge-ctd {
  background: #e11d48;
  color: #ffffff;
}
.fs-badge-ctsk {
  background: #ecfccb;
  color: #3f6212;
  border: 1px solid #bef264;
}
.fs-badge-resign {
  background: #f1f5f9;
  color: #64748b;
  text-decoration: line-through;
}

@media (max-width: 768px) {
  .awsp-head {
    padding: 12px 14px;
    gap: 10px;
  }
  .awsp-head-left {
    min-width: 0;
    flex: 1 1 100%;
  }
  .awsp-month-controls {
    width: 100%;
    margin-left: 0;
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }
  .awsp-month-controls .awsp-nav-btn.is-prev {
    order: 1;
    width: 30px;
    flex: 0 0 30px;
  }
  .awsp-month-controls .awsp-select-sm {
    order: 2;
    flex: 1 1 0%;
    min-width: 0;
  }
  .awsp-month-controls .awsp-year-input {
    order: 3;
    width: 62px;
    min-width: 62px;
  }
  .awsp-month-controls .awsp-nav-btn.is-next {
    order: 4;
    width: 30px;
    flex: 0 0 30px;
  }
  .awsp-month-controls .awsp-refresh-sq {
    order: 5;
    width: 30px;
    flex: 0 0 30px;
  }
  .awsp-month-controls .awsp-quick-btn {
    order: 6;
    flex: 1 1 calc(50% - 3px);
  }
  .awsp-month-controls .awsp-mode-switch {
    order: 7;
    width: 100%;
    display: grid;
    grid-template-columns: 1fr 1fr;
  }
  .awsp-mode-btn {
    height: 32px;
    padding: 0 8px;
    text-align: center;
  }
  .awsp-up-lbl {
    width: 100%;
    font-size: 0.7rem;
  }
  .awsp-export-actions {
    width: 100%;
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 6px;
  }
  .awsp-export-btn.is-under-team {
    grid-column: 1 / -1;
  }
  .awsp-tl-scope-tabs {
    width: 100%;
    display: grid;
    grid-template-columns: 1fr 1fr;
  }
  .awsp-tl-tab {
    width: 100%;
    text-align: center;
  }
  .awsp-export-btn {
    width: 100%;
    justify-content: center;
    height: 34px;
    padding: 0 6px;
    font-size: 0.71rem;
  }
  .awsp-export-toast {
    grid-column: 1 / -1;
    text-align: center;
  }
  .awsp-body {
    padding: 12px 14px;
    gap: 10px;
  }
  .awsp-week-bar {
    gap: 8px;
  }
  .awsp-week-pills {
    width: 100%;
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 6px;
  }
  .awsp-week-btn {
    width: 100%;
    justify-content: center;
    padding: 6px 6px;
    font-size: 0.7rem;
  }
  .awsp-week-btn:last-child:nth-child(odd) {
    grid-column: 1 / -1;
  }
  .awsp-week-right {
    width: 100%;
    margin-left: 0;
    justify-content: space-between;
    gap: 6px;
  }
  .awsp-legend-mini {
    gap: 3px;
  }
  .leg-chip {
    font-size: 0.61rem;
    padding: 2px 5px;
  }
  .awsp-matrix-filters {
    flex-direction: column;
    align-items: stretch;
    gap: 7px;
  }
  .awsp-search-input,
  .awsp-matrix-filters .awsp-select-layanan {
    order: initial;
    width: 100%;
    max-width: 100%;
    height: 34px;
  }
  .awsp-team-counter {
    margin-left: 0;
    font-size: 0.7rem;
    line-height: 1.35;
  }
  .awsp-table-scroll.is-compact {
    max-height: 430px;
  }
  .sticky-no,
  .sticky-nama,
  .awsp-matrix-table tfoot .sticky-no,
  .awsp-matrix-table tfoot .sticky-nama {
    position: static;
    left: auto;
    z-index: auto;
  }
  .awsp-matrix-table thead .sticky-no,
  .awsp-matrix-table thead .sticky-nama {
    position: sticky;
    top: 0;
    left: auto;
    z-index: 3;
  }
  .sticky-no {
    width: 30px;
    min-width: 30px;
    padding: 6px 4px;
  }
  .sticky-nama {
    min-width: 132px;
    max-width: 148px;
    padding: 6px 6px !important;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .awsp-matrix-table thead .sticky-nama,
  .awsp-wk-foot .sticky-nama {
    font-size: 0.69rem;
  }
  .mn-name {
    max-width: 96px;
    font-size: 0.73rem;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .mn-lay {
    max-width: 136px;
    font-size: 0.62rem;
  }
  .th-week-day {
    min-width: 48px;
  }
  .cell-cub-mini,
  .cell-brk-mini {
    display: none;
  }
  .cell-brk-mobile-pill {
    display: inline-block;
    font-size: 0.52rem;
    font-weight: 800;
    color: #0f766e;
    background: #ccfbf1;
    border-radius: 999px;
    padding: 0 5px;
    line-height: 1.35;
  }
}

.awsp-period-readonly {
  display: inline-flex;
  align-items: center;
  height: 30px;
  padding: 0 11px;
  border-radius: 8px;
  background: #f1f5f9;
  border: 1px solid #cbd5e1;
  color: #0f172a;
  font-size: 0.76rem;
  font-weight: 800;
}
.awsp-h2-pill {
  display: inline-flex;
  align-items: center;
  height: 26px;
  padding: 0 9px;
  border-radius: 999px;
  background: #ecfdf5;
  border: 1px solid #a7f3d0;
  color: #047857;
  font-size: 0.7rem;
  font-weight: 700;
}
.awsp-week-btn.is-next-unlocked:not(.active) {
  border-style: dashed;
  border-color: #93c5fd;
  background: #f8fafc;
}
</style>
