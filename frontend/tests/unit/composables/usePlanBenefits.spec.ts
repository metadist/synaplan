import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { i18n } from '@/i18n'

/**
 * The lines of a plan card, apart from the page that shows them.
 *
 * The pages cover what a signed-in person on the web reads. These cases hold
 * the two the pages do not reach: a guest and the native app never ask for
 * the reload settings, which only a signed-in web session may read.
 */

const session = vi.hoisted(() => ({ user: null as { level: string } | null, native: false }))
const getReload = vi.hoisted(() => vi.fn())

vi.mock('@/services/api/subscriptionApi', () => ({
  subscriptionApi: { getReload },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ user: session.user }),
}))

vi.mock('@/services/api/nativeRuntime', () => ({
  isNativeApp: () => session.native,
}))

// The composable reads `useI18n()`, which needs a component around it. The
// global instance stands in: it is the one every component gets.
vi.mock('vue-i18n', async (importOriginal) => {
  const actual = await importOriginal<typeof import('vue-i18n')>()
  return { ...actual, useI18n: () => i18n.global }
})

import { usePlanBenefits } from '@/composables/usePlanBenefits'

function plan(id: string, includedBudget: number | null = null, currency = 'EUR') {
  return {
    id,
    name: id,
    stripePriceId: null,
    price: 10,
    appPrice: 12.99,
    currency,
    interval: 'month',
    includedBudget,
    features: ['from the server'],
  }
}

describe('usePlanBenefits', () => {
  beforeEach(() => {
    i18n.global.locale.value = 'en'
    session.user = { level: 'NEW' }
    session.native = false
    getReload.mockReset().mockResolvedValue({ auto_available: true })
  })

  it('lists a seat: its usage, its models, API keys, and the reload once it is known to be on', async () => {
    const { planBenefits, loadAutoReload } = usePlanBenefits()

    expect(planBenefits(plan('CORE', 10))).toEqual([
      '€10.00 of usage included every month',
      'Adds the strong all-rounders',
      'API keys',
    ])

    await loadAutoReload()
    expect(planBenefits(plan('CORE', 10))).toEqual([
      '€10.00 of usage included every month',
      'Reloads itself when the usage is used up',
      'Adds the strong all-rounders',
      'API keys',
    ])
  })

  it('names the included usage in euros when the price is set in another currency', () => {
    const { planBenefits } = usePlanBenefits()

    // The usage budget is counted in euros; only the price follows `currency`.
    expect(planBenefits(plan('CORE', 10, 'USD'))[0]).toBe('€10.00 of usage included every month')
  })

  it('promises no reload on a seat without a usage limit, even where reloads are on', async () => {
    const { planBenefits, loadAutoReload } = usePlanBenefits()
    await loadAutoReload()

    // 0 is a seat without a usage limit, null a plan with no row yet.
    for (const unlimited of [plan('CORE', 0), plan('PRO', null)]) {
      expect(planBenefits(unlimited)).not.toContain('Reloads itself when the usage is used up')
    }
    expect(planBenefits(plan('EDU', 3))).toContain('Reloads itself when the usage is used up')
  })

  it('does not ask a guest for the reload settings, and shows no reload line', async () => {
    session.user = null
    const { planBenefits, loadAutoReload } = usePlanBenefits()
    await loadAutoReload()
    await flushPromises()

    expect(getReload).not.toHaveBeenCalled()
    expect(planBenefits(plan('EDU', 3))).not.toContain('Reloads itself when the usage is used up')
  })

  it('does not ask inside the native app, where a store sells the plan', async () => {
    session.native = true
    const { planBenefits, loadAutoReload } = usePlanBenefits()
    await loadAutoReload()

    expect(getReload).not.toHaveBeenCalled()
    expect(planBenefits(plan('EDU', 3))).toHaveLength(3)
  })

  it('keeps the lines of Team and Business, without a reload', async () => {
    const { planBenefits, loadAutoReload } = usePlanBenefits()
    await loadAutoReload()

    expect(planBenefits(plan('TEAM'))).toEqual([
      'Advanced AI models',
      'Priority support',
      'API access',
      '40× more usage than the free plan',
      'Team collaboration',
      'Custom prompts',
    ])
    expect(planBenefits(plan('BUSINESS'))[0]).toBe('Everything in Team')
  })

  it('gives the list of the server for a plan it has no lines for', () => {
    const { planBenefits } = usePlanBenefits()

    expect(planBenefits(plan('STUDIO'))).toEqual(['from the server'])
    expect(planBenefits(plan('LPRO'))).toEqual(['from the server'])
  })
})
