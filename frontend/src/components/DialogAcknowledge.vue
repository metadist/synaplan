<script setup lang="ts">
/**
 * The part of a confirm dialog that holds the confirm button back: a notice
 * of what the change risks, and a box to tick before it can go ahead.
 */
defineProps<{
  label: string
  notice?: string
}>()

const acknowledged = defineModel<boolean>({ default: false })
</script>

<template>
  <div class="space-y-3" data-testid="dialog-acknowledge">
    <div v-if="notice" class="alert-warning text-sm" data-testid="dialog-notice">
      <p class="alert-warning-text">{{ notice }}</p>
    </div>
    <label class="flex items-start gap-2 cursor-pointer select-none text-sm txt-primary">
      <input
        v-model="acknowledged"
        type="checkbox"
        class="mt-0.5 w-4 h-4 shrink-0 rounded text-brand focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
        data-testid="checkbox-dialog-acknowledge"
      />
      <span>{{ label }}</span>
    </label>
  </div>
</template>
