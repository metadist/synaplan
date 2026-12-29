<template>
  <div v-if="failed" class="px-3 py-2" role="status" data-testid="state-sidebar-projects-failed">
    <p class="text-sm txt-primary">{{ $t('projects.listFailed') }}</p>
    <button
      type="button"
      class="projects-pending-retry btn-secondary mt-2 px-4 py-2.5 text-sm font-medium"
      :disabled="busy"
      data-testid="btn-sidebar-projects-retry"
      @click="emit('retry')"
    >
      {{ $t('common.retry') }}
    </button>
  </div>
  <div v-else class="space-y-0.5" role="status" data-testid="state-sidebar-projects-loading">
    <span class="sr-only">{{ $t('projects.listLoading') }}</span>
    <div v-for="row in rows" :key="row" class="projects-pending-row" aria-hidden="true">
      <span class="projects-pending-bar animate-pulse" />
    </div>
  </div>
</template>

<script setup lang="ts">
/**
 * The place of the project list before the list has answered: rows that hold
 * its height, so what stands underneath does not jump, or the sentence that
 * it could not be read, with a way to ask again. `busy` is that second try:
 * the sentence stays where it is until the answer is there.
 */
defineProps<{ rows: number; failed: boolean; busy?: boolean }>()
const emit = defineEmits<{ retry: [] }>()
</script>

<style scoped>
/* As tall as a row of ProjectsSidebarRows. */
.projects-pending-row {
  display: flex;
  align-items: center;
  height: 1.875rem;
  padding-inline: 0.375rem;
}

.projects-pending-bar {
  width: 60%;
  height: 0.625rem;
  border-radius: 0.25rem;
  background: color-mix(in srgb, var(--txt-secondary) 22%, transparent);
}

.projects-pending-row:nth-child(odd) .projects-pending-bar {
  width: 45%;
}

/* In the phone menu (same query as `.v2-phone-chrome`). */
@media (max-width: 767px), (max-height: 519px) {
  .projects-pending-row {
    height: 2.75rem;
    padding-inline: 0.75rem;
  }

  .projects-pending-retry {
    min-height: 2.75rem;
  }
}

@media (prefers-reduced-motion: reduce) {
  .projects-pending-bar {
    animation: none;
  }
}
</style>
