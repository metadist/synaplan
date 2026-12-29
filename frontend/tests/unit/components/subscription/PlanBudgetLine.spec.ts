/**
 * The budget line of the plan page: a seat reads what is left and finds its
 * reloads; every other account sees no line at all.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import PlanBudgetLine from '@/components/subscription/PlanBudgetLine.vue'

const api = vi.hoisted(() => ({ getReload: vi.fn(), getBudget: vi.fn() }))
const env = vi.hoisted(() => ({ billing: { enabled: true }, native: false }))

vi.mock('@/services/api/subscriptionApi', () => ({ subscriptionApi: api }))
vi.mock('@/stores/config', () => ({ useConfigStore: () => ({ billing: env.billing }) }))
vi.mock('@/services/api/nativeRuntime', () => ({ isNativeApp: () => env.native }))

function settings(overrides: Record<string, unknown> = {}) {
  return {
    amount_eur: 30,
    auto: false,
    auto_available: true,
    replaces_topup: true,
    seat_budget: true,
    limits: { min_eur: 10, max_eur: 200, trigger_eur: 1, max_per_period: 5 },
    ...overrides,
  }
}

async function mountLine() {
  const wrapper = mount(PlanBudgetLine, {
    global: { stubs: { RouterLink: { template: '<a :href="to"><slot /></a>', props: ['to'] } } },
  })
  await flushPromises()
  return wrapper
}

const id = (name: string): string => `[data-testid="${name}"]`

describe('PlanBudgetLine', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    env.billing.enabled = true
    env.native = false
    api.getReload.mockResolvedValue(settings())
    api.getBudget.mockResolvedValue({ remaining: '7.40' })
  })

  it('says what is left and links to the billing page', async () => {
    const line = await mountLine()

    expect(line.get(id('text-plan-budget-left')).text()).toBe(
      '€7.40 of your usage budget left in this billing month'
    )
    expect(line.get(id('link-plan-budget')).attributes('href')).toBe('/settings/billing')
    expect(line.find(id('text-plan-auto-reload')).exists()).toBe(false)
  })

  it('says what the automated reload does once it is on', async () => {
    api.getReload.mockResolvedValue(settings({ auto: true, trigger_eur: 5, cap: 3 }))

    const line = await mountLine()

    expect(line.get(id('text-plan-auto-reload')).text()).toBe(
      'On: when €5 or less is left, we add €30. At most 3 per billing month.'
    )
  })

  it('shows nothing for an account that is not on a seat', async () => {
    api.getReload.mockResolvedValue(settings({ replaces_topup: false, seat_budget: false }))

    const line = await mountLine()

    expect(line.find(id('section-plan-budget')).exists()).toBe(false)
  })

  it('shows the budget inside the mobile app, without a way to buy', async () => {
    env.native = true

    const line = await mountLine()

    expect(line.find(id('text-plan-budget-left')).exists()).toBe(true)
    expect(line.find(id('link-plan-budget')).exists()).toBe(false)
  })
})
