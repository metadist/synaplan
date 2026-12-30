<template>
  <div class="@container" :data-testid="`${name}-choice`">
    <p class="text-sm font-medium txt-primary mb-1">{{ label }}</p>
    <div
      class="grid grid-cols-1 @md:grid-cols-2 gap-2"
      role="radiogroup"
      :aria-label="label"
      @keydown="onKey"
    >
      <button
        v-for="option in options"
        :key="option.key"
        type="button"
        role="radio"
        :aria-checked="modelValue === option.key"
        :tabindex="modelValue === option.key ? 0 : -1"
        class="text-left rounded-xl px-3 py-3 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"
        :class="
          modelValue === option.key
            ? 'bg-[var(--brand-alpha-light)] ring-2 ring-[var(--brand)]'
            : 'surface-card hover:bg-[var(--brand-alpha-light)]'
        "
        :data-testid="`btn-${name}-${option.key}`"
        @click="emit('update:modelValue', option.key)"
      >
        <span class="flex items-start gap-3">
          <span
            class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-[var(--brand-alpha-light)]"
          >
            <Icon :icon="option.icon" class="w-4 h-4 text-[var(--brand)]" aria-hidden="true" />
          </span>
          <span class="min-w-0 flex-1">
            <span class="text-sm font-medium txt-primary">{{ option.name }}</span>
            <span class="block text-xs txt-secondary mt-0.5 leading-relaxed">
              {{ option.summary }}
            </span>
          </span>
        </span>
      </button>
    </div>
  </div>
</template>

<script setup lang="ts" generic="Key extends string">
import { Icon } from '@iconify/vue'

/** One of a few ways, each with a line that says what it means. */
const props = defineProps<{
  /** Names the test ids: `<name>-choice` and `btn-<name>-<key>`. */
  name: string
  label: string
  options: { key: Key; icon: string; name: string; summary: string }[]
  modelValue: Key
}>()

const emit = defineEmits<{
  'update:modelValue': [value: Key]
}>()

const STEPS: Record<string, number> = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 }

/** As in every group of radio buttons: Tab reaches the chosen one, the arrows choose. */
function onKey(event: KeyboardEvent): void {
  const step = STEPS[event.key]
  if (!step) return
  event.preventDefault()
  const chosen = props.options.findIndex((option) => option.key === props.modelValue)
  const next = (chosen + step + props.options.length) % props.options.length
  emit('update:modelValue', props.options[next].key)
  const cards = (event.currentTarget as HTMLElement).querySelectorAll<HTMLElement>('[role="radio"]')
  cards[next]?.focus()
}
</script>
