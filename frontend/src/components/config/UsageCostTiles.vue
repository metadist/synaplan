<template>
  <div
    class="grid grid-cols-1 gap-4"
    :class="onSeat ? 'sm:grid-cols-2' : 'sm:grid-cols-3'"
    data-testid="section-cost-summary"
  >
    <div
      v-for="tile in tiles"
      :key="tile.key"
      class="surface-card p-4 text-center"
      :data-testid="`tile-cost-${tile.key}`"
    >
      <p class="text-xs txt-secondary mb-1">{{ $t(tile.label) }}</p>
      <p class="text-xl font-bold txt-primary">{{ tile.amount }}</p>
    </div>
  </div>
</template>

<script setup lang="ts">
/**
 * What the usage cost today, this week and this month.
 *
 * An account on a seat pays its usage from a budget in euros, so it reads
 * the amounts that budget is charged: the provider cost plus what the
 * operator adds, in euros. Its month is the billing month, which the budget
 * card above already shows, so the calendar month is left out here: two
 * "this month" amounts that differ would only raise a question. Every other
 * account reads the provider cost as before.
 */
import { computed } from 'vue'
import type { UsageStats } from '@/api/usageApi'
import { formatUsageEuros } from '@/utils/formatPrice'

const props = withDefaults(
  defineProps<{
    summary: UsageStats['cost_summary']
    /** What the operator adds to the provider cost, in percent. Given for an account on a seat only. */
    markupPercent?: number | null
  }>(),
  { markupPercent: null }
)

const onSeat = computed(() => props.markupPercent !== null)

const shown = (cost: number): string =>
  props.markupPercent === null
    ? `$${cost.toFixed(4)}`
    : formatUsageEuros(cost * (1 + props.markupPercent / 100))

const tiles = computed(() => {
  const all = [
    { key: 'today', label: 'config.usage.costSummary.today', amount: shown(props.summary.today) },
    {
      key: 'week',
      label: 'config.usage.costSummary.thisWeek',
      amount: shown(props.summary.this_week),
    },
    {
      key: 'month',
      label: 'config.usage.costSummary.thisMonth',
      amount: shown(props.summary.this_month),
    },
  ]
  return onSeat.value ? all.filter((tile) => tile.key !== 'month') : all
})
</script>
