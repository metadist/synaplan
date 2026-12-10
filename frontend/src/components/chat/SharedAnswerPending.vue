<template>
  <div
    class="flex gap-0 md:gap-4 flex-row-reverse"
    role="status"
    aria-live="polite"
    data-testid="shared-answer-pending"
  >
    <div class="hidden md:block flex-shrink-0 w-10" aria-hidden="true"></div>
    <div
      class="flex-1 max-w-2xl p-4 rounded-lg bg-[var(--brand)]/10 border border-[var(--brand)]/20 flex items-center gap-3"
    >
      <div
        class="animate-spin rounded-full h-5 w-5 border-b-2 border-[var(--brand)] flex-shrink-0"
        aria-hidden="true"
      ></div>
      <p class="text-sm txt-primary">{{ $t('shared.answering', { brand }) }}</p>
    </div>
  </div>
</template>

<script setup lang="ts">
/** Stands in for an answer of a shared chat that is still being written. */
defineProps<{ brand: string }>()
</script>
