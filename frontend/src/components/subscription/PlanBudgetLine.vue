<template>
  <div
    v-if="budget && reload"
    class="mt-5 flex flex-wrap items-center justify-between gap-4 border-t border-light-border/30 pt-5 dark:border-dark-border/20"
    data-testid="section-plan-budget"
  >
    <div class="min-w-0">
      <p class="txt-primary font-medium" data-testid="text-plan-budget-left">
        {{ $t('subscription.manage.budgetLeft', { left }) }}
      </p>
      <p v-if="autoLine" class="mt-1 text-sm txt-secondary" data-testid="text-plan-auto-reload">
        {{ autoLine }}
      </p>
    </div>
    <!-- The mobile app sells nothing: the budget shows there, the way to a reload does not. -->
    <RouterLink
      v-if="!native"
      to="/settings/billing"
      class="btn-secondary inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium"
      data-testid="link-plan-budget"
    >
      <BanknotesIcon class="w-5 h-5" aria-hidden="true" />
      {{ $t('billing.budget.link') }}
    </RouterLink>
  </div>
</template>

<script setup lang="ts">
/**
 * The budget of a seat on the plan page: what is left in this billing
 * month, what the automated reload does when it is on, and the way to the
 * billing page, where a reload is made and managed.
 *
 * The plan page says what a plan includes. This line says how much of that
 * is left, so the page answers "what do I have" as well as "what could I
 * buy". An account that is not on a seat shows nothing here.
 */
import { computed, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { BanknotesIcon } from '@heroicons/vue/24/outline'
import { useSeatBudget } from '@/composables/useSeatBudget'
import { isNativeApp } from '@/services/api/nativeRuntime'
import { formatEuros } from '@/utils/formatPrice'

const { t } = useI18n()
const { budget, reload, load } = useSeatBudget()
const native = isNativeApp()

const left = computed(() => formatEuros(Number(budget.value?.remaining ?? 0)))

/** What the automated reload does, said only where the account switched it on. */
const autoLine = computed(() => {
  const settings = reload.value
  if (!settings?.auto) return null
  return t(`billing.auto.line.${settings.auto_available ? 'on' : 'paused'}`, {
    amount: formatEuros(settings.amount_eur ?? 0, true),
    trigger: formatEuros(settings.trigger_eur, Number.isInteger(settings.trigger_eur)),
    cap: settings.cap,
  })
})

onMounted(() => void load())
</script>
