<script setup>
import { onMounted, ref } from 'vue';
import api from '../services/api';

/** @type {import('vue').Ref<any>} */
const summary = ref(null);
const loading = ref(false);

async function fetchSummary() {
  loading.value = true;
  try {
    const { data } = await api.get('/summary');
    summary.value = data;
  } catch (err) {
    console.error('Failed to fetch summary:', err);
  } finally {
    loading.value = false;
  }
}

onMounted(fetchSummary);
</script>

<template>
  <section class="grid grid-cols-2 summary-grid">
    <article class="card summary-card">
      <h2 class="page-title" style="margin-bottom: 12px;">Summary</h2>
      <p v-if="loading" style="color: var(--muted);">Memuat summary...</p>
      <div v-else-if="summary" class="summary-stat-list">
        <div class="summary-stat-item">
          <span class="stat-name">Total Tiket</span>
          <span class="stat-badge badge-total">{{ summary.total ?? 0 }}</span>
        </div>
        <div class="summary-stat-item">
          <span class="stat-name">Open</span>
          <span class="stat-badge badge-open">{{ summary.open ?? 0 }}</span>
        </div>
        <div class="summary-stat-item">
          <span class="stat-name">In Progress</span>
          <span class="stat-badge badge-progress">{{ summary.in_progress ?? 0 }}</span>
        </div>
        <div class="summary-stat-item">
          <span class="stat-name">Closed</span>
          <span class="stat-badge badge-closed">{{ summary.closed ?? 0 }}</span>
        </div>
      </div>
      <p v-else style="color: var(--muted);">Belum ada data summary.</p>
    </article>

    <article class="card summary-card">
      <h3 style="margin-bottom: 8px; font-size: 1.1rem; color: #0f172a;">Cache Note</h3>
      <p style="color: var(--muted); font-size: 0.9rem; line-height: 1.5;">
        Data summary dapat di-cache setiap 5 menit sesuai background planning jobs untuk performa optimal.
      </p>
    </article>
  </section>
</template>

<style scoped>
.summary-grid {
  gap: 18px;
}

.summary-card {
  padding: 24px;
}

.summary-stat-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.summary-stat-item {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 10px 14px;
  background: #f8fafc;
  border-radius: 10px;
  border: 1px solid #f1f5f9;
}

.stat-name {
  font-weight: 600;
  color: #334155;
  font-size: 0.92rem;
}

.stat-badge {
  padding: 3px 12px;
  border-radius: 999px;
  font-weight: 700;
  font-size: 0.85rem;
}

.badge-total { background: #eff6ff; color: #2563eb; }
.badge-open { background: #fef2f2; color: #dc2626; }
.badge-progress { background: #fffbeb; color: #d97706; }
.badge-closed { background: #ecfdf5; color: #059669; }

@media (max-width: 768px) {
  .summary-grid {
    grid-template-columns: 1fr !important;
    gap: 14px !important;
  }
  .summary-card {
    padding: 18px 16px !important;
    border-radius: 14px !important;
  }
}
</style>
