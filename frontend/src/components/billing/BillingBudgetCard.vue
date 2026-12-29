<template>
  <!-- Its own container: the tiles go side by side by the card's width, on any page. -->
  <section
    class="@container surface-card rounded-lg p-6"
    data-testid="section-billing-budget"
    aria-labelledby="billing-budget-title"
  >
    <div class="flex flex-wrap items-start justify-between gap-3">
      <component
        :is="headingTag"
        id="billing-budget-title"
        class="type-section txt-primary flex items-center gap-2"
      >
        <BanknotesIcon class="w-5 h-5" aria-hidden="true" />
        {{ $t('billing.budget.title') }}
      </component>
      <LevelBadge v-if="level" :level="level" />
    </div>

    <p class="mt-4 text-3xl font-bold txt-primary" data-testid="text-budget-left">
      {{ $t('billing.budget.left', { amount: euros(budget.remaining) }) }}
    </p>
    <p class="mt-1 text-sm txt-secondary">
      {{ $t('billing.budget.ofTotal', { total: euros(budget.budget) }) }}
    </p>

    <div
      class="mt-4 h-3 w-full overflow-hidden rounded-full surface-chip"
      role="progressbar"
      :aria-valuenow="Math.round(budget.percent)"
      aria-valuemin="0"
      aria-valuemax="100"
      :aria-label="$t('billing.budget.usedShare', { percent: Math.round(budget.percent) })"
    >
      <div
        class="h-3 rounded-full transition-all"
        :class="barClass"
        :style="{ width: Math.min(Math.max(budget.percent, 0), 100) + '%' }"
      />
    </div>

    <dl class="mt-5 grid grid-cols-1 gap-3 @min-[40rem]:grid-cols-3">
      <div class="surface-chip rounded-xl p-4" data-testid="tile-budget-included">
        <dt class="text-sm txt-secondary">{{ $t('billing.budget.included') }}</dt>
        <dd class="mt-1 text-lg font-semibold txt-primary">{{ euros(budget.included_budget) }}</dd>
        <dd class="mt-1 text-xs txt-secondary" data-testid="text-budget-included-hint">
          {{
            renews
              ? $t('billing.budget.includedHint', { date: renewsOn })
              : $t('billing.budget.includedHintEnds')
          }}
        </dd>
      </div>
      <div class="surface-chip rounded-xl p-4" data-testid="tile-budget-credit">
        <dt class="text-sm txt-secondary">{{ $t('billing.budget.credit') }}</dt>
        <dd class="mt-1 text-lg font-semibold txt-primary">
          {{ euros(budget.credit_balance) }}
        </dd>
        <dd class="mt-1 text-xs txt-secondary">{{ $t('billing.budget.creditHint') }}</dd>
      </div>
      <div class="surface-chip rounded-xl p-4" data-testid="tile-budget-used">
        <dt class="text-sm txt-secondary">{{ $t('billing.budget.used') }}</dt>
        <dd class="mt-1 text-lg font-semibold txt-primary">
          {{ formatUsageEuros(Number(budget.used_cost)) }}
        </dd>
        <dd class="mt-1 text-xs txt-secondary">{{ $t('billing.budget.usedHint') }}</dd>
      </div>
    </dl>

    <!-- A top-up is no reload credit: it counts in the billing month it was bought in. -->
    <p v-if="topup > 0" class="mt-3 text-sm txt-secondary" data-testid="text-budget-topup">
      {{ $t('billing.budget.topup', { amount: euros(topup) }) }}
    </p>

    <slot />
  </section>
</template>

<script setup lang="ts">
/**
 * What is left of the usage budget, in euros, and what it is made of: the
 * amount the plan includes every month, the reload credit, and what this
 * billing month used.
 *
 * The plan's amount is used first and is new every billing month. Reload
 * credit is used after it and stays until it is used up. The card says
 * both, because that is the difference between the two that people ask
 * about. A top-up of this month (what an account a partner pays for buys)
 * is part of the total and has its own line: it does not stay, so it is
 * not shown as credit. Shown on the billing page, with the reload button in
 * its slot, and on the usage page, with a link to the billing page.
 */
import { computed } from 'vue'
import { BanknotesIcon } from '@heroicons/vue/24/outline'
import LevelBadge from '@/components/LevelBadge.vue'
import { useDateFormat } from '@/composables/useDateFormat'
import type { BudgetStatus } from '@/services/api/subscriptionApi'
import { formatEuros, formatUsageEuros } from '@/utils/formatPrice'

const props = withDefaults(
  defineProps<{
    budget: BudgetStatus
    /** The account level, for the badge. Left out, the card shows none. */
    level?: string
    headingTag?: 'h2' | 'h3'
    /** False when the subscription ends with this billing month: no new amount is named. */
    renews?: boolean
  }>(),
  { level: undefined, headingTag: 'h2', renews: true }
)

const { formatDate } = useDateFormat()

const euros = (amount: string | number): string => formatEuros(Number(amount))

/** What a top-up added for this billing month. */
const topup = computed(() => Number(props.budget.topups))

/** The day the next billing month starts, and the plan's amount with it. */
const renewsOn = computed(() => formatDate(new Date((props.budget.period_end + 1) * 1000)))

const barClass = computed(() => {
  if (props.budget.percent >= 90) return 'bg-[var(--status-error)]'
  if (props.budget.percent >= 50) return 'bg-[var(--status-warning)]'
  return 'bg-[var(--status-success)]'
})
</script>
