<template>
  <div
    class="mt-3 pt-3 border-t border-light-border/30 dark:border-dark-border/20"
    data-testid="section-answer-cut-off"
  >
    <p class="text-sm txt-muted mb-2" role="status">
      {{ $t('message.truncated') }}
    </p>
    <button
      v-if="continuable"
      type="button"
      class="btn-primary inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium"
      data-testid="btn-continue-response"
      @click="emit('continue')"
    >
      <Icon icon="heroicons:arrow-down" class="w-4 h-4" aria-hidden="true" />
      {{ $t('message.continueButton') }}
    </button>
  </div>
</template>

<script setup lang="ts">
import { Icon } from '@iconify/vue'

/**
 * The line under an answer that stopped at the model's output limit. The
 * button goes where nothing can be continued: an incognito answer has no
 * stored row, and the server continues a stored answer only.
 */
defineProps<{
  continuable: boolean
}>()

const emit = defineEmits<{
  continue: []
}>()
</script>
