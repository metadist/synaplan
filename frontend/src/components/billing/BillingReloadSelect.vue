<template>
  <label class="block min-w-0">
    <span class="block text-sm font-medium txt-primary">{{ label }}</span>
    <select
      :value="modelValue ?? ''"
      :disabled="disabled"
      :aria-invalid="invalid"
      :aria-describedby="invalid ? describedBy : undefined"
      class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:ring-2 focus:ring-[var(--brand)] focus:outline-none disabled:opacity-50 disabled:cursor-not-allowed"
      :data-testid="testId"
      @change="onChange"
    >
      <option v-if="modelValue === null" value="" disabled>{{ placeholder }}</option>
      <option v-for="option in options" :key="option.value" :value="option.value">
        {{ option.label }}
      </option>
    </select>
  </label>
</template>

<script setup lang="ts">
/**
 * One number of the reload settings as a labelled dropdown: the amount, the
 * budget left at which a reload starts, or how many reloads a billing month
 * may have. A dropdown offers only values the server accepts, so the person
 * cannot type one that is refused.
 */
defineProps<{
  label: string
  /** The chosen number; null while none is chosen. */
  modelValue: number | null
  options: { value: number; label: string }[]
  /** Shown while no number is chosen. */
  placeholder?: string
  disabled?: boolean
  /** A number is needed here and none is chosen. */
  invalid?: boolean
  /** The id of the text that says what is missing. */
  describedBy?: string
  testId: string
}>()

const emit = defineEmits<{ 'update:modelValue': [value: number] }>()

function onChange(event: Event): void {
  emit('update:modelValue', Number((event.target as HTMLSelectElement).value))
}
</script>
