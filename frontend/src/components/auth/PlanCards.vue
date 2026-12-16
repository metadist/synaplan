<template>
  <div role="radiogroup" :aria-label="label" class="flex flex-col gap-2" data-testid="plan-cards">
    <button
      v-for="plan in plans"
      :key="plan.id"
      type="button"
      role="radio"
      :aria-checked="modelValue === plan.id"
      class="w-full text-left rounded-xl px-3.5 py-3 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"
      :class="
        modelValue === plan.id
          ? 'bg-[var(--brand-alpha-light)] ring-2 ring-[var(--brand)]'
          : 'surface-card ring-1 ring-[var(--divider)] hover:bg-[var(--brand-alpha-light)]'
      "
      :data-testid="`plan-${plan.id}`"
      @click="emit('update:modelValue', plan.id)"
    >
      <span class="flex items-baseline justify-between gap-3">
        <span class="min-w-0 truncate text-sm font-semibold txt-primary">{{ plan.name }}</span>
        <span class="shrink-0 text-sm txt-primary" data-testid="plan-price">{{ plan.price }}</span>
      </span>
      <span
        v-for="line in plan.lines"
        :key="line"
        class="mt-1 flex items-start gap-1.5 text-xs leading-relaxed txt-secondary"
        data-testid="plan-line"
      >
        <CheckIcon class="mt-0.5 h-3.5 w-3.5 shrink-0 text-[var(--brand)]" aria-hidden="true" />
        <span>{{ line }}</span>
      </span>
    </button>
  </div>
</template>

<script setup lang="ts">
/**
 * The plans a person can pick where an account starts: the start page of
 * pay first and the plan step of the register page. Each card says what
 * the plan includes, so the plans differ by more than their price.
 */
import { CheckIcon } from '@heroicons/vue/24/outline'
import type { PlanCard } from '@/composables/usePlanCards'

defineProps<{
  plans: PlanCard[]
  modelValue: string | null
  label: string
}>()

const emit = defineEmits<{
  'update:modelValue': [id: string]
}>()
</script>
