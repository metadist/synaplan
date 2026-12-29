import { ref } from 'vue'
import {
  subscriptionApi,
  type BudgetStatus,
  type ReloadSettings,
} from '@/services/api/subscriptionApi'
import { useConfigStore } from '@/stores/config'

/**
 * The budget of an account on a seat, for a page that shows it next to
 * something else: the usage page and the plan page.
 *
 * A seat has this budget whoever bills it, so the server's `seat_budget`
 * decides, not whether a reload is offered. `budget` and `reload` stay
 * empty for every other account (a legacy plan, a free account, an install
 * without billing), so the page keeps what it showed before. A failed read does the same: the budget is an addition to
 * these pages, never a reason to show an error on them. `settled` says the
 * question is answered, so a page can hold back what only a non-seat
 * account should see until it knows.
 */
export function useSeatBudget() {
  const config = useConfigStore()
  const budget = ref<BudgetStatus | null>(null)
  const reload = ref<ReloadSettings | null>(null)
  const settled = ref(false)

  async function load(): Promise<void> {
    if (!config.billing.enabled) {
      settled.value = true
      return
    }
    try {
      const [settings, status] = await Promise.all([
        subscriptionApi.getReload(),
        subscriptionApi.getBudget(),
      ])
      if (settings.seat_budget) {
        reload.value = settings
        budget.value = status
      }
    } catch {
      budget.value = null
      reload.value = null
    } finally {
      settled.value = true
    }
  }

  return { budget, reload, settled, load }
}
