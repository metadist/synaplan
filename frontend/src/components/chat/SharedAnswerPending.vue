<template>
  <div
    class="flex gap-0 md:gap-4 flex-row-reverse"
    role="status"
    aria-live="polite"
    data-testid="shared-answer-pending"
  >
    <div class="hidden md:block flex-shrink-0 w-10" aria-hidden="true"></div>
    <div
      class="flex-1 max-w-2xl p-4 rounded-lg bg-[var(--brand)]/10 border border-[var(--brand)]/20 flex flex-wrap items-center gap-3"
    >
      <template v-if="stalled">
        <p class="text-sm txt-primary flex-1 min-w-0">{{ $t('shared.answerStalled') }}</p>
        <button
          type="button"
          class="btn-secondary inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium"
          data-testid="btn-shared-answer-check-again"
          @click="$emit('checkAgain')"
        >
          <ArrowPathIcon class="w-5 h-5" aria-hidden="true" />
          {{ $t('shared.checkAgain') }}
        </button>
      </template>
      <template v-else>
        <div
          class="animate-spin rounded-full h-5 w-5 border-b-2 border-[var(--brand)] flex-shrink-0"
          aria-hidden="true"
        ></div>
        <p class="text-sm txt-primary">{{ $t('shared.answering', { brand }) }}</p>
      </template>
    </div>
  </div>
</template>

<script setup lang="ts">
/** Stands in for an answer of a shared chat that is still being written. */
import { ArrowPathIcon } from '@heroicons/vue/24/outline'

defineProps<{ brand: string; stalled: boolean }>()

defineEmits<{ checkAgain: [] }>()
</script>
