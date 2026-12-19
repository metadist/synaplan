<template>
  <div
    v-if="loading"
    class="flex justify-center"
    :class="bare ? 'p-8' : 'surface-card rounded-2xl p-12'"
    role="status"
    :data-testid="`${testId}-loading`"
  >
    <ArrowPathIcon class="w-8 h-8 animate-spin txt-secondary" aria-hidden="true" />
    <span class="sr-only">{{ $t('common.loading') }}</span>
  </div>
  <div
    v-else-if="error"
    class="flex flex-col items-center gap-3 text-center"
    :class="bare ? 'p-4' : 'surface-card rounded-2xl p-8'"
    role="alert"
    :data-testid="`${testId}-error`"
  >
    <p class="text-sm text-red-600 dark:text-red-400">{{ error }}</p>
    <button
      type="button"
      class="btn-secondary px-4 py-2.5 text-sm font-medium"
      :data-testid="`btn-${testId}-retry`"
      @click="emit('retry')"
    >
      {{ $t('common.retry') }}
    </button>
  </div>
  <slot v-else />
</template>

<script setup lang="ts">
import { ArrowPathIcon } from '@heroicons/vue/24/outline'

/**
 * The loading and error states the three partner pages share: a spinner while
 * the list loads, the reason and a retry when it failed, the content otherwise.
 */
defineProps<{
  loading: boolean
  /** The translated reason; empty when the load worked. */
  error: string
  /** Prefix of the test ids: `<testId>-loading`, `<testId>-error`. */
  testId: string
  /** Inside a card that has its own surface. */
  bare?: boolean
}>()

const emit = defineEmits<{ retry: [] }>()
</script>
