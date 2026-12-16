/**
 * The lines a plan card lists under its price.
 *
 * The plans API sends English-only `features`, so the two selling surfaces
 * (the plan page and the paywall) take their lines from here. The server
 * list is printed only for a plan this build has no lines for: better an
 * untranslated benefit than an empty card.
 *
 * A seat says what it includes. Which plan is a seat is the answer of the
 * plans API (`seat`), so no level is listed here. Its usage a month comes
 * with the amount the plans API sends in `includedBudget`, which is read
 * from the plan row, so no amount is written here or in a locale file. That
 * amount is in euros, whatever currency the price is shown in. Then the
 * models it reaches, in words, and API keys. "Reloads itself" is listed only
 * where the install reloads automatically and the seat has an included
 * amount to use up: a seat without a usage limit never reloads.
 *
 * The model line follows the answer of the plans API as well:
 * `frontierModels` names the frontier models the seat reaches on this
 * install, most capable first. Every seat reaches the open models of the
 * other providers, which the line under the cards says once. A card names
 * the first few frontier models and counts the rest. Where the install
 * holds no seat to its models the answer says nothing, and the card prints
 * no model line: every seat reaches the same models there.
 *
 * Legacy Pro, Team and Business keep their lines for the installs that sell
 * them. Their usage factors mirror the cost budgets of the reference
 * deployment (Free €1, Pro of before €15, Team €40, Business €80 a month):
 * keep them in step with `PlanCatalogue::REFERENCE` in the backend.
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

/** How many frontier models a card names before it counts the rest. */
const NAMED_FRONTIER_MODELS = 3

/**
 * The plans that are not seats spell out what they include. Team says no
 * "everything in Pro": that would point at a seat now. Legacy Pro keeps the
 * lines of the Pro plan of before; only the app sells it, as the store's Pro.
 */
const FIXED_PLAN_BENEFITS: Record<string, PlanBenefit[]> = {
  LPRO: [
    { key: 'usage', params: { factor: 15 } },
    { key: 'advancedModels' },
    { key: 'prioritySupport' },
    { key: 'apiAccess' },
  ],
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
  const { t, locale } = useI18n()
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

  /**
   * The model line of a seat: its strongest frontier models by name and how
   * many more it has, joined the way the language lists things. Null where
   * the plans answer names none: the install does not hold the seats to
   * their models then.
   */
  function modelLine(plan: SubscriptionPlan): string | null {
    const names = plan.frontierModels
    if (!names) return null
    if (names.length === 0) return line('openModelsOnly')
    const shown = names.slice(0, NAMED_FRONTIER_MODELS)
    const rest = names.length - shown.length
    const parts = rest > 0 ? [...shown, line('moreModels', { count: rest })] : shown
    const models = new Intl.ListFormat(locale.value, { style: 'long', type: 'conjunction' }).format(
      parts
    )
    return line('frontierModelsNamed', { models })
  }

  /** The usage line of a seat. 0 is "no usage limit" and null "no plan row yet": neither is an amount to name. */
  function usageLine(plan: SubscriptionPlan): string {
    const included = plan.includedBudget ?? 0
    return included > 0
      ? line('includedUsage', { amount: formatPlanPrice(included, USAGE_CURRENCY) })
      : line('usageIncluded')
  }

  function seatBenefits(plan: SubscriptionPlan): string[] {
    const lines = [usageLine(plan)]
    // Only an amount that can be used up can be reloaded.
    if (autoReload.value && (plan.includedBudget ?? 0) > 0) lines.push(line('reloadsItself'))
    const models = modelLine(plan)
    if (models) lines.push(models)
    lines.push(line('apiKeys'))
    return lines
  }

  function planBenefits(plan: SubscriptionPlan): string[] {
    if (plan.seat) return seatBenefits(plan)
    const fixed = FIXED_PLAN_BENEFITS[plan.id]
    return fixed ? fixed.map((benefit) => line(benefit.key, benefit.params)) : plan.features
  }

  /**
   * The lines that set a plan apart where an account starts: a seat's usage
   * a month and the models it reaches. What every seat has, such as API
   * keys, is said once under the cards there, not on each one.
   */
  function planSummary(plan: SubscriptionPlan): string[] {
    if (!plan.seat) return planBenefits(plan)
    const models = modelLine(plan)
    return models ? [usageLine(plan), models] : [usageLine(plan)]
  }

  return { planBenefits, planSummary, loadAutoReload }
}
