<script setup>
import OperationalTemplatesSection from '../components/OperationalTemplatesSection.vue';
</script>

<template>
  <section class="grid templates-page-grid">
    <div class="page-title-wrap" style="grid-column: 1 / -1;">
      <h2 class="page-title">Template Operasional</h2>
      <p class="page-desc">
        Kelola dan gunakan template respons, eskalasi tiket, dan dokumen operasional.
      </p>
    </div>

    <OperationalTemplatesSection />
  </section>
</template>

<style scoped>
.templates-page-grid {
  width: 100%;
  max-width: 100%;
  min-width: 0;
  grid-template-columns: minmax(0, 1fr);
  box-sizing: border-box;
}

.page-title-wrap {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.page-title {
  margin: 0;
  font-size: 1.4rem;
  font-weight: 800;
  color: #0f172a;
}

.page-desc {
  margin: 0;
  color: var(--muted, #64748b);
  font-size: 0.88rem;
}

@media (max-width: 768px) {
  .templates-page-grid {
    gap: 12px !important;
    overflow-x: hidden !important;
  }
  .page-title-wrap {
    margin-bottom: 2px !important;
  }
  .page-title {
    font-size: 1.25rem !important;
  }
  .page-desc {
    font-size: 0.8rem !important;
  }
}
</style>
