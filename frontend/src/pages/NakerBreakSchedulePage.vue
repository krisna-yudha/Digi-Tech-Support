<script setup>
import { computed, onMounted, ref } from 'vue';
import api from '../services/api';
import { useAuthStore } from '../stores/auth';
import { getFinalShiftBadgeClass } from '../utils/finalScheduleHelper';

const auth = useAuthStore();

const loading = ref(false);
const errorMsg = ref('');
const hasSchedule = ref(false);
const todayDate = ref('');
const selectedDate = ref('');
const scheduleHeader = ref(null);
const myEntry = ref(null);
const teamLayanan = ref('');
const teamEntries = ref([]);
const teamSummary = ref({
  total: 0,
  on_duty: 0,
  tukar_shift: 0,
  tukar_break: 0,
  off_leave: 0,
});
const availableDates = ref([]);
const myHistory = ref([]);

const teamModeFilter = ref('all'); // 'all' | 'on_duty' | 'tukar_shift' | 'tukar_break' | 'off'
const teamShiftFilter = ref('');
const teamSearch = ref('');

const availableTeamShifts = computed(() => {
  const set = new Set();
  for (const row of teamEntries.value || []) {
    if (row.shift_code) set.add(row.shift_code);
  }
  return Array.from(set).sort((a, b) => a.localeCompare(b));
});

const filteredTeamEntries = computed(() => {
  let rows = teamEntries.value || [];
  if (teamModeFilter.value === 'on_duty') {
    rows = rows.filter(r => r.status_category === 'ON_DUTY');
  } else if (teamModeFilter.value === 'tukar_shift') {
    rows = rows.filter(r => Boolean(r.is_shift_swapped));
  } else if (teamModeFilter.value === 'tukar_break') {
    rows = rows.filter(r => Boolean(r.is_break_swapped));
  } else if (teamModeFilter.value === 'off') {
    rows = rows.filter(r => r.status_category !== 'ON_DUTY');
  }

  if (teamShiftFilter.value) {
    const sh = teamShiftFilter.value.trim().toUpperCase();
    rows = rows.filter(r => (r.shift_code || '').trim().toUpperCase() === sh);
  }

  const q = teamSearch.value.trim().toLowerCase();
  if (q) {
    rows = rows.filter(r =>
      (r.nama || '').toLowerCase().includes(q)
      || (r.username_sip || '').toLowerCase().includes(q)
      || (r.finger_id || '').toLowerCase().includes(q)
      || (r.cubicle || '').toLowerCase().includes(q)
      || (r.shift_code || '').toLowerCase().includes(q)
      || (r.swapped_with || '').toLowerCase().includes(q)
      || (r.keterangan || '').toLowerCase().includes(q)
    );
  }
  return rows;
});

const selectedIndex = computed(() => {
  return availableDates.value.findIndex(d => d.schedule_date === selectedDate.value);
});

const canGoOlder = computed(() => {
  return selectedIndex.value >= 0 && selectedIndex.value < availableDates.value.length - 1;
});

const canGoNewer = computed(() => {
  return selectedIndex.value > 0;
});

function formatDurationReadable(dur) {
  if (!dur) return '-';
  const m = String(dur).match(/^(\d{2}):(\d{2})$/);
  if (!m) return dur;
  const hrs = Number(m[1]);
  const mins = Number(m[2]);
  if (hrs > 0 && mins > 0) return `${hrs} jam ${mins} menit`;
  if (hrs > 0) return `${hrs} jam`;
  return `${mins} menit`;
}

function getStatusPillClass(cat) {
  switch (cat) {
    case 'ON_DUTY': return 'nb-st-pill is-duty';
    case 'CUTI': return 'nb-st-pill is-cuti';
    case 'CTSK': return 'nb-st-pill is-ctsk';
    case 'CTD': return 'nb-st-pill is-ctd';
    case 'RESIGN': return 'nb-st-pill is-resign';
    case 'ABSENT': return 'nb-st-pill is-absent';
    default: return 'nb-st-pill is-off';
  }
}

function getStatusLabel(cat) {
  switch (cat) {
    case 'ON_DUTY': return 'On Duty';
    case 'CUTI': return 'Cuti';
    case 'CTSK': return 'CTSK';
    case 'CTD': return 'CTD';
    case 'RESIGN': return 'Resign';
    case 'ABSENT': return 'Tidak Hadir';
    default: return 'OFF (L)';
  }
}

async function fetchMyBreakSchedule(dateStr = '') {
  loading.value = true;
  errorMsg.value = '';
  try {
    const params = {};
    if (dateStr) {
      params.date = dateStr;
    }
    const { data } = await api.get('/cuti/break-schedules/my', { params });
    hasSchedule.value = Boolean(data?.has_schedule);
    todayDate.value = data?.today_date || '';
    selectedDate.value = data?.selected_date || '';
    scheduleHeader.value = data?.schedule || null;
    myEntry.value = data?.my_entry || null;
    teamLayanan.value = data?.team_layanan || '';
    teamEntries.value = data?.team_entries || [];
    teamSummary.value = data?.team_summary || {
      total: (data?.team_entries || []).length,
      on_duty: 0,
      tukar_shift: 0,
      tukar_break: 0,
      off_leave: 0,
    };
    teamModeFilter.value = 'all';
    teamShiftFilter.value = '';
    teamSearch.value = '';
    availableDates.value = data?.available_dates || [];
    myHistory.value = data?.my_history || [];
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal memuat jadwal break harian Anda.';
  } finally {
    loading.value = false;
  }
}

function onDateSelectChange() {
  fetchMyBreakSchedule(selectedDate.value);
}

function goOlderDate() {
  if (!canGoOlder.value) return;
  const nextItem = availableDates.value[selectedIndex.value + 1];
  if (nextItem) fetchMyBreakSchedule(nextItem.schedule_date);
}

function goNewerDate() {
  if (!canGoNewer.value) return;
  const prevItem = availableDates.value[selectedIndex.value - 1];
  if (prevItem) fetchMyBreakSchedule(prevItem.schedule_date);
}

onMounted(() => {
  fetchMyBreakSchedule();
});
</script>

<template>
  <section class="nb-page">
    <!-- Header -->
    <div class="nb-head card">
      <div class="nb-head-left">
        <div class="nb-eyebrow">
          <span class="nb-badge">☕ JADWAL BREAK HARIAN</span>
          <span v-if="scheduleHeader?.site" class="nb-site-chip">SITE {{ scheduleHeader.site }}</span>
        </div>
        <h2 class="nb-title">Jadwal Break</h2>
        <p class="nb-sub">
          Shift aktif, cubicle, jam istirahat, dan rekan satu layanan dari jadwal harian DC.
        </p>
      </div>

      <div v-if="availableDates.length > 0" class="nb-date-controls">
        <button
          type="button"
          class="nb-nav-btn"
          :disabled="!canGoOlder || loading"
          @click="goOlderDate"
          title="Tanggal Sebelumnya"
          aria-label="Tanggal Sebelumnya"
        >
          &larr;
        </button>
        <select v-model="selectedDate" class="nb-date-select" @change="onDateSelectChange" :disabled="loading">
          <option v-for="ad in availableDates" :key="'ad-' + ad.schedule_date" :value="ad.schedule_date">
            {{ ad.date_label }}{{ ad.is_today ? ' (Hari Ini)' : '' }}
          </option>
        </select>
        <button
          type="button"
          class="nb-nav-btn"
          :disabled="!canGoNewer || loading"
          @click="goNewerDate"
          title="Tanggal Lebih Baru"
          aria-label="Tanggal Lebih Baru"
        >
          &rarr;
        </button>
        <button type="button" class="nb-refresh-btn" @click="fetchMyBreakSchedule(selectedDate)" :disabled="loading">
          {{ loading ? 'Memuat...' : '↻ Refresh' }}
        </button>
      </div>
    </div>

    <div v-if="errorMsg" class="nb-alert is-err">⚠ {{ errorMsg }}</div>

    <div v-if="loading && !scheduleHeader" class="nb-empty card">
      Memuat jadwal break harian...
    </div>

    <div v-else-if="!hasSchedule" class="nb-empty card">
      <strong>Belum ada Jadwal Break Harian.</strong>
      <p>Jadwal Break 1, Break 2, cubicle, dan status tukar shift akan tampil di sini setelah Desk Control mengunggah jadwal.</p>
    </div>

    <template v-else>
      <!-- Kartu Detail Break Hari Terpilih -->
      <div class="nb-main card">
        <div class="nb-main-head">
          <div class="nb-main-meta">
            <span class="nb-date-title">{{ scheduleHeader?.date_label || selectedDate }}</span>
            <span v-if="scheduleHeader?.uploader_name" class="nb-uploader-chip">
              Diunggah: {{ scheduleHeader.uploader_name }}
            </span>
          </div>
          <span v-if="myEntry" :class="getStatusPillClass(myEntry.status_category)">
            {{ getStatusLabel(myEntry.status_category) }}
          </span>
        </div>

        <div v-if="!myEntry" class="nb-not-listed">
          <strong>{{ auth.user?.name }} tidak tercantum pada jadwal {{ selectedDate }}.</strong>
          <p>Periksa daftar rekan satu layanan di bawah atau pilih tanggal lain.</p>
        </div>

        <template v-else>
          <!-- Banner Tukar Shift / Tukar Break -->
          <div v-if="myEntry.is_shift_swapped" class="nb-swap-banner is-shift">
            <div class="nsb-icon">🔄</div>
            <div>
              <strong>Tukar Shift{{ myEntry.swapped_with ? ` dengan ${myEntry.swapped_with}` : '' }}</strong>
              <p>
                Shift diperbarui
                <template v-if="myEntry.original_shift_code">
                  <strong>{{ myEntry.original_shift_code }}</strong> &rarr; <strong>{{ myEntry.shift_code }}</strong>
                </template>
                <template v-else>
                  ke Shift <strong>{{ myEntry.shift_code }}</strong>
                </template>
                dan otomatis disinkronkan ke jadwal harian Anda.
              </p>
            </div>
          </div>

          <div v-if="myEntry.is_break_swapped" class="nb-swap-banner is-break">
            <div class="nsb-icon">🕒</div>
            <div>
              <strong>Penyesuaian / Tukar Jam Break</strong>
              <p>Jam istirahat mengikuti penyesuaian terbaru dari Desk Control.</p>
            </div>
          </div>

          <!-- Strip Identitas & Shift Aktif + Cubicle -->
          <div class="nb-identity-grid" :class="{ 'is-three-col': myEntry.status_category !== 'ON_DUTY' && !myEntry.cubicle }">
            <div class="nb-id-box">
              <span class="nb-lbl">NAMA &amp; LAYANAN</span>
              <strong class="nb-val">{{ myEntry.nama }}</strong>
              <small class="nb-sub-val">{{ myEntry.channel || auth.userLayanan || '-' }}</small>
            </div>
            <div class="nb-id-box">
              <span class="nb-lbl">SIP / NO FINGER</span>
              <strong class="nb-val nb-mono">{{ myEntry.username_sip || auth.accountName || '-' }}</strong>
              <small class="nb-sub-val">Finger: {{ myEntry.finger_id || '-' }}</small>
            </div>
            <div class="nb-id-box is-center">
              <span class="nb-lbl">SHIFT</span>
              <div class="nb-shift-row">
                <span v-if="myEntry.is_shift_swapped && myEntry.original_shift_code" class="nb-old-shift">
                  {{ myEntry.original_shift_code }} &rarr;
                </span>
                <span class="fs-badge nb-shift-lg" :class="getFinalShiftBadgeClass(myEntry.shift_code)">
                  {{ myEntry.shift_code || '-' }}
                </span>
              </div>
              <small v-if="myEntry.is_shift_swapped" class="nb-sub-val text-amber">Tukar Shift</small>
            </div>
            <div v-if="myEntry.status_category === 'ON_DUTY' || myEntry.cubicle" class="nb-id-box is-center">
              <span class="nb-lbl">CUBICLE</span>
              <strong class="nb-cubicle-val">{{ myEntry.cubicle || '-' }}</strong>
              <small class="nb-sub-val">Lokasi Meja</small>
            </div>
          </div>

          <!-- Break 1 & Break 2 -->
          <div v-if="myEntry.status_category === 'ON_DUTY'" class="nb-breaks-grid">
            <div class="nb-break-card is-b1">
              <div class="nb-brk-head">
                <span class="nb-brk-title">☕ BREAK 1</span>
                <span class="nb-brk-dur">{{ formatDurationReadable(myEntry.break1_duration) }}</span>
              </div>
              <div v-if="myEntry.break1_start" class="nb-brk-time">
                {{ myEntry.break1_start }} &ndash; {{ myEntry.break1_end || '?' }} <small>WIB</small>
              </div>
              <div v-else class="nb-brk-empty">Tidak dijadwalkan</div>
              <div v-if="myEntry.is_break_swapped && myEntry.forecast_break1_start && myEntry.forecast_break1_start !== myEntry.break1_start" class="nb-brk-prev">
                Awal: {{ myEntry.forecast_break1_start }}–{{ myEntry.forecast_break1_end }}
              </div>
              <div v-if="myEntry.actual_break1_start" class="nb-brk-actual">
                Actual: <strong>{{ myEntry.actual_break1_start }}–{{ myEntry.actual_break1_end || '?' }}</strong>
                <span v-if="myEntry.actual_break1_status"> ({{ myEntry.actual_break1_status }})</span>
              </div>
            </div>

            <div class="nb-break-card is-b2">
              <div class="nb-brk-head">
                <span class="nb-brk-title">🍽️ BREAK 2</span>
                <span class="nb-brk-dur">{{ formatDurationReadable(myEntry.break2_duration) }}</span>
              </div>
              <div v-if="myEntry.break2_start" class="nb-brk-time">
                {{ myEntry.break2_start }} &ndash; {{ myEntry.break2_end || '?' }} <small>WIB</small>
              </div>
              <div v-else class="nb-brk-empty">Tidak dijadwalkan</div>
              <div v-if="myEntry.is_break_swapped && myEntry.forecast_break2_start && myEntry.forecast_break2_start !== myEntry.break2_start" class="nb-brk-prev">
                Awal: {{ myEntry.forecast_break2_start }}–{{ myEntry.forecast_break2_end }}
              </div>
              <div v-if="myEntry.actual_break2_start" class="nb-brk-actual">
                Actual: <strong>{{ myEntry.actual_break2_start }}–{{ myEntry.actual_break2_end || '?' }}</strong>
                <span v-if="myEntry.actual_break2_status"> ({{ myEntry.actual_break2_status }})</span>
              </div>
            </div>
          </div>

          <div
            v-if="myEntry.keterangan && (myEntry.status_category === 'ON_DUTY' || !myEntry.keterangan.startsWith('OFF (L) /'))"
            class="nb-note-box"
          >
            <strong>Catatan DC:</strong> {{ myEntry.keterangan }}
          </div>
        </template>
      </div>

      <!-- Rekan Satu Layanan pada Tanggal Terpilih -->
      <div v-if="teamEntries.length > 0 || teamLayanan" class="nb-team card">
        <div class="nb-team-head">
          <div class="nb-team-title-wrap">
            <h3>👥 Rekan Satu Layanan</h3>
            <span v-if="teamLayanan" class="nb-layanan-chip">{{ teamLayanan }}</span>
          </div>
          <span class="nb-hist-count">
            {{ filteredTeamEntries.length === teamEntries.length
              ? `${teamEntries.length} rekan`
              : `${filteredTeamEntries.length} dari ${teamEntries.length} rekan` }}
          </span>
        </div>

        <div class="nb-kpi-pills">
          <button type="button" class="nb-kpi-pill is-blue" :class="{ active: teamModeFilter === 'all' }" @click="teamModeFilter = 'all'">
            Semua <strong>{{ teamSummary.total }}</strong>
          </button>
          <button type="button" class="nb-kpi-pill is-green" :class="{ active: teamModeFilter === 'on_duty' }" @click="teamModeFilter = 'on_duty'">
            On Duty <strong>{{ teamSummary.on_duty }}</strong>
          </button>
          <button v-if="teamSummary.tukar_shift > 0" type="button" class="nb-kpi-pill is-amber" :class="{ active: teamModeFilter === 'tukar_shift' }" @click="teamModeFilter = 'tukar_shift'">
            Tukar Shift <strong>{{ teamSummary.tukar_shift }}</strong>
          </button>
          <button v-if="teamSummary.tukar_break > 0" type="button" class="nb-kpi-pill is-purple" :class="{ active: teamModeFilter === 'tukar_break' }" @click="teamModeFilter = 'tukar_break'">
            Tukar Break <strong>{{ teamSummary.tukar_break }}</strong>
          </button>
          <button type="button" class="nb-kpi-pill is-slate" :class="{ active: teamModeFilter === 'off' }" @click="teamModeFilter = 'off'">
            OFF / Cuti <strong>{{ teamSummary.off_leave }}</strong>
          </button>
        </div>

        <div class="nb-team-toolbar">
          <input
            v-model="teamSearch"
            type="text"
            placeholder="Cari nama, SIP, cubicle, shift..."
            class="nb-team-search"
          />
          <select v-model="teamShiftFilter" class="nb-team-select">
            <option value="">Semua Shift</option>
            <option v-for="sh in availableTeamShifts" :key="'tsh-' + sh" :value="sh">{{ sh }}</option>
          </select>
        </div>

        <div class="nb-table-scroll">
          <table class="nb-table nb-team-table">
            <thead>
              <tr>
                <th>No</th>
                <th class="td-left">Nama &amp; SIP</th>
                <th>Shift</th>
                <th>Cubicle</th>
                <th>Break 1</th>
                <th>Break 2</th>
                <th class="td-left">Status &amp; Keterangan</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="filteredTeamEntries.length === 0">
                <td colspan="7" class="nb-empty-cell">Tidak ada rekan yang sesuai filter.</td>
              </tr>
              <tr
                v-for="(peer, pIdx) in filteredTeamEntries"
                :key="'peer-' + peer.id + '-' + peer.norm_nama"
                :class="{
                  'is-me-row': peer.is_me,
                  'is-peer-swap': peer.is_shift_swapped || peer.is_break_swapped,
                  'is-peer-off': peer.status_category !== 'ON_DUTY',
                }"
              >
                <td>{{ pIdx + 1 }}</td>
                <td class="td-left">
                  <div class="nb-peer-name">
                    <span>{{ peer.nama }}</span>
                    <span v-if="peer.is_me" class="nb-me-tag">Saya</span>
                  </div>
                  <div class="nb-ket-sm">
                    {{ peer.username_sip || '-' }}
                    <span v-if="peer.finger_id"> &bull; {{ peer.finger_id }}</span>
                  </div>
                </td>
                <td>
                  <div class="nb-shift-inline">
                    <span v-if="peer.is_shift_swapped && peer.original_shift_code" class="nb-old-shift">{{ peer.original_shift_code }} &rarr;</span>
                    <span class="fs-badge" :class="getFinalShiftBadgeClass(peer.shift_code)">{{ peer.shift_code || '-' }}</span>
                  </div>
                </td>
                <td>
                  <span v-if="peer.cubicle" class="nb-cub-pill">{{ peer.cubicle }}</span>
                  <span v-else class="nb-dash">-</span>
                </td>
                <td>
                  <template v-if="peer.break1_start">
                    <div class="nb-brk-range">{{ peer.break1_start }}–{{ peer.break1_end || '?' }}</div>
                    <div class="nb-ket-sm">{{ peer.break1_duration || '-' }}</div>
                  </template>
                  <span v-else class="nb-dash">-</span>
                </td>
                <td>
                  <template v-if="peer.break2_start">
                    <div class="nb-brk-range">{{ peer.break2_start }}–{{ peer.break2_end || '?' }}</div>
                    <div class="nb-ket-sm">{{ peer.break2_duration || '-' }}</div>
                  </template>
                  <span v-else class="nb-dash">-</span>
                </td>
                <td class="td-left">
                  <div class="nb-peer-tags">
                    <span :class="getStatusPillClass(peer.status_category)">{{ getStatusLabel(peer.status_category) }}</span>
                    <span v-if="peer.is_shift_swapped" class="nb-swap-tag">
                      🔄 Tukar Shift{{ peer.swapped_with ? ` dgn ${peer.swapped_with}` : '' }}
                    </span>
                    <span v-if="peer.is_break_swapped" class="nb-swap-tag is-brk">🕒 Tukar Break</span>
                  </div>
                  <div v-if="peer.actual_break1_start || peer.actual_break2_start" class="nb-ket-sm">
                    Actual:
                    <span v-if="peer.actual_break1_start">B1 {{ peer.actual_break1_start }}–{{ peer.actual_break1_end || '?' }}</span>
                    <span v-if="peer.actual_break1_start && peer.actual_break2_start"> &bull; </span>
                    <span v-if="peer.actual_break2_start">B2 {{ peer.actual_break2_start }}–{{ peer.actual_break2_end || '?' }}</span>
                  </div>
                  <div
                    v-if="peer.keterangan && (peer.status_category === 'ON_DUTY' || !peer.keterangan.startsWith('OFF (L) /'))"
                    class="nb-ket-sm"
                  >
                    {{ peer.keterangan }}
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Riwayat Jadwal Break Saya -->
      <div v-if="myHistory.length > 0" class="nb-history card">
        <div class="nb-hist-head">
          <h3>📜 Riwayat Break Saya</h3>
          <span class="nb-hist-count">{{ myHistory.length }} tanggal</span>
        </div>
        <div class="nb-table-scroll nb-hist-scroll">
          <table class="nb-table">
            <thead>
              <tr>
                <th class="td-left">Tanggal</th>
                <th>Shift</th>
                <th>Cubicle</th>
                <th>Break 1</th>
                <th>Break 2</th>
                <th class="td-left">Status &amp; Keterangan</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="row in myHistory"
                :key="'mh-' + row.id"
                :class="{ 'is-selected': row.schedule_date === selectedDate }"
                @click="fetchMyBreakSchedule(row.schedule_date)"
              >
                <td class="td-left">
                  <div class="nb-hist-date">
                    <span>{{ row.date_label }}</span>
                    <span v-if="row.is_today" class="nb-today-tag">HARI INI</span>
                  </div>
                </td>
                <td>
                  <span v-if="row.is_shift_swapped && row.original_shift_code" class="nb-old-shift">{{ row.original_shift_code }} &rarr; </span>
                  <span class="fs-badge" :class="getFinalShiftBadgeClass(row.shift_code)">{{ row.shift_code || '-' }}</span>
                </td>
                <td>{{ row.cubicle || '-' }}</td>
                <td>{{ row.break1_start ? `${row.break1_start}–${row.break1_end}` : '-' }}</td>
                <td>{{ row.break2_start ? `${row.break2_start}–${row.break2_end}` : '-' }}</td>
                <td class="td-left">
                  <div class="nb-peer-tags">
                    <span :class="getStatusPillClass(row.status_category)">{{ getStatusLabel(row.status_category) }}</span>
                    <span v-if="row.is_shift_swapped" class="nb-swap-tag">🔄 Tukar Shift</span>
                    <span v-if="row.is_break_swapped" class="nb-swap-tag is-brk">🕒 Tukar Break</span>
                  </div>
                  <div
                    v-if="row.keterangan && (row.status_category === 'ON_DUTY' || !row.keterangan.startsWith('OFF (L) /'))"
                    class="nb-ket-sm"
                  >
                    {{ row.keterangan }}
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>
  </section>
</template>

<style scoped>
.nb-page {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.nb-head,
.nb-main,
.nb-history,
.nb-team,
.nb-empty {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 14px;
  padding: 14px 16px;
}
.nb-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px 16px;
}
.nb-head-left {
  flex: 1 1 280px;
  min-width: 0;
}
.nb-eyebrow {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}
.nb-badge {
  display: inline-flex;
  align-items: center;
  padding: 2px 9px;
  border-radius: 999px;
  background: #ecfdf5;
  border: 1px solid #a7f3d0;
  color: #047857;
  font-size: 0.7rem;
  font-weight: 800;
}
.nb-site-chip {
  font-size: 0.7rem;
  font-weight: 700;
  padding: 2px 8px;
  border-radius: 999px;
  background: #eff6ff;
  color: #1d4ed8;
  border: 1px solid #bfdbfe;
}
.nb-title {
  margin: 4px 0 2px;
  font-size: 1.15rem;
  font-weight: 800;
  color: #0f172a;
}
.nb-sub {
  margin: 0;
  font-size: 0.78rem;
  color: #64748b;
}
.nb-date-controls {
  display: flex;
  align-items: center;
  flex-wrap: nowrap;
  flex-shrink: 0;
  gap: 6px;
}
.nb-nav-btn,
.nb-refresh-btn,
.nb-date-select {
  height: 34px;
  margin: 0;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #0f172a;
  font-size: 0.78rem;
  font-weight: 700;
  transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}
.nb-nav-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 34px;
  padding: 0;
  flex-shrink: 0;
  cursor: pointer;
}
.nb-refresh-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding: 0 12px;
  min-width: 86px;
  flex-shrink: 0;
  cursor: pointer;
  white-space: nowrap;
}
.nb-date-select {
  width: auto;
  min-width: 225px;
  max-width: 320px;
  padding: 0 10px;
}
.nb-nav-btn:hover:not(:disabled),
.nb-refresh-btn:hover:not(:disabled) {
  background: #f8fafc;
  border-color: #94a3b8;
}
.nb-date-select:focus-visible,
.nb-team-search:focus-visible,
.nb-team-select:focus-visible {
  outline: 2px solid #93c5fd;
  outline-offset: 1px;
  border-color: #2563eb;
}
.nb-nav-btn:disabled,
.nb-refresh-btn:disabled { opacity: 0.45; cursor: not-allowed; }

.nb-alert {
  padding: 10px 14px;
  border-radius: 10px;
  font-size: 0.8rem;
  font-weight: 700;
}
.nb-alert.is-err { background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; }

.nb-empty {
  text-align: center;
  color: #64748b;
  padding: 24px 16px;
}
.nb-empty p { margin: 5px 0 0; font-size: 0.8rem; }

.nb-main {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.nb-main-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.nb-main-meta {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.nb-date-title {
  font-size: 1rem;
  font-weight: 800;
  color: #0f172a;
}
.nb-uploader-chip {
  font-size: 0.72rem;
  font-weight: 600;
  color: #475569;
  background: #f1f5f9;
  padding: 2px 8px;
  border-radius: 999px;
}
.nb-not-listed {
  padding: 14px 16px;
  border-radius: 10px;
  background: #f8fafc;
  border: 1px dashed #cbd5e1;
  color: #475569;
  font-size: 0.8rem;
}
.nb-not-listed p { margin: 4px 0 0; }

.nb-swap-banner {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 10px 13px;
  border-radius: 10px;
  font-size: 0.8rem;
}
.nb-swap-banner.is-shift {
  background: #fffbeb;
  border: 1px solid #fcd34d;
  color: #92400e;
}
.nb-swap-banner.is-break {
  background: #f5f3ff;
  border: 1px solid #c4b5fd;
  color: #5b21b6;
}
.nsb-icon { font-size: 1.15rem; line-height: 1.1; }
.nb-swap-banner p { margin: 2px 0 0; font-size: 0.76rem; }

.nb-identity-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 10px;
}
.nb-identity-grid.is-three-col {
  grid-template-columns: 1.3fr 1.1fr 0.7fr;
}
.nb-id-box {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 10px 12px;
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}
.nb-id-box.is-center {
  align-items: center;
  text-align: center;
  justify-content: center;
}
.nb-lbl {
  font-size: 0.65rem;
  font-weight: 800;
  letter-spacing: 0.04em;
  color: #64748b;
}
.nb-val {
  font-size: 0.9rem;
  font-weight: 800;
  color: #0f172a;
  word-break: break-word;
}
.nb-mono { font-family: monospace; }
.nb-sub-val { font-size: 0.71rem; color: #64748b; }
.text-amber { color: #b45309; font-weight: 700; }
.nb-shift-row {
  display: flex;
  align-items: center;
  gap: 5px;
}
.nb-old-shift {
  font-size: 0.74rem;
  font-weight: 800;
  color: #b45309;
}
.nb-shift-lg {
  font-size: 0.95rem !important;
  padding: 4px 12px !important;
}
.nb-cubicle-val {
  font-size: 1.18rem;
  font-weight: 900;
  color: #1d4ed8;
}

.nb-breaks-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: 10px;
}
.nb-break-card {
  border-radius: 12px;
  padding: 12px 15px;
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.nb-break-card.is-b1 {
  background: linear-gradient(135deg, #ecfdf5 0%, #f0fdfa 100%);
  border: 1px solid #a7f3d0;
}
.nb-break-card.is-b2 {
  background: linear-gradient(135deg, #eff6ff 0%, #eef2ff 100%);
  border: 1px solid #bfdbfe;
}
.nb-brk-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.nb-brk-title {
  font-size: 0.76rem;
  font-weight: 800;
  color: #0f172a;
}
.nb-brk-dur {
  font-size: 0.7rem;
  font-weight: 800;
  padding: 2px 8px;
  border-radius: 999px;
  background: #ffffff;
  color: #334155;
  border: 1px solid #cbd5e1;
}
.nb-brk-time {
  font-size: 1.4rem;
  font-weight: 900;
  color: #0f172a;
  font-variant-numeric: tabular-nums;
}
.nb-brk-time small { font-size: 0.8rem; color: #475569; font-weight: 700; }
.nb-brk-empty { font-size: 0.8rem; color: #64748b; }
.nb-brk-prev { font-size: 0.71rem; color: #b45309; font-weight: 700; }
.nb-brk-actual { font-size: 0.73rem; color: #334155; }

.nb-note-box {
  padding: 8px 12px;
  border-radius: 9px;
  background: #f1f5f9;
  color: #334155;
  font-size: 0.77rem;
}

.nb-hist-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 8px;
}
.nb-hist-head h3 { margin: 0; font-size: 0.96rem; font-weight: 800; color: #0f172a; }
.nb-hist-count { font-size: 0.73rem; color: #64748b; font-weight: 700; white-space: nowrap; }

.nb-table-scroll {
  max-height: 460px;
  overflow: auto;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
}
.nb-hist-scroll {
  max-height: 360px;
}
.nb-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.76rem;
}
.nb-table th,
.nb-table td {
  padding: 7px 9px;
  border-bottom: 1px solid #e2e8f0;
  text-align: center;
}
.nb-table thead th {
  position: sticky;
  top: 0;
  z-index: 2;
  background: #0f766e;
  color: #ffffff;
  font-weight: 800;
  white-space: nowrap;
}
.nb-table .td-left { text-align: left; }
.nb-table tbody tr { cursor: pointer; transition: background-color 0.12s ease; }
.nb-table tbody tr:hover { background: #f8fafc; }
.nb-table tbody tr.is-selected { background: #eff6ff; }
.nb-hist-date { font-weight: 800; color: #0f172a; display: flex; align-items: center; flex-wrap: wrap; gap: 6px; }
.nb-today-tag {
  font-size: 0.62rem;
  font-weight: 900;
  padding: 1px 6px;
  border-radius: 4px;
  background: #fef08a;
  color: #854d0e;
}
.nb-swap-tag {
  display: inline-block;
  padding: 2px 7px;
  border-radius: 999px;
  font-size: 0.66rem;
  font-weight: 800;
  background: #fef3c7;
  color: #92400e;
}
.nb-swap-tag.is-brk { background: #ede9fe; color: #5b21b6; }
.nb-ket-sm { font-size: 0.69rem; color: #64748b; margin-top: 2px; }

.nb-st-pill {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 0.68rem;
  font-weight: 800;
  white-space: nowrap;
}
.nb-st-pill.is-duty { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
.nb-st-pill.is-cuti { background: #f3e8ff; color: #6b21a8; border: 1px solid #d8b4fe; }
.nb-st-pill.is-ctsk { background: #ecfccb; color: #3f6212; border: 1px solid #bef264; }
.nb-st-pill.is-ctd { background: #ffe4e6; color: #be123c; border: 1px solid #fda4af; }
.nb-st-pill.is-resign { background: #f1f5f9; color: #475569; }
.nb-st-pill.is-absent { background: #fee2e2; color: #b91c1c; }
.nb-st-pill.is-off { background: #e2e8f0; color: #334155; }

.fs-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 28px;
  padding: 2px 8px;
  border-radius: 6px;
  font-size: 0.72rem;
  font-weight: 800;
}
.fs-badge-shift { background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; }
.fs-badge-po { background: #f97316; color: #000000; border: 1px solid #ea580c; }
.fs-badge-fg { background: #fde047; color: #000000; border: 1px solid #eab308; }
.fs-badge-ai { background: #ffffff; color: #0f172a; border: 1px solid #94a3b8; }
.fs-badge-tr { background: #dbeafe; color: #1e40af; border: 1px solid #93c5fd; }
.fs-badge-off { background: #000000; color: #ffffff; }
.fs-badge-cuti { background: #7030a0; color: #ffffff; }
.fs-badge-ctd { background: #e11d48; color: #ffffff; }
.fs-badge-ctsk { background: #ecfccb; color: #3f6212; border: 1px solid #bef264; }
.fs-badge-resign { background: #f1f5f9; color: #64748b; text-decoration: line-through; }

.nb-team {
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.nb-team-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.nb-team-title-wrap {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.nb-team-title-wrap h3 { margin: 0; font-size: 0.96rem; font-weight: 800; color: #0f172a; }
.nb-layanan-chip {
  font-size: 0.7rem;
  font-weight: 700;
  color: #1e40af;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  padding: 2px 9px;
  border-radius: 999px;
}

.nb-kpi-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.nb-kpi-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 5px 11px;
  border-radius: 999px;
  border: 1px solid #cbd5e1;
  background: #f8fafc;
  color: #334155;
  font-size: 0.74rem;
  font-weight: 700;
  cursor: pointer;
  transition: background-color 0.14s ease, border-color 0.14s ease, color 0.14s ease;
}
.nb-kpi-pill:hover {
  background: #f1f5f9;
  border-color: #94a3b8;
}
.nb-kpi-pill.is-blue.active { background: #dbeafe; border-color: #3b82f6; color: #1e40af; }
.nb-kpi-pill.is-green.active { background: #d1fae5; border-color: #10b981; color: #065f46; }
.nb-kpi-pill.is-amber.active { background: #fef3c7; border-color: #f59e0b; color: #92400e; }
.nb-kpi-pill.is-purple.active { background: #ede9fe; border-color: #8b5cf6; color: #5b21b6; }
.nb-kpi-pill.is-slate.active { background: #e2e8f0; border-color: #64748b; color: #0f172a; }

.nb-team-toolbar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.nb-team-search {
  flex: 1 1 220px;
  width: auto;
  min-width: 200px;
  max-width: 340px;
  height: 34px;
  margin: 0;
  padding: 0 11px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  font-size: 0.78rem;
}
.nb-team-select {
  width: auto;
  min-width: 150px;
  height: 34px;
  margin: 0;
  padding: 0 10px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  font-size: 0.78rem;
  font-weight: 700;
}

.nb-team-table tbody tr { cursor: default; }
.nb-team-table tbody tr.is-me-row { background: #ecfdf5; }
.nb-team-table tbody tr.is-peer-swap { background: #fffdf4; }
.nb-team-table tbody tr.is-peer-off { background: #f8fafc; opacity: 0.9; }
.nb-team-table tbody tr.is-me-row.is-peer-off { background: #eff6ff; opacity: 1; }

.nb-peer-name {
  display: flex;
  align-items: center;
  gap: 6px;
  font-weight: 800;
  color: #0f172a;
}
.nb-me-tag {
  font-size: 0.62rem;
  font-weight: 900;
  padding: 1px 6px;
  border-radius: 999px;
  background: #047857;
  color: #ffffff;
}
.nb-shift-inline {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}
.nb-cub-pill {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 6px;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  color: #1d4ed8;
  font-weight: 800;
  font-size: 0.73rem;
}
.nb-brk-range {
  font-weight: 800;
  color: #0f172a;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}
.nb-peer-tags {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
}
.nb-dash { color: #94a3b8; }
.nb-empty-cell { padding: 18px; color: #64748b; text-align: center; }

@media (max-width: 900px) {
  .nb-identity-grid,
  .nb-identity-grid.is-three-col {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 768px) {
  .nb-head,
  .nb-main,
  .nb-history,
  .nb-team,
  .nb-empty {
    padding: 12px 13px;
  }
  .nb-date-controls {
    width: 100%;
    flex-wrap: nowrap;
  }
  .nb-date-select {
    flex: 1 1 auto;
    width: 1%;
    min-width: 0;
    max-width: none;
  }
  .nb-team-search {
    min-width: 0;
    max-width: none;
    width: 100%;
  }
  .nb-team-select {
    width: 100%;
  }
}

@media (max-width: 480px) {
  .nb-identity-grid,
  .nb-identity-grid.is-three-col {
    grid-template-columns: 1fr;
  }
}
</style>
