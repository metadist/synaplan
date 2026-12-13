/**
 * The lines a plan card lists under its price.
 *
 * The plans API sends English-only `features`, so the two selling surfaces
 * (the plan page and the paywall) take their lines from here. The server
 * list is printed only for a plan this build has no lines for: better an
 * untranslated benefit than an empty card.
 *
 * A seat (EDU, CORE, PRO) says what it includes. Its usage a month comes
 * with the amount the plans API sends in `includedBudget`, which is read
 * from the plan row, so no amount is written here or in a locale file. That
 * amount is in euros, whatever currency the price is shown in. Then the
 * models it reaches, in words, and API keys. "Reloads itself" is listed only
 * where the install reloads automatically and the seat has an included
 * amount to use up: a seat without a usage limit never reloads.
 *
 * Team and Business keep their lines for the installs that sell them. Their
 * usage factors mirror the cost budgets of the reference deployment (Free
 * €1, Team €40, Business €80 a month): keep them in step with
 * `PlanCatalogue::REFERENCE` in the backend.
 */
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { subscriptionApi, type SubscriptionPlan } from '@/services/api/subscriptionApi'
import { isNativeApp } from '@/services/api/nativeRuntime'
import { useAuthStore } from '@/stores/auth'
import { LEVEL_ORDER } from '@/utils/accountLevels'
import { formatPlanPrice } from '@/utils/formatPrice'

type LevelCode = (typeof LEVEL_ORDER)[number]

/**
 * The currency of an included usage amount. The backend counts usage in
 * euros (`MicroEuro`), apart from the currency an operator sets for the
 * price, so the amount is never shown in `plan.currency`.
 */
const USAGE_CURRENCY = 'EUR'

interface PlanBenefit {
  key: string
  params?: Record<string, number>
}

/**
 * The line that says which models a seat reaches. Each seat adds to the one
 * below it. `satisfies` pins the keys to levels that exist: a typo would
 * otherwise compile and drop that seat back to the server list.
 */
const SEAT_MODELS: Record<string, string> = {
  EDU: 'everydayModels',
  CORE: 'allRounderModels',
  PRO: 'frontierModels',
} satisfies Partial<Record<LevelCode, string>>

/** Team spells out what it includes; "everything in Pro" would point at a seat now. */
const TEAM_PLAN_BENEFITS: Record<string, PlanBenefit[]> = {
  TEAM: [
    { key: 'advancedModels' },
    { key: 'prioritySupport' },
    { key: 'apiAccess' },
    { key: 'usage', params: { factor: 40 } },
    { key: 'teamCollaboration' },
    { key: 'customPrompts' },
  ],
  BUSINESS: [
    { key: 'everythingInTeam' },
    { key: 'usage', params: { factor: 80 } },
    { key: 'whiteLabel' },
    { key: 'dedicatedSupport' },
    { key: 'slaGuarantee' },
  ],
} satisfies Partial<Record<LevelCode, PlanBenefit[]>>

/**
 * Gives a selling surface the lines of each plan card, and the call that
 * finds out once whether a seat reloads itself on this install.
 */
export function usePlanBenefits() {
  const { t } = useI18n()
  const authStore = useAuthStore()

  /** True once the server has said this install reloads a seat automatically. */
  const autoReload = ref(false)

  /**
   * Ask whether the install reloads automatically. The answer belongs to a
   * signed-in session, and the native app sells through a store that has no
   * reload, so a guest and the app do not ask and see no reload line.
   */
  async function loadAutoReload(): Promise<void> {
    if (isNativeApp() || !authStore.user) return
    try {
      autoReload.value = (await subscriptionApi.getReload()).auto_available === true
    } catch {
      autoReload.value = false
    }
  }

  function line(key: string, params: Record<string, number | string> = {}): string {
    return t(`subscription.features.${key}`, params)
  }

  function seatBenefits(plan: SubscriptionPlan): string[] {
    // 0 is "no usage limit" and null "no plan row yet": neither is an amount to name.
    const included = plan.includedBudget ?? 0
    const lines = [
      included > 0
        ? line('includedUsage', { amount: formatPlanPrice(included, USAGE_CURRENCY) })
        : line('usageIncluded'),
    ]
    // Only an amount that can be used up can be reloaded.
    if (autoReload.value && included > 0) lines.push(line('reloadsItself'))
    lines.push(line(SEAT_MODELS[plan.id]), line('apiKeys'))
    return lines
  }

  function planBenefits(plan: SubscriptionPlan): string[] {
    if (plan.id in SEAT_MODELS) return seatBenefits(plan)
    const fixed = TEAM_PLAN_BENEFITS[plan.id]
    return fixed ? fixed.map((benefit) => line(benefit.key, benefit.params)) : plan.features
  }

  return { planBenefits, loadAutoReload }
}
