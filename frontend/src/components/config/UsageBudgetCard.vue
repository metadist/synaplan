<script setup lang="ts">
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { ArrowPathIcon } from '@heroicons/vue/24/outline'
import { useI18n } from 'vue-i18n'
import { useDateFormat } from '@/composables/useDateFormat'
import { useConfigStore } from '@/stores/config'
import { isNativeApp } from '@/services/api/nativeRuntime'
import { subscriptionApi, type BudgetStatus } from '@/services/api/subscriptionApi'
import BillingBudgetCard from '@/components/billing/BillingBudgetCard.vue'
import type { UsageStats } from '@/api/usageApi'

const props = withDefaults(
  defineProps<{
    budget: UsageStats['cost_budget']
    /** The budget of an account on a seat, in euros. Empty for every other account. */
    seatBudget?: BudgetStatus | null
    /** False when the seat's subscription ends with this billing month. */
    renews?: boolean
    /** Whether it is known which of the two this account is. The top-up waits for that. */
    settled?: boolean
    /** Whether the account can have the automatic reload, or has it: the link names it then. */
    autoOffered?: boolean
  }>(),
  { seatBudget: null, renews: true, settled: true, autoOffered: false }
)

const { t } = useI18n()
const { formatDate: formatDateStr } = useDateFormat()
const config = useConfigStore()
const topupLoading = ref(false)
const topupError = ref<string | null>(null)

const native = isNativeApp()

// A seat reloads its budget on the billing page and never sees the top-up,
// so the offer waits until the account is known not to be on a seat.
const showTopup = computed(
  () => !native && props.settled && config.billing.enabled && props.budget.budget > 0
)

const formatDate = (timestamp: number) => formatDateStr(new Date(timestamp * 1000))

const barClass = (percent: number) => {
  if (percent >= 90) return 'bg-[var(--status-error)]'
  if (percent >= 50) return 'bg-[var(--status-warning)]'
  return 'bg-[var(--status-success)]'
}

async function startTopup(): Promise<void> {
  if (topupLoading.value) return
  topupLoading.value = true
  topupError.value = null
  try {
    const session = await subscriptionApi.createTopupSession()
    if (session.url) {
      window.location.href = session.url
      return
    }
    topupError.value = t('limitReached.topup.error')
  } catch {
    topupError.value = t('limitReached.topup.error')
  } finally {
    topupLoading.value = false
  }
}
</script>

<template>
  <BillingBudgetCard v-if="seatBudget" :budget="seatBudget" :renews="renews" heading-tag="h3">
    <!-- The mobile app sells nothing: the budget shows there, the way to a reload does not. -->
    <RouterLink
      v-if="!native"
      to="/settings/billing"
      class="btn-secondary mt-5 inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium"
      data-testid="link-usage-manage-budget"
    >
      <ArrowPathIcon class="w-5 h-5" aria-hidden="true" />
      {{ t(autoOffered ? 'billing.budget.manage' : 'billing.budget.link') }}
    </RouterLink>
  </BillingBudgetCard>

  <div v-else class="surface-card p-6" data-testid="section-cost-budget">
    <h3 class="text-lg font-semibold txt-primary mb-4">
      {{ t('config.usage.costBudget.title') }}
    </h3>

    <div v-if="budget.budget > 0" class="space-y-3">
      <div class="flex items-center justify-between text-sm">
        <span class="txt-primary font-medium">
          {{ t('config.usage.costBudget.consumption') }}: {{ budget.percent.toFixed(1) }}%
        </span>
      </div>

      <div class="w-full bg-gray-200 dark:bg-gray-700 rounded-full h-4">
        <div
          class="h-4 rounded-full transition-all"
          :class="barClass(budget.percent)"
          :style="{ width: Math.min(Math.max(budget.percent, 2), 100) + '%' }"
        />
      </div>

      <div class="text-xs txt-secondary text-left">
        {{ formatDate(budget.period_start) }} - {{ formatDate(budget.period_end) }}
      </div>

      <div v-if="showTopup" class="pt-2 space-y-3">
        <p class="text-sm txt-secondary">
          {{ t('limitReached.topup.sentence', { amount: 100 }) }}
        </p>
        <button
          type="button"
          class="btn-primary px-4 py-2.5 text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed"
          :disabled="topupLoading"
          data-testid="btn-usage-topup"
          @click="startTopup"
        >
          {{ t('limitReached.topup.button', { amount: 100 }) }}
        </button>
        <p v-if="topupError" class="text-sm text-red-600 dark:text-red-400">{{ topupError }}</p>
      </div>
    </div>

    <div v-else class="space-y-3">
      <div class="flex items-center justify-between text-sm">
        <span class="txt-primary font-medium">
          {{ t('config.usage.costBudget.thisMonth') }}
        </span>
        <span class="txt-secondary"> ${{ budget.used.toFixed(4) }} </span>
      </div>

      <div class="w-full bg-gray-200 dark:bg-gray-700 rounded-full h-4">
        <div
          class="h-4 rounded-full flex items-center justify-center text-xs font-medium bg-[var(--status-success-muted)] text-[var(--status-success-text)]"
          style="width: 100%"
        >
          {{ t('config.usage.costBudget.unlimited') }}
        </div>
      </div>

      <div class="text-xs txt-secondary">
        {{ formatDate(budget.period_start) }} - {{ formatDate(budget.period_end) }}
      </div>
    </div>
  </div>
</template>
