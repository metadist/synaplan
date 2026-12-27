<template>
  <span v-if="line" data-testid="text-budget-renews">{{ line }}</span>
</template>

<script setup lang="ts">
/**
 * When the plan's amount comes back, in the limit dialog of a used-up
 * budget: "Your plan adds €10.00 again on 14 January".
 *
 * The amount a plan includes is new every billing month. The dialog said
 * "No automatic reset" for a budget, which is the opposite. The refusal of
 * the turn carries no date, so the line reads the budget itself, and shows
 * nothing when that fails, when the plan includes no amount, or when the
 * subscription ends with this billing month: then no amount is added.
 */
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useDateFormat } from '@/composables/useDateFormat'
import { subscriptionApi, type BudgetStatus } from '@/services/api/subscriptionApi'
import { formatEuros } from '@/utils/formatPrice'

const { t } = useI18n()
const { formatDate } = useDateFormat()
const budget = ref<BudgetStatus | null>(null)
const renews = ref(false)

const line = computed(() => {
  const status = budget.value
  if (!status || !renews.value || Number(status.included_budget) <= 0) return null
  return t('limitReached.budgetRenews', {
    amount: formatEuros(Number(status.included_budget)),
    date: formatDate(new Date((status.period_end + 1) * 1000)),
  })
})

onMounted(async () => {
  try {
    const [status, reload] = await Promise.all([
      subscriptionApi.getBudget(),
      subscriptionApi.getReload(),
    ])
    budget.value = status
    renews.value = reload.plan_renews
  } catch {
    budget.value = null
  }
})
</script>
