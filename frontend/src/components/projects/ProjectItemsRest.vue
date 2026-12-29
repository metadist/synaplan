<template>
  <p
    v-if="board.rest.value === 'loading'"
    class="text-sm txt-secondary"
    role="status"
    data-testid="text-project-items-rest"
  >
    {{ $t('projects.items.restLoading') }}
  </p>
  <div v-else-if="board.rest.value === 'failed'" class="flex flex-col items-start gap-3">
    <p class="text-sm text-red-600 dark:text-red-400" role="alert">
      {{ $t('projects.items.restFailed') }}
    </p>
    <button
      type="button"
      class="btn-secondary px-4 py-2.5 text-sm font-medium"
      data-testid="btn-project-items-rest-retry"
      @click="board.load()"
    >
      {{ $t('projects.items.retry') }}
    </button>
  </div>
</template>

<script setup lang="ts">
import type { ProjectItems } from '@/composables/useProjectItems'

/**
 * Stands where a list goes on that is not all there: what is over or done
 * is still on its way, or could not be read. Nothing once it is there.
 */
defineProps<{ board: Pick<ProjectItems, 'rest' | 'load'> }>()
</script>
