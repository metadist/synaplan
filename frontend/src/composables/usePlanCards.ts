import { useI18n } from 'vue-i18n'
import type { SubscriptionPlan } from '@/services/api/subscriptionApi'
import { usePlanBenefits } from '@/composables/usePlanBenefits'
import { formatPlanPrice } from '@/utils/formatPrice'

/** One plan as a card where an account starts ({@link PlanCards}). */
export interface PlanCard {
  id: string
  name: string
  /** The price a month, written out in the language of the page. */
  price: string
  /** What the plan includes, in a few words: usage a month and models. */
  lines: string[]
}

/**
 * Turns a plan of the plans API into the card the start page and the
 * register page show. Name, price and lines all come from the server's
 * answer, so no plan, amount or model is written here.
 */
export function usePlanCards() {
  const { t } = useI18n()
  const { planSummary } = usePlanBenefits()

  function cardOf(plan: SubscriptionPlan): PlanCard {
    return {
      id: plan.id,
      name: plan.name,
      price: t('auth.planCards.perMonth', {
        price: formatPlanPrice(plan.price, plan.currency || 'EUR'),
      }),
      lines: planSummary(plan),
    }
  }

  return { cardOf }
}
