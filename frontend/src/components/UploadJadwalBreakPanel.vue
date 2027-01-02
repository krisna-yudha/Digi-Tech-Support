<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import api from '../services/api';
import ActionDialogModal from './ActionDialogModal.vue';
import LabulWorkbookPreview from './LabulWorkbookPreview.vue';
import { getBreakSwapBadgeLabel, getDisplayBreakNote, getFinalShiftBadgeClass } from '../utils/finalScheduleHelper';

const props = defineProps({
  refreshKey: {
    type: Number,
    default: 0,
  },
});

const emit = defineEmits(['updated']);

const activeSubTab = ref('upload'); // 'upload' | 'monitoring' | 'preview' | 'history' | 'trash'
const loadingList = ref(false);
const schedules = ref([]);
const trashCount = ref(0);
const retentionPolicy = ref({ active_days: 10, trash_days: 2 });
const trashSchedules = ref([]);
const loadingTrash = ref(false);
const trashSearch = ref('');
const restoringId = ref(null);
const forceDeletingId = ref(null);
const runningRetention = ref(false);
const errorMsg = ref('');
const successMsg = ref('');

// Upload state
const selectedFile = ref(null);
const fileInputRef = ref(null);
const uploadForm = ref({
  schedule_date: '',
  title: '',
  notes: '',
});
const previewLoading = ref(false);
const previewError = ref('');
const previewData = ref(null);
const preUploadViewMode = ref('monitoring'); // 'monitoring' | 'sheets'
const uploading = ref(false);

// Monitoring & Saved Preview state
const selectedScheduleId = ref(null);
const detailLoading = ref(false);
const detailError = ref('');
const detailSchedule = ref(null);
const detailSheets = ref([]);
const detailEntries = ref([]);
const downloadingId = ref(null);
const deletingId = ref(null);

// Monitoring Filters
const monitorModeFilter = ref('all'); // 'all' | 'on_duty' | 'tukar_shift' | 'tukar_break' | 'off'
const monitorSearch = ref('');
const monitorChannelFilter = ref('');
const monitorShiftFilter = ref('');

// Archive filter
const archiveSearch = ref('');

const deleteDialog = ref({
  open: false,
  action: 'move_trash', // 'move_trash' | 'force_delete' | 'empty_trash'
  target: null,
  loading: false,
});

function formatRetentionLeft(item) {
  if (!item) return '-';
  const days = Number(item.retention_days_left ?? 0);
  const hrs = Number(item.retention_hours_left ?? 0);
  if (hrs <= 0) return 'Siap masuk sampah';
  if (hrs < 24) return `${hrs} jam lagi`;
  return `${days} hari lagi`;
}

function formatTrashLeft(item) {
  if (!item) return '-';
  const hrs = Number(item.trash_hours_left ?? 0);
  if (hrs <= 0) return 'Siap hapus permanen';
  const days = Math.floor(hrs / 24);
  const remH = hrs % 24;
  if (days > 0) return remH > 0 ? `${days} hr ${remH} jam` : `${days} hari`;
  return `${hrs} jam lagi`;
}

function formatArchiveSelectLabel(s) {
  if (!s) return '-';
  const siteTag = s.site ? ` • ${s.site}` : '';
  return `${s.schedule_date}${siteTag} (${s.tukar_shift_count} Tukar, ${s.off_leave_count} OFF)`;
}

function formatShortDateId(iso) {
  if (!iso) return '-';
  const d = new Date(`${String(iso).slice(0, 10)}T00:00:00`);
  if (Number.isNaN(d.getTime())) return iso;
  return d.toLocaleDateString('id-ID', {
    weekday: 'short',
    day: '2-digit',
    month: 'short',
    year: 'numeric',
  });
}

function formatFileSize(bytes) {
  const num = Number(bytes || 0);
  if (!num) return '-';
  if (num < 1024) return `${num} B`;
  if (num < 1024 * 1024) return `${(num / 1024).toFixed(1)} KB`;
  return `${(num / (1024 * 1024)).toFixed(2)} MB`;
}

function getFileExtBadge(filename) {
  const ext = String(filename || '').split('.').pop()?.toUpperCase();
  return ext && ext.length <= 6 ? ext : 'FILE';
}

function formatDateTimeId(iso) {
  if (!iso) return '-';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  return d.toLocaleString('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

function getStatusPillClass(cat) {
  switch (cat) {
    case 'ON_DUTY': return 'st-pill is-duty';
    case 'CUTI': return 'st-pill is-cuti';
    case 'CTSK': return 'st-pill is-ctsk';
    case 'CTD': return 'st-pill is-ctd';
    case 'RESIGN': return 'st-pill is-resign';
    case 'ABSENT': return 'st-pill is-absent';
    default: return 'st-pill is-off';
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

const activeEntriesSource = computed(() => {
  if (activeSubTab.value === 'upload' && previewData.value?.entries) {
    return previewData.value.entries;
  }
  return detailEntries.value || [];
});

const monitoringStats = computed(() => {
  const rows = activeEntriesSource.value;
  return {
    total: rows.length,
    onDuty: rows.filter(r => r.status_category === 'ON_DUTY').length,
    tukarShift: rows.filter(r => Boolean(r.is_shift_swapped)).length,
    tukarBreak: rows.filter(r => Boolean(r.is_break_swapped)).length,
    offLeave: rows.filter(r => r.status_category !== 'ON_DUTY').length,
  };
});

const availableMonitorChannels = computed(() => {
  const set = new Set();
  for (const r of activeEntriesSource.value) {
    if (r.channel) set.add(r.channel);
  }
  return Array.from(set).sort((a, b) => a.localeCompare(b));
});

const availableMonitorShifts = computed(() => {
  const set = new Set();
  for (const r of activeEntriesSource.value) {
    if (r.shift_code) set.add(r.shift_code);
  }
  return Array.from(set).sort((a, b) => a.localeCompare(b));
});

const filteredMonitoringEntries = computed(() => {
  let rows = activeEntriesSource.value || [];
  if (monitorModeFilter.value === 'on_duty') {
    rows = rows.filter(r => r.status_category === 'ON_DUTY');
  } else if (monitorModeFilter.value === 'tukar_shift') {
    rows = rows.filter(r => Boolean(r.is_shift_swapped));
  } else if (monitorModeFilter.value === 'tukar_break') {
    rows = rows.filter(r => Boolean(r.is_break_swapped));
  } else if (monitorModeFilter.value === 'off') {
    rows = rows.filter(r => r.status_category !== 'ON_DUTY');
  }

  if (monitorChannelFilter.value) {
    const targetCh = monitorChannelFilter.value.trim().toLowerCase();
    rows = rows.filter(r => (r.channel || '').trim().toLowerCase() === targetCh);
  }
  if (monitorShiftFilter.value) {
    const targetSh = monitorShiftFilter.value.trim().toUpperCase();
    rows = rows.filter(r => (r.shift_code || '').trim().toUpperCase() === targetSh);
  }

  const q = monitorSearch.value.trim().toLowerCase();
  if (q) {
    rows = rows.filter(r =>
      (r.nama || '').toLowerCase().includes(q)
      || (r.username_sip || '').toLowerCase().includes(q)
      || (r.finger_id || '').toLowerCase().includes(q)
      || (r.channel || '').toLowerCase().includes(q)
      || (r.cubicle || '').toLowerCase().includes(q)
      || (r.swapped_with || '').toLowerCase().includes(q)
      || (r.keterangan || '').toLowerCase().includes(q)
    );
  }

  return rows;
});

const filteredArchiveSchedules = computed(() => {
  const q = archiveSearch.value.trim().toLowerCase();
  if (!q) return schedules.value;
  return schedules.value.filter(s =>
    (s.title || '').toLowerCase().includes(q)
    || (s.original_filename || '').toLowerCase().includes(q)
    || (s.date_label || '').toLowerCase().includes(q)
    || (s.schedule_date || '').toLowerCase().includes(q)
    || (s.uploader_name || '').toLowerCase().includes(q)
  );
});

const filteredTrashSchedules = computed(() => {
  const q = trashSearch.value.trim().toLowerCase();
  if (!q) return trashSchedules.value;
  return trashSchedules.value.filter(s =>
    (s.title || '').toLowerCase().includes(q)
    || (s.original_filename || '').toLowerCase().includes(q)
    || (s.date_label || '').toLowerCase().includes(q)
    || (s.schedule_date || '').toLowerCase().includes(q)
    || (s.trashed_by_name || '').toLowerCase().includes(q)
  );
});

async function fetchSchedules() {
  loadingList.value = true;
  try {
    const { data } = await api.get('/cuti/break-schedules');
    schedules.value = data?.data || [];
    trashCount.value = Number(data?.trash_count ?? trashCount.value);
    if (data?.retention_policy) {
      retentionPolicy.value = data.retention_policy;
    }
    if (schedules.value.length > 0) {
      const exists = schedules.value.some(s => s.id === selectedScheduleId.value);
      if (!exists) {
        selectedScheduleId.value = schedules.value[0].id;
      }
      if ((activeSubTab.value === 'monitoring' || activeSubTab.value === 'preview') && selectedScheduleId.value) {
        await loadScheduleDetail(selectedScheduleId.value);
      }
    } else if (!detailSchedule.value?.is_trashed) {
      selectedScheduleId.value = null;
      detailSchedule.value = null;
      detailSheets.value = [];
      detailEntries.value = [];
    }
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal memuat daftar jadwal break harian.';
  } finally {
    loadingList.value = false;
  }
}

async function fetchTrashSchedules() {
  loadingTrash.value = true;
  try {
    const { data } = await api.get('/cuti/break-schedules/trash');
    trashSchedules.value = data?.data || [];
    trashCount.value = Number(data?.trash_count ?? trashSchedules.value.length);
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal memuat Queue Sampah jadwal break.';
  } finally {
    loadingTrash.value = false;
  }
}

async function runRetentionManual() {
  runningRetention.value = true;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    const { data } = await api.post('/cuti/break-schedules/retention/run');
    successMsg.value = data?.message || 'Pemeriksaan retensi selesai.';
    await Promise.all([fetchSchedules(), fetchTrashSchedules()]);
    emit('updated');
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal menjalankan retensi jadwal break.';
  } finally {
    runningRetention.value = false;
  }
}

async function loadScheduleDetail(id) {
  if (!id) return;
  detailLoading.value = true;
  detailError.value = '';
  try {
    const { data } = await api.get(`/cuti/break-schedules/${id}`);
    detailSchedule.value = data?.schedule || null;
    detailSheets.value = data?.sheets || [];
    detailEntries.value = data?.entries || [];
  } catch (err) {
    detailError.value = err.response?.data?.message || 'Gagal memuat detail jadwal break.';
  } finally {
    detailLoading.value = false;
  }
}

async function onFileSelected(evt) {
  const file = evt?.target?.files?.[0] || null;
  selectedFile.value = file;
  previewData.value = null;
  previewError.value = '';
  errorMsg.value = '';
  successMsg.value = '';
  if (!file) return;

  await runPreUploadPreview(false);
}

async function runPreUploadPreview(useManualDate = false) {
  if (!selectedFile.value) return;
  previewLoading.value = true;
  previewError.value = '';
  try {
    const fd = new FormData();
    fd.append('file', selectedFile.value);
    if (useManualDate && uploadForm.value.schedule_date) {
      fd.append('schedule_date', uploadForm.value.schedule_date);
    }
    const { data } = await api.post('/cuti/break-schedules/preview', fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });
    const prev = data?.preview || null;
    previewData.value = prev;
    if (!useManualDate && prev?.detected_date) {
      uploadForm.value.schedule_date = prev.detected_date;
    }
    if (prev?.date_label && !uploadForm.value.title) {
      const siteTag = prev.site ? ` ${prev.site}` : '';
      uploadForm.value.title = `Jadwal Break${siteTag} - ${prev.date_label}`;
    }
    monitorModeFilter.value = 'all';
    monitorSearch.value = '';
    monitorChannelFilter.value = '';
    monitorShiftFilter.value = '';
  } catch (err) {
    previewError.value = err.response?.data?.message || 'Gagal mendeteksi isi file jadwal break.';
  } finally {
    previewLoading.value = false;
  }
}

function onManualDateChanged() {
  if (selectedFile.value && uploadForm.value.schedule_date) {
    runPreUploadPreview(true);
  }
}

function clearFile() {
  selectedFile.value = null;
  previewData.value = null;
  previewError.value = '';
  uploadForm.value.schedule_date = '';
  uploadForm.value.title = '';
  uploadForm.value.notes = '';
  if (fileInputRef.value) {
    fileInputRef.value.value = '';
  }
}

async function submitUpload() {
  if (!selectedFile.value) {
    errorMsg.value = 'Pilih file Excel/CSV Jadwal Break terlebih dahulu.';
    return;
  }
  uploading.value = true;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    const fd = new FormData();
    fd.append('file', selectedFile.value);
    if (uploadForm.value.schedule_date) fd.append('schedule_date', uploadForm.value.schedule_date);
    if (uploadForm.value.title.trim()) fd.append('title', uploadForm.value.title.trim());
    if (uploadForm.value.notes.trim()) fd.append('notes', uploadForm.value.notes.trim());

    const { data } = await api.post('/cuti/break-schedules', fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });
    successMsg.value = data?.message || 'Jadwal Break berhasil diunggah & disimpan.';
    const newId = data?.data?.id || null;
    clearFile();
    await fetchSchedules();
    if (newId) {
      selectedScheduleId.value = newId;
      await openMonitoringFor(newId);
    }
    emit('updated');
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal mengunggah file Jadwal Break.';
  } finally {
    uploading.value = false;
  }
}

async function switchSubTab(tab) {
  activeSubTab.value = tab;
  monitorModeFilter.value = 'all';
  monitorSearch.value = '';
  monitorChannelFilter.value = '';
  monitorShiftFilter.value = '';
  if ((tab === 'monitoring' || tab === 'preview') && schedules.value.length > 0) {
    if (!selectedScheduleId.value) {
      selectedScheduleId.value = schedules.value[0].id;
    }
    await loadScheduleDetail(selectedScheduleId.value);
  } else if (tab === 'history') {
    await fetchSchedules();
  } else if (tab === 'trash') {
    await fetchTrashSchedules();
  }
}

async function openMonitoringFor(id) {
  selectedScheduleId.value = id;
  activeSubTab.value = 'monitoring';
  await loadScheduleDetail(id);
}

async function openPreviewFor(id) {
  selectedScheduleId.value = id;
  activeSubTab.value = 'preview';
  await loadScheduleDetail(id);
}

async function downloadOriginalFile(item) {
  if (!item?.id) return;
  downloadingId.value = item.id;
  errorMsg.value = '';
  try {
    const res = await api.get(`/cuti/break-schedules/${item.id}/file`, {
      responseType: 'blob',
    });
    const contentType = res.headers['content-type'] || item.mime_type || 'application/octet-stream';
    const blob = new Blob([res.data], { type: contentType });
    const url = window.URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = item.original_filename || `jadwal-break-${item.schedule_date || item.id}.xlsx`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => window.URL.revokeObjectURL(url), 10000);
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal mengunduh file asli Jadwal Break.';
  } finally {
    downloadingId.value = null;
  }
}

function promptDelete(item) {
  deleteDialog.value = {
    open: true,
    action: 'move_trash',
    target: item,
    loading: false,
  };
}

function promptForceDelete(item) {
  deleteDialog.value = {
    open: true,
    action: 'force_delete',
    target: item,
    loading: false,
  };
}

function promptEmptyTrash() {
  deleteDialog.value = {
    open: true,
    action: 'empty_trash',
    target: null,
    loading: false,
  };
}

async function restoreFromTrash(item) {
  if (!item?.id) return;
  restoringId.value = item.id;
  errorMsg.value = '';
  successMsg.value = '';
  try {
    const { data } = await api.post(`/cuti/break-schedules/${item.id}/restore`);
    successMsg.value = data?.message || 'Arsip berhasil dipulihkan dari Queue Sampah.';
    await Promise.all([fetchSchedules(), fetchTrashSchedules()]);
    emit('updated');
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal memulihkan arsip dari Queue Sampah.';
  } finally {
    restoringId.value = null;
  }
}

async function confirmDelete() {
  const action = deleteDialog.value.action;
  const item = deleteDialog.value.target;
  if (action !== 'empty_trash' && !item) return;

  deleteDialog.value.loading = true;
  if (action === 'move_trash') deletingId.value = item.id;
  if (action === 'force_delete') forceDeletingId.value = item.id;
  errorMsg.value = '';
  successMsg.value = '';

  try {
    if (action === 'empty_trash') {
      const { data } = await api.post('/cuti/break-schedules/trash/empty');
      successMsg.value = data?.message || 'Queue Sampah berhasil dikosongkan.';
    } else if (action === 'force_delete') {
      const { data } = await api.delete(`/cuti/break-schedules/${item.id}/force`);
      successMsg.value = data?.message || 'Arsip dan file berhasil dihapus permanen.';
    } else {
      const { data } = await api.delete(`/cuti/break-schedules/${item.id}`);
      successMsg.value = data?.message || 'Arsip dipindahkan ke Queue Sampah (2 hari).';
    }
    deleteDialog.value.open = false;
    await Promise.all([fetchSchedules(), fetchTrashSchedules()]);
    emit('updated');
  } catch (err) {
    errorMsg.value = err.response?.data?.message || 'Gagal memproses penghapusan arsip.';
    deleteDialog.value.open = false;
  } finally {
    deleteDialog.value.loading = false;
    deletingId.value = null;
    forceDeletingId.value = null;
  }
}

const confirmModalProps = computed(() => {
  const act = deleteDialog.value.action;
  const item = deleteDialog.value.target;
  if (act === 'empty_trash') {
    return {
      title: 'Kosongkan Queue Sampah',
      message: 'Seluruh file Excel dan data break di Queue Sampah akan dihapus permanen sekarang dan tidak dapat dipulihkan.',
      details: [{ label: 'Jumlah Item', value: `${trashSchedules.value.length} arsip` }],
      confirmText: 'Ya, Kosongkan Sampah',
    };
  }
  if (act === 'force_delete') {
    return {
      title: 'Hapus Permanen dari Sampah',
      message: 'File Excel dan seluruh data break arsip ini akan dihapus permanen dan tidak dapat dipulihkan kembali.',
      details: item ? [
        { label: 'Tanggal', value: item.schedule_date },
        { label: 'Judul', value: item.title },
        { label: 'File Asli', value: item.original_filename },
      ] : [],
      confirmText: 'Ya, Hapus Permanen',
    };
  }
  return {
    title: 'Pindahkan ke Queue Sampah',
    message: 'Arsip akan dipindahkan ke Queue Sampah selama 2 hari sebelum terhapus otomatis (dapat dipulihkan). Perubahan jadwal hariannya pada matriks naker dikembalikan sementara.',
    details: item ? [
      { label: 'Tanggal', value: item.schedule_date },
      { label: 'Judul', value: item.title },
      { label: 'File Asli', value: item.original_filename },
    ] : [],
    confirmText: 'Pindah ke Sampah',
  };
});

watch(() => props.refreshKey, () => {
  fetchSchedules();
  if (activeSubTab.value === 'trash') {
    fetchTrashSchedules();
  }
});

onMounted(() => {
  fetchSchedules();
});
</script>

<template>
  <div class="ubp-wrap">
    <!-- Sub-Navigation Bar -->
    <div class="ubp-subnav-bar">
      <div class="ubp-subnav-tabs" role="tablist">
        <button
          type="button"
          class="ubp-subtab-btn"
          :class="{ active: activeSubTab === 'upload' }"
          @click="switchSubTab('upload')"
        >
          <span>📤 Upload Break</span>
        </button>
        <button
          type="button"
          class="ubp-subtab-btn"
          :class="{ active: activeSubTab === 'monitoring' }"
          @click="switchSubTab('monitoring')"
        >
          <span>🔍 Monitoring Tukar &amp; OFF</span>
          <span v-if="detailSchedule" class="ubp-pill is-ok">
            {{ detailSchedule.schedule_date }}
          </span>
        </button>
        <button
          type="button"
          class="ubp-subtab-btn"
          :class="{ active: activeSubTab === 'preview' }"
          @click="switchSubTab('preview')"
        >
          <span>📊 Preview Excel</span>
        </button>
        <button
          type="button"
          class="ubp-subtab-btn"
          :class="{ active: activeSubTab === 'history' }"
          @click="switchSubTab('history')"
        >
          <span>🕘 Arsip &amp; Unduh</span>
          <span v-if="schedules.length > 0" class="ubp-pill">{{ schedules.length }}</span>
        </button>
        <button
          type="button"
          class="ubp-subtab-btn"
          :class="{ active: activeSubTab === 'trash' }"
          @click="switchSubTab('trash')"
        >
          <span>🗑 Queue Sampah</span>
          <span v-if="trashCount > 0" class="ubp-pill is-warn">{{ trashCount }}</span>
        </button>
      </div>
    </div>

    <!-- Feedback Alerts -->
    <div v-if="successMsg" class="ubp-alert is-ok">
      <span>✓ {{ successMsg }}</span>
      <button type="button" class="ubp-alert-x" @click="successMsg = ''">&times;</button>
    </div>
    <div v-if="errorMsg" class="ubp-alert is-err">
      <span>⚠ {{ errorMsg }}</span>
      <button type="button" class="ubp-alert-x" @click="errorMsg = ''">&times;</button>
    </div>

    <!-- SUB-TAB 1: UPLOAD JADWAL BREAK HARIAN -->
    <div v-if="activeSubTab === 'upload'" class="ubp-card card">
      <div class="ubp-card-head">
        <div>
          <h3 class="ubp-title">📤 Upload Jadwal Break Harian</h3>
          <p class="ubp-sub">
            Format sheet tanggal (mis. 31) &amp; ACTUAL. Otomatis sinkron ke jadwal harian dan menu Break Naker.
          </p>
        </div>
      </div>

      <form @submit.prevent="submitUpload" class="ubp-form-grid">
        <div class="ubp-field ubp-span-2">
          <label class="ubp-label">FILE EXCEL JADWAL BREAK * <span class="ubp-hint">(XLSX / XLS / CSV, maks 20 MB)</span></label>
          <div class="ubp-dropzone">
            <input
              ref="fileInputRef"
              type="file"
              accept=".xlsx,.xls,.csv,.txt"
              class="ubp-file-input"
              @change="onFileSelected"
            />
            <div v-if="selectedFile" class="ubp-file-chosen">
              <span class="ubp-ext-badge">{{ getFileExtBadge(selectedFile.name) }}</span>
              <span class="ubp-file-name">{{ selectedFile.name }}</span>
              <span class="ubp-file-size">({{ formatFileSize(selectedFile.size) }})</span>
              <button type="button" class="ubp-btn-clear" @click.stop="clearFile">Ganti / Hapus</button>
            </div>
            <div v-else class="ubp-file-placeholder">
              Pilih atau letakkan file Excel Jadwal Break (mis. BREAK SMG 31 DESEMBER 2026.xlsx)...
            </div>
          </div>
        </div>

        <div class="ubp-field">
          <label class="ubp-label">TANGGAL JADWAL *</label>
          <input
            v-model="uploadForm.schedule_date"
            type="date"
            class="ubp-input"
            @change="onManualDateChanged"
          />
        </div>

        <div class="ubp-field">
          <label class="ubp-label">JUDUL ARSIP <span class="ubp-hint">(opsional)</span></label>
          <input
            v-model="uploadForm.title"
            type="text"
            placeholder="Otomatis dari tanggal &amp; site jika kosong"
            class="ubp-input"
          />
        </div>

        <div class="ubp-field ubp-span-2">
          <label class="ubp-label">CATATAN <span class="ubp-hint">(opsional)</span></label>
          <input
            v-model="uploadForm.notes"
            type="text"
            placeholder="Catatan penyesuaian shift / break (opsional)..."
            class="ubp-input"
          />
        </div>

        <!-- Preview Detection Panel -->
        <div v-if="previewLoading" class="ubp-span-2 ubp-loading-box">
          ⏳ Membaca sheet tanggal &amp; ACTUAL, jam Break 1 &amp; Break 2, Tukar Shift, dan status OFF naker...
        </div>
        <div v-else-if="previewError" class="ubp-span-2 ubp-alert is-err">
          <span>⚠ {{ previewError }}</span>
        </div>
        <div v-else-if="previewData" class="ubp-span-2 ubp-preview-wrap">
          <div class="ubp-preview-head">
            <div class="ubp-badges">
              <span class="ubp-det-pill is-ok">✓ Terdeteksi</span>
              <span class="ubp-det-pill">📅 {{ previewData.date_label }}</span>
              <span v-if="previewData.site" class="ubp-det-pill">🏢 SITE {{ previewData.site }}</span>
              <span class="ubp-det-pill">📄 Sheet: {{ previewData.source_sheet }}</span>
            </div>

            <div class="ubp-mode-switch">
              <button
                type="button"
                class="ubp-mode-btn"
                :class="{ active: preUploadViewMode === 'monitoring' }"
                @click="preUploadViewMode = 'monitoring'"
              >
                🔍 Monitoring Data ({{ previewData.total_nakers_count }})
              </button>
              <button
                type="button"
                class="ubp-mode-btn"
                :class="{ active: preUploadViewMode === 'sheets' }"
                @click="preUploadViewMode = 'sheets'"
              >
                📊 Preview Excel ({{ previewData.sheets?.length || 0 }} Sheet)
              </button>
            </div>
          </div>

          <!-- KPI Ringkas Sebelum Simpan -->
          <div class="ubp-kpi-row">
            <button type="button" class="ubp-kpi is-blue" :class="{ active: monitorModeFilter === 'all' }" @click="monitorModeFilter = 'all'">
              <span>Total Naker</span>
              <strong>{{ monitoringStats.total }}</strong>
            </button>
            <button type="button" class="ubp-kpi is-green" :class="{ active: monitorModeFilter === 'on_duty' }" @click="monitorModeFilter = 'on_duty'">
              <span>On Duty</span>
              <strong>{{ monitoringStats.onDuty }}</strong>
            </button>
            <button type="button" class="ubp-kpi is-amber" :class="{ active: monitorModeFilter === 'tukar_shift' }" @click="monitorModeFilter = 'tukar_shift'">
              <span>Tukar Shift</span>
              <strong>{{ monitoringStats.tukarShift }}</strong>
            </button>
            <button type="button" class="ubp-kpi is-purple" :class="{ active: monitorModeFilter === 'tukar_break' }" @click="monitorModeFilter = 'tukar_break'">
              <span>Tukar Break</span>
              <strong>{{ monitoringStats.tukarBreak }}</strong>
            </button>
            <button type="button" class="ubp-kpi is-slate" :class="{ active: monitorModeFilter === 'off' }" @click="monitorModeFilter = 'off'">
              <span>OFF / Cuti / Resign</span>
              <strong>{{ monitoringStats.offLeave }}</strong>
            </button>
          </div>

          <!-- Monitoring Preview Table -->
          <template v-if="preUploadViewMode === 'monitoring'">
            <div class="ubp-filter-row">
              <input v-model="monitorSearch" type="text" placeholder="Cari nama, SIP, cubicle, partner tukar..." class="ubp-search" />
              <select v-model="monitorChannelFilter" class="ubp-select">
                <option value="">Semua Channel</option>
                <option v-for="ch in availableMonitorChannels" :key="'pch-' + ch" :value="ch">{{ ch }}</option>
              </select>
              <select v-model="monitorShiftFilter" class="ubp-select">
                <option value="">Semua Shift</option>
                <option v-for="sh in availableMonitorShifts" :key="'psh-' + sh" :value="sh">{{ sh }}</option>
              </select>
            </div>

            <div class="ubp-table-scroll">
              <table class="ubp-table">
                <thead>
                  <tr>
                    <th>No</th>
                    <th>Nama / SIP</th>
                    <th>Channel</th>
                    <th>Shift</th>
                    <th>Cubicle</th>
                    <th>Break 1</th>
                    <th>Break 2</th>
                    <th>Monitoring Tukar / OFF</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-if="filteredMonitoringEntries.length === 0">
                    <td colspan="8" class="ubp-empty-row">Tidak ada data naker pada filter ini.</td>
                  </tr>
                  <tr
                    v-for="(row, idx) in filteredMonitoringEntries"
                    :key="'pr-' + idx + '-' + row.norm_nama"
                    :class="{ 'is-swap-row': row.is_shift_swapped || row.is_break_swapped, 'is-off-row': row.status_category !== 'ON_DUTY' }"
                  >
                    <td>{{ idx + 1 }}</td>
                    <td class="td-left">
                      <div class="nm-main">{{ row.nama }}</div>
                      <div class="nm-sub">{{ row.username_sip || '-' }} <span v-if="row.finger_id">&bull; Finger {{ row.finger_id }}</span></div>
                    </td>
                    <td class="td-left td-ch">{{ row.channel || '-' }}</td>
                    <td>
                      <div class="sh-cell-wrap">
                        <span v-if="row.is_shift_swapped && row.original_shift_code" class="sh-old">{{ row.original_shift_code }} &rarr;</span>
                        <span class="fs-badge" :class="getFinalShiftBadgeClass(row.shift_code)">{{ row.shift_code || '-' }}</span>
                      </div>
                      <div v-if="row.final_schedule_shift && row.final_schedule_shift !== row.shift_code" class="sh-final-diff">
                        Final: {{ row.final_schedule_shift }}
                      </div>
                    </td>
                    <td><span v-if="row.cubicle" class="cub-badge">{{ row.cubicle }}</span><span v-else class="td-dash">-</span></td>
                    <td>
                      <template v-if="row.break1_start">
                        <div class="brk-time">{{ row.break1_start }} - {{ row.break1_end }}</div>
                        <div class="brk-dur">{{ row.break1_duration || '-' }}</div>
                      </template>
                      <span v-else class="td-dash">-</span>
                    </td>
                    <td>
                      <template v-if="row.break2_start">
                        <div class="brk-time">{{ row.break2_start }} - {{ row.break2_end }}</div>
                        <div class="brk-dur">{{ row.break2_duration || '-' }}</div>
                      </template>
                      <span v-else class="td-dash">-</span>
                    </td>
                    <td class="td-left">
                      <div class="tag-stack">
                        <span :class="getStatusPillClass(row.status_category)">{{ getStatusLabel(row.status_category) }}</span>
                        <span v-if="row.is_shift_swapped" class="mon-tag is-shift">{{ getBreakSwapBadgeLabel(row) }}</span>
                        <span v-if="row.is_break_swapped" class="mon-tag is-break">🕒 Tukar Break</span>
                      </div>
                      <div v-if="getDisplayBreakNote(row)" class="ket-note">{{ getDisplayBreakNote(row) }}</div>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </template>

          <!-- Multi-sheet Raw Workbook Preview -->
          <LabulWorkbookPreview
            v-else
            :sheets="previewData.sheets || []"
            :entries="[]"
            :sheets-only="true"
            :hide-meta-chips="true"
          />
        </div>

        <div class="ubp-span-2 ubp-actions-end">
          <button
            v-if="selectedFile"
            type="button"
            class="ubp-btn-outline"
            :disabled="uploading"
            @click="clearFile"
          >
            Reset
          </button>
          <button
            type="submit"
            class="ubp-btn-primary"
            :disabled="uploading || previewLoading || !selectedFile"
          >
            {{ uploading ? 'Menyimpan...' : '💾 Simpan & Terapkan' }}
          </button>
        </div>
      </form>
    </div>

    <!-- SUB-TAB 2: MONITORING TUKAR SHIFT, TUKAR BREAK & OFF -->
    <div v-else-if="activeSubTab === 'monitoring'" class="ubp-card card">
      <div class="ubp-card-head">
        <div>
          <h3 class="ubp-title">🔍 Monitoring Tukar Shift, Break &amp; OFF</h3>
          <p v-if="detailSchedule" class="ubp-sub">
            <strong>{{ detailSchedule.original_filename }}</strong> &bull; Diunggah: {{ detailSchedule.uploader_name }}
          </p>
        </div>
        <div class="ubp-head-controls">
          <select
            v-if="schedules.length > 0"
            v-model="selectedScheduleId"
            class="ubp-select ubp-archive-sel"
            @change="loadScheduleDetail(selectedScheduleId)"
          >
            <option v-for="s in schedules" :key="'ms-' + s.id" :value="s.id">
              {{ formatArchiveSelectLabel(s) }}
            </option>
          </select>
          <button
            v-if="detailSchedule"
            type="button"
            class="ubp-btn-outline"
            @click="openPreviewFor(detailSchedule.id)"
          >
            📊 Preview Excel
          </button>
          <button
            v-if="detailSchedule?.has_file"
            type="button"
            class="ubp-btn-outline"
            :disabled="downloadingId === detailSchedule.id"
            @click="downloadOriginalFile(detailSchedule)"
          >
            {{ downloadingId === detailSchedule.id ? 'Mengunduh...' : '⬇ Unduh Asli' }}
          </button>
        </div>
      </div>

      <div v-if="loadingList || detailLoading" class="ubp-loading-box">Memuat data monitoring jadwal break...</div>
      <div v-else-if="detailError" class="ubp-alert is-err">⚠ {{ detailError }}</div>
      <div v-else-if="!detailSchedule" class="ubp-empty-box">
        Belum ada Jadwal Break Harian yang diunggah DC. Silakan unggah di tab <strong>Upload Jadwal Break</strong>.
      </div>
      <template v-else>
        <div class="ubp-kpi-row">
          <button type="button" class="ubp-kpi is-blue" :class="{ active: monitorModeFilter === 'all' }" @click="monitorModeFilter = 'all'">
            <span>Total Naker</span>
            <strong>{{ monitoringStats.total }}</strong>
          </button>
          <button type="button" class="ubp-kpi is-green" :class="{ active: monitorModeFilter === 'on_duty' }" @click="monitorModeFilter = 'on_duty'">
            <span>On Duty</span>
            <strong>{{ monitoringStats.onDuty }}</strong>
          </button>
          <button type="button" class="ubp-kpi is-amber" :class="{ active: monitorModeFilter === 'tukar_shift' }" @click="monitorModeFilter = 'tukar_shift'">
            <span>Tukar Shift</span>
            <strong>{{ monitoringStats.tukarShift }}</strong>
          </button>
          <button type="button" class="ubp-kpi is-purple" :class="{ active: monitorModeFilter === 'tukar_break' }" @click="monitorModeFilter = 'tukar_break'">
            <span>Tukar Break</span>
            <strong>{{ monitoringStats.tukarBreak }}</strong>
          </button>
          <button type="button" class="ubp-kpi is-slate" :class="{ active: monitorModeFilter === 'off' }" @click="monitorModeFilter = 'off'">
            <span>OFF / Cuti / Resign</span>
            <strong>{{ monitoringStats.offLeave }}</strong>
          </button>
        </div>

        <div class="ubp-filter-row">
          <input v-model="monitorSearch" type="text" placeholder="Cari nama, SIP, finger, cubicle, partner..." class="ubp-search" />
          <select v-model="monitorChannelFilter" class="ubp-select is-channel-sel">
            <option value="">Semua Channel ({{ availableMonitorChannels.length }})</option>
            <option v-for="ch in availableMonitorChannels" :key="'mch-' + ch" :value="ch">{{ ch }}</option>
          </select>
          <select v-model="monitorShiftFilter" class="ubp-select is-shift-sel">
            <option value="">Semua Shift</option>
            <option v-for="sh in availableMonitorShifts" :key="'msh-' + sh" :value="sh">{{ sh }}</option>
          </select>
          <span class="ubp-count-lbl">
            {{ filteredMonitoringEntries.length === activeEntriesSource.length
              ? `${activeEntriesSource.length} naker`
              : `${filteredMonitoringEntries.length}/${activeEntriesSource.length} naker` }}
          </span>
        </div>

        <div class="ubp-table-scroll">
          <table class="ubp-table">
            <thead>
              <tr>
                <th>No</th>
                <th>Nama &amp; SIP / Finger</th>
                <th>Channel</th>
                <th>Shift</th>
                <th>Cubicle</th>
                <th>Break 1</th>
                <th>Break 2</th>
                <th>Actual Break / AUX</th>
                <th>Monitoring Tukar / OFF</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="filteredMonitoringEntries.length === 0">
                <td colspan="9" class="ubp-empty-row">Tidak ada naker yang sesuai filter monitoring.</td>
              </tr>
              <tr
                v-for="(row, idx) in filteredMonitoringEntries"
                :key="'mr-' + row.id"
                :class="{ 'is-swap-row': row.is_shift_swapped || row.is_break_swapped, 'is-off-row': row.status_category !== 'ON_DUTY' }"
              >
                <td>{{ idx + 1 }}</td>
                <td class="td-left">
                  <div class="nm-main">{{ row.nama }}</div>
                  <div class="nm-sub">
                    {{ row.username_sip || '-' }}
                    <span v-if="row.finger_id">&bull; Finger {{ row.finger_id }}</span>
                  </div>
                </td>
                <td class="td-left td-ch">{{ row.channel || '-' }}</td>
                <td>
                  <div class="sh-cell-wrap">
                    <span v-if="row.is_shift_swapped && row.original_shift_code" class="sh-old">{{ row.original_shift_code }} &rarr;</span>
                    <span class="fs-badge" :class="getFinalShiftBadgeClass(row.shift_code)">{{ row.shift_code || '-' }}</span>
                  </div>
                  <div v-if="row.final_schedule_shift && row.final_schedule_shift !== row.shift_code" class="sh-final-diff">
                    Jadwal Final: {{ row.final_schedule_shift }}
                  </div>
                </td>
                <td><span v-if="row.cubicle" class="cub-badge">{{ row.cubicle }}</span><span v-else class="td-dash">-</span></td>
                <td>
                  <template v-if="row.break1_start">
                    <div class="brk-time">{{ row.break1_start }} - {{ row.break1_end }}</div>
                    <div class="brk-dur">{{ row.break1_duration || '-' }}</div>
                  </template>
                  <span v-else class="td-dash">-</span>
                </td>
                <td>
                  <template v-if="row.break2_start">
                    <div class="brk-time">{{ row.break2_start }} - {{ row.break2_end }}</div>
                    <div class="brk-dur">{{ row.break2_duration || '-' }}</div>
                  </template>
                  <span v-else class="td-dash">-</span>
                </td>
                <td class="td-left">
                  <div v-if="row.actual_break1_start || row.actual_break2_start" class="act-brk-box">
                    <div v-if="row.actual_break1_start">
                      B1: <strong>{{ row.actual_break1_start }}-{{ row.actual_break1_end || '?' }}</strong>
                      <span v-if="row.actual_break1_status"> ({{ row.actual_break1_status }})</span>
                    </div>
                    <div v-if="row.actual_break2_start">
                      B2: <strong>{{ row.actual_break2_start }}-{{ row.actual_break2_end || '?' }}</strong>
                      <span v-if="row.actual_break2_status"> ({{ row.actual_break2_status }})</span>
                    </div>
                    <div v-if="row.actual_break1_reason || row.actual_break2_reason" class="ket-note">
                      {{ [row.actual_break1_reason, row.actual_break2_reason].filter(Boolean).join(' • ') }}
                    </div>
                  </div>
                  <span v-else class="td-dash">-</span>
                </td>
                <td class="td-left">
                  <div class="tag-stack">
                    <span :class="getStatusPillClass(row.status_category)">{{ getStatusLabel(row.status_category) }}</span>
                    <span v-if="row.is_shift_swapped" class="mon-tag is-shift">{{ getBreakSwapBadgeLabel(row) }}</span>
                    <span v-if="row.is_break_swapped" class="mon-tag is-break">🕒 Tukar Break</span>
                  </div>
                  <div v-if="getDisplayBreakNote(row)" class="ket-note">{{ getDisplayBreakNote(row) }}</div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </template>
    </div>

    <!-- SUB-TAB 3: PREVIEW EXCEL WORKBOOK TERSIMPAN -->
    <div v-else-if="activeSubTab === 'preview'" class="ubp-card card">
      <div v-if="schedules.length === 0 && !detailSchedule" class="ubp-empty-box">
        Belum ada arsip Jadwal Break tersimpan untuk dipreview.
      </div>
      <div v-else-if="detailLoading" class="ubp-loading-box">Memuat sheet tanggal &amp; ACTUAL jadwal break...</div>
      <div v-else-if="detailError" class="ubp-alert is-err">⚠ {{ detailError }}</div>
      <template v-else-if="detailSchedule">
        <div v-if="detailSchedule.is_trashed" class="ubp-trash-banner">
          <span>🗑 Item ini berada di <strong>Queue Sampah</strong> ({{ formatTrashLeft(detailSchedule) }} menuju hapus permanen).</span>
          <button
            type="button"
            class="ubp-act-btn is-restore"
            :disabled="restoringId === detailSchedule.id"
            @click="restoreFromTrash(detailSchedule)"
          >
            {{ restoringId === detailSchedule.id ? 'Memulihkan...' : '♻ Pulihkan' }}
          </button>
        </div>
        <LabulWorkbookPreview
          :sheets="detailSheets"
          :entries="[]"
          :sheets-only="true"
          :hide-meta-chips="true"
          :has-file="Boolean(detailSchedule.has_file)"
          :downloading-file="downloadingId === detailSchedule.id"
          @download-file="downloadOriginalFile(detailSchedule)"
        >
          <template #selector>
            <select
              v-if="schedules.length > 0 && !detailSchedule.is_trashed"
              v-model="selectedScheduleId"
              class="ubp-select ubp-archive-sel"
              @change="loadScheduleDetail(selectedScheduleId)"
            >
              <option v-for="s in schedules" :key="'ps-' + s.id" :value="s.id">
                {{ formatArchiveSelectLabel(s) }} — {{ s.original_filename }}
              </option>
            </select>
            <span v-else class="ubp-det-pill">
              📄 {{ detailSchedule.schedule_date }} — {{ detailSchedule.original_filename }}
            </span>
          </template>
        </LabulWorkbookPreview>
      </template>
    </div>

    <!-- SUB-TAB 4: ARSIP & UNDUH FILE ASLI -->
    <div v-else-if="activeSubTab === 'history'" class="ubp-card card">
      <div class="ubp-card-head">
        <div>
          <h3 class="ubp-title">🕘 Arsip Jadwal Break ({{ filteredArchiveSchedules.length }})</h3>
          <p class="ubp-sub">
            Retensi {{ retentionPolicy.active_days }} hari aktif &rarr; Queue Sampah {{ retentionPolicy.trash_days }} hari &rarr; hapus otomatis (file &amp; data).
          </p>
        </div>
        <div class="ubp-head-controls">
          <input v-model="archiveSearch" type="text" placeholder="Cari tanggal, judul, nama file..." class="ubp-search-sm" />
          <button type="button" class="ubp-btn-outline" @click="fetchSchedules" :disabled="loadingList">
            {{ loadingList ? 'Memuat...' : '↻ Refresh' }}
          </button>
          <button
            type="button"
            class="ubp-btn-outline"
            :disabled="runningRetention"
            @click="runRetentionManual"
            title="Jalankan pemeriksaan retensi 10 hari & hapus sampah 2 hari sekarang"
          >
            {{ runningRetention ? 'Memeriksa...' : '⏳ Cek Retensi' }}
          </button>
        </div>
      </div>

      <div v-if="loadingList && schedules.length === 0" class="ubp-loading-box">Memuat arsip jadwal break...</div>
      <div v-else-if="filteredArchiveSchedules.length === 0" class="ubp-empty-box">
        Belum ada arsip Jadwal Break aktif. <template v-if="trashCount > 0">Periksa tab <strong>Queue Sampah ({{ trashCount }})</strong>.</template>
      </div>
      <div v-else class="ubp-table-scroll">
        <table class="ubp-table">
          <thead>
            <tr>
              <th>Tanggal</th>
              <th class="td-left">Dokumen &amp; File Asli</th>
              <th>Ringkasan Monitoring</th>
              <th class="td-left">Pengunggah &amp; Retensi</th>
              <th style="text-align: right;">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in filteredArchiveSchedules" :key="'arc-' + item.id">
              <td class="td-date-col">
                <span class="arc-date-pill">{{ item.schedule_date }}</span>
                <div class="nm-sub nm-nowrap">{{ formatShortDateId(item.schedule_date) }}</div>
              </td>
              <td class="td-left">
                <div class="arc-title">{{ item.title }}</div>
                <div class="arc-file-meta">
                  <span class="ubp-ext-badge">{{ getFileExtBadge(item.original_filename) }}</span>
                  <span class="arc-fname">{{ item.original_filename }}</span>
                  <span class="arc-fsize">({{ formatFileSize(item.file_size) }})</span>
                </div>
                <div v-if="item.notes" class="ket-note">{{ item.notes }}</div>
              </td>
              <td>
                <div class="arc-counts">
                  <span class="st-pill is-duty">{{ item.on_duty_count }} Duty</span>
                  <span v-if="item.tukar_shift_count > 0" class="mon-tag is-shift">{{ item.tukar_shift_count }} Tukar Shift</span>
                  <span v-if="item.tukar_break_count > 0" class="mon-tag is-break">{{ item.tukar_break_count }} Tukar Break</span>
                  <span class="st-pill is-off">{{ item.off_leave_count }} OFF/Cuti</span>
                </div>
              </td>
              <td class="td-left td-meta-col">
                <div class="nm-main">{{ item.uploader_name }}</div>
                <div class="nm-sub nm-nowrap">{{ formatDateTimeId(item.created_at) }}</div>
                <div class="ret-badge" :class="{ 'is-soon': (item.retention_days_left ?? 10) <= 2 }">
                  ⏳ Retensi: {{ formatRetentionLeft(item) }}
                </div>
              </td>
              <td style="text-align: right; white-space: nowrap;">
                <div class="arc-actions">
                  <button type="button" class="ubp-act-btn is-mon" @click="openMonitoringFor(item.id)">🔍 Monitor</button>
                  <button type="button" class="ubp-act-btn is-prev" @click="openPreviewFor(item.id)">📊 Preview</button>
                  <button
                    v-if="item.has_file"
                    type="button"
                    class="ubp-act-btn is-dl"
                    :disabled="downloadingId === item.id"
                    @click="downloadOriginalFile(item)"
                  >
                    {{ downloadingId === item.id ? '...' : '⬇ Unduh' }}
                  </button>
                  <button
                    type="button"
                    class="ubp-act-btn is-del"
                    :disabled="deletingId === item.id"
                    @click="promptDelete(item)"
                  >
                    🗑 Sampah
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- SUB-TAB 5: QUEUE SAMPAH & RETENSI 2 HARI -->
    <div v-else class="ubp-card card">
      <div class="ubp-card-head">
        <div>
          <h3 class="ubp-title">🗑 Queue Sampah Jadwal Break ({{ filteredTrashSchedules.length }})</h3>
          <p class="ubp-sub">
            Otomatis menampung data &gt; {{ retentionPolicy.active_days }} hari atau hapus manual. File &amp; data terhapus permanen setelah {{ retentionPolicy.trash_days }} hari di sampah.
          </p>
        </div>
        <div class="ubp-head-controls">
          <input v-model="trashSearch" type="text" placeholder="Cari file di sampah..." class="ubp-search-sm" />
          <button
            type="button"
            class="ubp-btn-outline"
            :disabled="runningRetention"
            @click="runRetentionManual"
          >
            {{ runningRetention ? 'Memeriksa...' : '⏳ Cek Retensi' }}
          </button>
          <button
            v-if="trashSchedules.length > 0"
            type="button"
            class="ubp-btn-danger-outline"
            @click="promptEmptyTrash"
          >
            🗑 Kosongkan Sampah
          </button>
        </div>
      </div>

      <div v-if="loadingTrash && trashSchedules.length === 0" class="ubp-loading-box">Memuat Queue Sampah...</div>
      <div v-else-if="filteredTrashSchedules.length === 0" class="ubp-empty-box">
        Queue Sampah kosong. Arsip jadwal break aktif otomatis masuk ke sini setelah {{ retentionPolicy.active_days }} hari.
      </div>
      <div v-else class="ubp-table-scroll">
        <table class="ubp-table">
          <thead>
            <tr>
              <th>Tanggal</th>
              <th class="td-left">Dokumen &amp; File</th>
              <th class="td-left">Masuk Sampah</th>
              <th class="td-left">Hapus Permanen</th>
              <th style="text-align: right;">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in filteredTrashSchedules" :key="'tr-' + item.id" class="is-off-row">
              <td class="td-date-col">
                <span class="arc-date-pill">{{ item.schedule_date }}</span>
                <div class="nm-sub nm-nowrap">{{ formatShortDateId(item.schedule_date) }}</div>
              </td>
              <td class="td-left">
                <div class="arc-title">{{ item.title }}</div>
                <div class="arc-file-meta">
                  <span class="ubp-ext-badge">{{ getFileExtBadge(item.original_filename) }}</span>
                  <span class="arc-fname">{{ item.original_filename }}</span>
                  <span class="arc-fsize">({{ formatFileSize(item.file_size) }})</span>
                </div>
              </td>
              <td class="td-left">
                <span class="mon-tag" :class="item.trash_source === 'auto_retention' ? 'is-break' : 'is-shift'">
                  {{ item.trash_source === 'auto_retention' ? 'Otomatis 10 Hari' : 'Hapus Manual' }}
                </span>
                <div class="nm-sub">{{ formatDateTimeId(item.deleted_at) }}</div>
                <div class="nm-sub">Oleh: {{ item.trashed_by_name || '-' }}</div>
              </td>
              <td class="td-left">
                <div class="ret-badge is-danger">🗑 {{ formatTrashLeft(item) }}</div>
                <div class="nm-sub">{{ formatDateTimeId(item.purge_after) }}</div>
              </td>
              <td style="text-align: right; white-space: nowrap;">
                <div class="arc-actions">
                  <button type="button" class="ubp-act-btn is-prev" @click="openPreviewFor(item.id)">📊 Preview</button>
                  <button
                    type="button"
                    class="ubp-act-btn is-restore"
                    :disabled="restoringId === item.id"
                    @click="restoreFromTrash(item)"
                  >
                    {{ restoringId === item.id ? '...' : '♻ Pulihkan' }}
                  </button>
                  <button
                    type="button"
                    class="ubp-act-btn is-del"
                    :disabled="forceDeletingId === item.id"
                    @click="promptForceDelete(item)"
                  >
                    🗑 Hapus Permanen
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <ActionDialogModal
      :open="deleteDialog.open"
      mode="confirm"
      variant="danger"
      :title="confirmModalProps.title"
      :message="confirmModalProps.message"
      :details="confirmModalProps.details"
      :confirm-text="confirmModalProps.confirmText"
      cancel-text="Batal"
      :loading="deleteDialog.loading"
      @confirm="confirmDelete"
      @cancel="deleteDialog.open = false"
    />
  </div>
</template>

<style scoped>
.ubp-wrap {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.ubp-subnav-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
}
.ubp-subnav-tabs {
  display: inline-flex;
  flex-wrap: wrap;
  gap: 4px;
  padding: 4px;
  border-radius: 11px;
  background: #f1f5f9;
  border: 1px solid #e2e8f0;
}
.ubp-subtab-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 7px 12px;
  border-radius: 8px;
  border: none;
  background: transparent;
  color: #475569;
  font-size: 0.77rem;
  font-weight: 700;
  cursor: pointer;
  transition: background-color 0.14s ease, color 0.14s ease;
}
.ubp-subtab-btn:hover:not(.active) {
  color: #0f172a;
  background: rgba(255, 255, 255, 0.55);
}
.ubp-subtab-btn.active {
  background: #ffffff;
  color: #1d4ed8;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.12);
}
.ubp-pill {
  font-size: 0.67rem;
  font-weight: 800;
  padding: 1px 7px;
  border-radius: 999px;
  background: #e2e8f0;
  color: #334155;
}
.ubp-pill.is-ok {
  background: #dbeafe;
  color: #1e40af;
}
.ubp-pill.is-warn {
  background: #fee2e2;
  color: #b91c1c;
}

.ubp-trash-banner {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  padding: 9px 12px;
  border-radius: 10px;
  background: #fef2f2;
  border: 1px solid #fecaca;
  color: #991b1b;
  font-size: 0.78rem;
}

.ret-badge {
  display: inline-block;
  margin-top: 3px;
  padding: 2px 7px;
  border-radius: 999px;
  font-size: 0.67rem;
  font-weight: 800;
  background: #eff6ff;
  color: #1e40af;
  border: 1px solid #bfdbfe;
}
.ret-badge.is-soon {
  background: #fef3c7;
  color: #92400e;
  border-color: #fcd34d;
}
.ret-badge.is-danger {
  background: #fee2e2;
  color: #b91c1c;
  border-color: #fecaca;
}

.ubp-btn-danger-outline {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  height: 34px;
  padding: 0 12px;
  margin: 0;
  border-radius: 8px;
  border: 1px solid #fecaca;
  background: #fef2f2;
  color: #b91c1c;
  font-size: 0.76rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
  transition: background-color 0.14s ease, border-color 0.14s ease;
}
.ubp-btn-danger-outline:hover {
  background: #fee2e2;
  border-color: #fca5a5;
}

.ubp-act-btn.is-restore {
  color: #047857;
  border-color: #a7f3d0;
  background: #ecfdf5;
}

.ubp-alert {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 9px 13px;
  border-radius: 10px;
  font-size: 0.79rem;
  font-weight: 700;
}
.ubp-alert.is-ok { background: #ecfdf5; border: 1px solid #a7f3d0; color: #047857; }
.ubp-alert.is-err { background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; }
.ubp-alert-x {
  background: transparent;
  border: none;
  padding: 0 4px;
  margin: 0;
  font-size: 1.1rem;
  line-height: 1;
  cursor: pointer;
  color: inherit;
}

.ubp-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 14px;
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.ubp-card-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  flex-wrap: wrap;
  gap: 10px;
}
.ubp-title {
  margin: 0;
  font-size: 0.98rem;
  font-weight: 800;
  color: #0f172a;
}
.ubp-sub {
  margin: 3px 0 0;
  font-size: 0.76rem;
  color: #64748b;
  max-width: 760px;
}
.ubp-head-controls {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}

.ubp-form-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px 12px;
}
.ubp-span-2 {
  grid-column: 1 / -1;
}
.ubp-field {
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.ubp-label {
  font-size: 0.71rem;
  font-weight: 800;
  color: #334155;
  letter-spacing: 0.02em;
  margin-bottom: 0;
}
.ubp-hint {
  font-weight: 600;
  color: #64748b;
}
.ubp-input,
.ubp-select,
.ubp-search,
.ubp-search-sm {
  height: 34px;
  margin: 0;
  padding: 0 10px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  font-size: 0.78rem;
  color: #0f172a;
  background: #ffffff;
}
.ubp-input { width: 100%; }
.ubp-select { width: auto; min-width: 135px; max-width: 240px; text-overflow: ellipsis; }
.ubp-select.is-channel-sel { min-width: 165px; max-width: 235px; }
.ubp-select.is-shift-sel { min-width: 118px; max-width: 150px; }
.ubp-search { width: auto; min-width: 210px; flex: 1 1 240px; max-width: 340px; }
.ubp-search-sm { width: auto; min-width: 200px; }
.ubp-archive-sel { width: auto; min-width: 230px; max-width: 330px; font-weight: 700; text-overflow: ellipsis; }

.ubp-dropzone {
  position: relative;
  border: 2px dashed #93c5fd;
  border-radius: 11px;
  background: #f8fafc;
  padding: 13px 14px;
  text-align: center;
  transition: border-color 0.15s ease, background-color 0.15s ease;
}
.ubp-dropzone:hover {
  border-color: #3b82f6;
  background: #f0f9ff;
}
.ubp-file-input {
  position: absolute;
  inset: 0;
  opacity: 0;
  cursor: pointer;
}
.ubp-file-placeholder {
  font-size: 0.8rem;
  font-weight: 600;
  color: #475569;
}
.ubp-file-chosen {
  position: relative;
  z-index: 2;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-wrap: wrap;
  gap: 8px;
}
.ubp-ext-badge {
  display: inline-block;
  padding: 2px 7px;
  border-radius: 6px;
  background: #dbeafe;
  color: #1e40af;
  font-size: 0.68rem;
  font-weight: 800;
}
.ubp-file-name {
  font-size: 0.82rem;
  font-weight: 800;
  color: #0f172a;
}
.ubp-file-size {
  font-size: 0.74rem;
  color: #64748b;
}
.ubp-btn-clear {
  padding: 4px 10px;
  border-radius: 6px;
  border: 1px solid #fecaca;
  background: #fef2f2;
  color: #b91c1c;
  font-size: 0.72rem;
  font-weight: 700;
  cursor: pointer;
}

.ubp-loading-box,
.ubp-empty-box {
  padding: 22px;
  text-align: center;
  border-radius: 10px;
  border: 1px dashed #cbd5e1;
  background: #f8fafc;
  color: #64748b;
  font-size: 0.8rem;
}

.ubp-preview-wrap {
  border: 1px solid #cbd5e1;
  border-radius: 12px;
  padding: 14px;
  background: #f8fafc;
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.ubp-preview-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.ubp-badges {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.ubp-det-pill {
  font-size: 0.72rem;
  font-weight: 700;
  padding: 4px 10px;
  border-radius: 999px;
  background: #ffffff;
  border: 1px solid #cbd5e1;
  color: #334155;
}
.ubp-det-pill.is-ok {
  background: #ecfdf5;
  border-color: #a7f3d0;
  color: #047857;
}
.ubp-mode-switch {
  display: inline-flex;
  gap: 4px;
  background: #e2e8f0;
  padding: 3px;
  border-radius: 8px;
}
.ubp-mode-btn {
  padding: 5px 10px;
  border: none;
  border-radius: 6px;
  background: transparent;
  font-size: 0.74rem;
  font-weight: 700;
  color: #475569;
  cursor: pointer;
}
.ubp-mode-btn.active {
  background: #ffffff;
  color: #1d4ed8;
}

.ubp-kpi-row {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(135px, 1fr));
  gap: 8px;
}
.ubp-kpi {
  padding: 9px 12px;
  border-radius: 10px;
  border: 1px solid #e2e8f0;
  background: #ffffff;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
  cursor: pointer;
  text-align: left;
  transition: all 0.15s ease;
}
.ubp-kpi span { font-size: 0.72rem; font-weight: 700; color: #475569; }
.ubp-kpi strong { font-size: 1.08rem; font-weight: 800; color: #0f172a; line-height: 1; }
.ubp-kpi.is-blue { border-left: 3px solid #2563eb; }
.ubp-kpi.is-green { border-left: 3px solid #059669; }
.ubp-kpi.is-amber { border-left: 3px solid #d97706; }
.ubp-kpi.is-purple { border-left: 3px solid #7c3aed; }
.ubp-kpi.is-slate { border-left: 3px solid #475569; }
.ubp-kpi.active {
  border-color: #2563eb;
  border-left-width: 4px;
  box-shadow: 0 0 0 1px #2563eb, 0 2px 6px rgba(37, 99, 235, 0.12);
  background: #eff6ff;
}

.ubp-filter-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}
.ubp-count-lbl {
  margin-left: auto;
  font-size: 0.74rem;
  color: #64748b;
}

.ubp-table-scroll {
  max-height: 540px;
  overflow: auto;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  background: #ffffff;
}
.ubp-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.76rem;
}
.ubp-table th,
.ubp-table td {
  padding: 8px 10px;
  border-bottom: 1px solid #e2e8f0;
  text-align: center;
  vertical-align: middle;
}
.ubp-table thead th {
  position: sticky;
  top: 0;
  z-index: 2;
  background: #0f766e;
  color: #ffffff;
  font-weight: 800;
  white-space: nowrap;
}
.ubp-table td.td-left { text-align: left; }
.ubp-table tr.is-swap-row { background: #fffbeb; }
.ubp-table tr.is-off-row { background: #f8fafc; }
.ubp-empty-row { padding: 20px; text-align: center; color: #64748b; }

.nm-main { font-weight: 800; color: #0f172a; }
.nm-sub { font-size: 0.69rem; color: #64748b; margin-top: 2px; }
.nm-nowrap { white-space: nowrap; }
.td-date-col { white-space: nowrap; width: 1%; }
.td-meta-col { white-space: nowrap; }
.td-ch { max-width: 210px; font-size: 0.72rem; color: #334155; }
.td-dash { color: #94a3b8; }

.sh-cell-wrap {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  white-space: nowrap;
}
.sh-old {
  font-size: 0.7rem;
  font-weight: 700;
  color: #b45309;
  white-space: nowrap;
}
.sh-final-diff {
  margin-top: 3px;
  font-size: 0.65rem;
  font-weight: 700;
  color: #1d4ed8;
  white-space: nowrap;
}
.cub-badge {
  display: inline-block;
  padding: 2px 7px;
  border-radius: 6px;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  color: #1e3a8a;
  font-weight: 800;
  font-size: 0.71rem;
}
.brk-time { font-weight: 800; color: #0f172a; white-space: nowrap; }
.brk-dur { font-size: 0.68rem; color: #64748b; }
.act-brk-box { font-size: 0.71rem; color: #334155; }

.tag-stack {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}
.mon-tag {
  display: inline-block;
  padding: 2px 7px;
  border-radius: 999px;
  font-size: 0.68rem;
  font-weight: 800;
}
.mon-tag.is-shift { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
.mon-tag.is-break { background: #ede9fe; color: #5b21b6; border: 1px solid #c4b5fd; }

.st-pill {
  display: inline-block;
  padding: 2px 7px;
  border-radius: 999px;
  font-size: 0.68rem;
  font-weight: 800;
}
.st-pill.is-duty { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
.st-pill.is-cuti { background: #f3e8ff; color: #6b21a8; border: 1px solid #d8b4fe; }
.st-pill.is-ctsk { background: #ecfccb; color: #3f6212; border: 1px solid #bef264; }
.st-pill.is-ctd { background: #ffe4e6; color: #be123c; border: 1px solid #fda4af; }
.st-pill.is-resign { background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; }
.st-pill.is-absent { background: #fee2e2; color: #b91c1c; border: 1px solid #fecaca; }
.st-pill.is-off { background: #e2e8f0; color: #334155; }
.ket-note { margin-top: 3px; font-size: 0.69rem; color: #475569; }

.ubp-actions-end {
  display: flex;
  justify-content: flex-end;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.ubp-btn-primary {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  height: 36px;
  padding: 0 16px;
  border-radius: 8px;
  border: none;
  background: #2563eb;
  color: #ffffff;
  font-size: 0.8rem;
  font-weight: 800;
  cursor: pointer;
  transition: background-color 0.14s ease;
}
.ubp-btn-primary:hover:not(:disabled) {
  background: #1d4ed8;
}
.ubp-btn-primary:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}
.ubp-btn-outline {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  height: 34px;
  padding: 0 12px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #0f172a;
  font-size: 0.76rem;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
  transition: background-color 0.14s ease, border-color 0.14s ease;
}
.ubp-btn-outline:hover:not(:disabled) {
  background: #f8fafc;
  border-color: #94a3b8;
}
.ubp-btn-outline:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.arc-date-pill {
  display: inline-block;
  padding: 3px 9px;
  border-radius: 999px;
  background: #eff6ff;
  color: #1d4ed8;
  font-weight: 800;
  font-size: 0.73rem;
}
.arc-title { font-weight: 800; color: #0f172a; }
.arc-file-meta {
  display: flex;
  align-items: center;
  flex-wrap: nowrap;
  gap: 6px;
  margin-top: 3px;
  font-size: 0.72rem;
  color: #475569;
}
.arc-fname {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  max-width: 260px;
}
.arc-fsize {
  white-space: nowrap;
  color: #64748b;
}
.arc-counts {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 4px;
  max-width: 210px;
  margin: 0 auto;
}
.arc-counts > * { white-space: nowrap; }
.arc-actions {
  display: inline-flex;
  flex-wrap: nowrap;
  justify-content: flex-end;
  align-items: center;
  gap: 4px;
  white-space: nowrap;
}
.ubp-act-btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  height: 29px;
  padding: 0 9px;
  margin: 0;
  border-radius: 7px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  font-size: 0.71rem;
  font-weight: 700;
  white-space: nowrap;
  cursor: pointer;
  transition: filter 0.12s ease, background-color 0.12s ease;
}
.ubp-act-btn:hover:not(:disabled) {
  filter: brightness(0.96);
}
.ubp-act-btn:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}
.ubp-act-btn.is-mon { color: #0f766e; border-color: #99f6e4; background: #f0fdfa; }
.ubp-act-btn.is-prev { color: #1d4ed8; border-color: #bfdbfe; background: #eff6ff; }
.ubp-act-btn.is-dl { color: #334155; }
.ubp-act-btn.is-del { color: #b91c1c; border-color: #fecaca; background: #fef2f2; }

.fs-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 28px;
  padding: 2px 7px;
  border-radius: 6px;
  font-size: 0.71rem;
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

@media (max-width: 768px) {
  .ubp-card {
    padding: 12px 13px;
  }
  .ubp-form-grid {
    grid-template-columns: 1fr;
  }
  .ubp-head-controls,
  .ubp-archive-sel,
  .ubp-select,
  .ubp-select.is-channel-sel,
  .ubp-select.is-shift-sel,
  .ubp-search,
  .ubp-search-sm {
    width: 100%;
    max-width: none;
    min-width: 0;
  }
  .arc-actions {
    flex-wrap: wrap;
  }
  .ubp-count-lbl {
    margin-left: 0;
  }
  .ubp-actions-end {
    justify-content: stretch;
  }
  .ubp-actions-end button {
    flex: 1;
  }
}
</style>
