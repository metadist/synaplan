/**
 * The budget on the usage page. An account on a seat reads euros and finds
 * the way to its reload; every other account keeps the share it used, and
 * its top-up waits until the server has said that it is not on a seat.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import UsageBudgetCard from '@/components/config/UsageBudgetCard.vue'
import UsageCostTiles from '@/components/config/UsageCostTiles.vue'

const env = vi.hoisted(() => ({ billing: { enabled: true }, native: false }))

vi.mock('@/stores/config', () => ({ useConfigStore: () => ({ billing: env.billing }) }))
vi.mock('@/services/api/nativeRuntime', () => ({ isNativeApp: () => env.native }))
vi.mock('@/services/api/subscriptionApi', () => ({
  subscriptionApi: { createTopupSession: vi.fn() },
}))

const shares = {
  used: 1.25,
  budget: 3,
  remaining: 1.75,
  percent: 41.7,
  period_start: 1796083200,
  period_end: 1798761599,
}

const seatBudget = {
  allowed: true,
  used_cost: '1.2500',
  raw_cost: '1.0000',
  markup_percent: 25,
  base_budget: '3.00',
  topups: '0.00',
  budget: '3.00',
  remaining: '1.75',
  percent: 41.7,
  period_start: 1796083200,
  period_end: 1798761599,
  included_budget: '3.00',
  credit_balance: '0.00',
  reload: { amount_eur: 10, auto: false, state: 'none' },
}

function mountCard(props: Record<string, unknown> = {}) {
  return mount(UsageBudgetCard, {
    props: { budget: shares, ...props } as never,
    global: { stubs: { RouterLink: { template: '<a :href="to"><slot /></a>', props: ['to'] } } },
  })
}

const id = (name: string): string => `[data-testid="${name}"]`

describe('UsageBudgetCard', () => {
  beforeEach(() => {
    env.billing.enabled = true
    env.native = false
  })

  it('shows a seat its budget in euros, with the way to the billing page', () => {
    const card = mountCard({ seatBudget })

    expect(card.get(id('text-budget-left')).text()).toBe('€1.75 left')
    expect(card.get(id('link-usage-manage-budget')).attributes('href')).toBe('/settings/billing')
    expect(card.get(id('link-usage-manage-budget')).text()).toBe('Budget and reloads')
    expect(card.find(id('btn-usage-topup')).exists()).toBe(false)
    expect(card.find(id('section-cost-budget')).exists()).toBe(false)
  })

  it('names the automatic reload on the link where the account can have it', () => {
    const card = mountCard({ seatBudget, autoOffered: true })

    expect(card.get(id('link-usage-manage-budget')).text()).toBe('Reload and automatic reload')
  })

  it('shows a seat its budget inside the mobile app, without a way to buy', () => {
    env.native = true

    const card = mountCard({ seatBudget })

    expect(card.get(id('text-budget-left')).text()).toBe('€1.75 left')
    expect(card.find(id('link-usage-manage-budget')).exists()).toBe(false)
  })

  it('keeps the top-up for an account that is not on a seat', () => {
    const card = mountCard()

    expect(card.find(id('section-cost-budget')).exists()).toBe(true)
    expect(card.find(id('btn-usage-topup')).exists()).toBe(true)
  })

  it('holds the top-up back until the server has said that the account is not on a seat', () => {
    const card = mountCard({ settled: false })

    expect(card.find(id('section-cost-budget')).exists()).toBe(true)
    expect(card.find(id('btn-usage-topup')).exists()).toBe(false)
  })
})

describe('UsageCostTiles', () => {
  const summary = { today: 0.004, this_week: 0.8, this_month: 4, cache_savings: 0 }

  it('shows a seat what its budget was charged, in euros, and leaves the calendar month out', () => {
    const tiles = mount(UsageCostTiles, { props: { summary, markupPercent: 25 } })

    expect(tiles.get(id('tile-cost-today')).text()).toContain('€0.0050')
    expect(tiles.get(id('tile-cost-week')).text()).toContain('€1.00')
    expect(tiles.find(id('tile-cost-month')).exists()).toBe(false)
  })

  it('shows every other account the provider cost as before', () => {
    const tiles = mount(UsageCostTiles, { props: { summary } })

    expect(tiles.get(id('tile-cost-today')).text()).toContain('$0.0040')
    expect(tiles.get(id('tile-cost-week')).text()).toContain('$0.8000')
    expect(tiles.get(id('tile-cost-month')).text()).toContain('$4.0000')
  })
})
