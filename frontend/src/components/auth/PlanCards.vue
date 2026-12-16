<template>
  <div
    ref="group"
    role="radiogroup"
    :aria-label="label"
    class="flex flex-col gap-2"
    data-testid="plan-cards"
  >
    <button
      v-for="(plan, index) in plans"
      :key="plan.id"
      type="button"
      role="radio"
      :aria-checked="modelValue === plan.id"
      :tabindex="plan.id === tabStop ? 0 : -1"
      class="w-full text-left rounded-xl px-3.5 py-3 transition-colors outline-none focus-visible:outline-solid focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[var(--brand)]"
      :class="
        modelValue === plan.id
          ? 'bg-[var(--brand-alpha-light)] ring-2 ring-[var(--brand)]'
          : 'surface-card ring-1 ring-[var(--divider)] hover:bg-[var(--brand-alpha-light)]'
      "
      :data-testid="`plan-${plan.id}`"
      @click="emit('update:modelValue', plan.id)"
      @keydown="onKeydown($event, index)"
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
 *
 * The cards work as one radio group: Tab reaches the picked card, or the
 * first one while none is picked, and the arrow keys, Home and End move
 * the choice from card to card. Focus is an outline outside the card, the
 * choice a ring inside it, so a focused card never looks picked.
 */
import { computed, ref } from 'vue'
import { CheckIcon } from '@heroicons/vue/24/outline'
import type { PlanCard } from '@/composables/usePlanCards'

const props = defineProps<{
  plans: PlanCard[]
  modelValue: string | null
  label: string
}>()

const emit = defineEmits<{
  'update:modelValue': [id: string]
}>()

const group = ref<HTMLElement | null>(null)

/** The one card Tab stops at. */
const tabStop = computed(() =>
  props.plans.some((plan) => plan.id === props.modelValue) ? props.modelValue : props.plans[0]?.id
)

const STEP_FOR_KEY = new Map<string, number>([
  ['ArrowDown', 1],
  ['ArrowRight', 1],
  ['ArrowUp', -1],
  ['ArrowLeft', -1],
])

function onKeydown(event: KeyboardEvent, index: number): void {
  const count = props.plans.length
  const step = STEP_FOR_KEY.get(event.key)
  let next: number
  if (event.key === 'Home') next = 0
  else if (event.key === 'End') next = count - 1
  else if (step !== undefined) next = (index + step + count) % count
  else return
  const plan = props.plans[next]
  if (!plan) return
  event.preventDefault()
  emit('update:modelValue', plan.id)
  group.value?.querySelectorAll<HTMLElement>('[role="radio"]')[next]?.focus()
}
</script>
