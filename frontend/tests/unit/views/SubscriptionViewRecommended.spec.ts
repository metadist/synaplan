import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

/**
 * Which card the plan page recommends, and when it says that nothing is
 * left to upgrade to.
 *
 * The recommended plan is CORE, and it is marked only where it is for sale.
 * "The highest plan" is the highest one this install sells: an account on
 * PRO has it where the seats are all there is to buy.
 */

const account = vi.hoisted(() => ({ level: 'NEW' }))
const mockGetPlans = vi.fn()

vi.mock('@/services/api/nativeRuntime', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/api/nativeRuntime')>()
  return { ...actual, isNativeApp: () => false }
})

vi.mock('@/services/api/nativeServer', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/api/nativeServer')>()
  return { ...actual, isPurchaseAllowed: () => true }
})

vi.mock('@/services/api/subscriptionApi', () => ({
  subscriptionApi: {
    getPlans: (...args: unknown[]) => mockGetPlans(...args),
    getReload: vi.fn().mockResolvedValue({ auto_available: false }),
    getSubscriptionStatus: vi.fn().mockResolvedValue({ hasSubscription: false, plan: 'NEW' }),
    createCheckoutSession: vi.fn(),
    createPortalSession: vi.fn(),
  },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    user: { level: account.level },
    refreshUser: vi.fn().mockResolvedValue(undefined),
  }),
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({
    billing: { enabled: true },
    branding: {
      termsUrl: 'https://example.test/terms',
      privacyUrl: 'https://example.test/privacy',
    },
  }),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ alert: vi.fn().mockResolvedValue(undefined) }),
}))

vi.mock('@/composables/useDateFormat', () => ({
  useDateFormat: () => ({ formatDateTime: () => '' }),
}))

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn() }),
  useRoute: () => ({ query: {} }),
}))

vi.mock('@iconify/vue', () => ({
  Icon: { template: '<i />' },
}))

import SubscriptionView from '@/views/SubscriptionView.vue'

const RECOMMENDED = 'Recommended'
const HIGHEST = 'You have the highest plan available!'

function plan(id: string) {
  return {
    id,
    name: id,
    // What the server sends for the plan: `AccountLevel::isSeat()`.
    seat: ['EDU', 'CORE', 'PRO'].includes(id),
    stripePriceId: `price_test_${id.toLowerCase()}`,
    price: 10,
    appPrice: 12.99,
    currency: 'EUR',
    interval: 'month',
    includedBudget: 3,
    features: ['from the server'],
  }
}

async function mountViewSelling(...ids: string[]) {
  mockGetPlans.mockResolvedValue({ plans: ids.map(plan), stripeConfigured: true })
  const wrapper = mount(SubscriptionView, {
    global: { stubs: { MainLayout: { template: '<div><slot /></div>' } } },
  })
  await flushPromises()
  return wrapper
}

/** The plans whose card carries the recommended badge. */
function recommendedCards(wrapper: Awaited<ReturnType<typeof mountViewSelling>>): string[] {
  return wrapper
    .findAll('[data-testid="card-plan"]')
    .filter((card) => card.text().includes(RECOMMENDED))
    .map((card) => card.attributes('data-plan-id') ?? '')
}

describe('SubscriptionView — the recommended plan', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    account.level = 'NEW'
  })

  it('recommends CORE among the seats', async () => {
    const wrapper = await mountViewSelling('EDU', 'CORE', 'PRO')

    expect(recommendedCards(wrapper)).toEqual(['CORE'])
  })

  it('recommends CORE, not Team, on an install that sells both', async () => {
    const wrapper = await mountViewSelling('EDU', 'CORE', 'PRO', 'TEAM', 'BUSINESS')

    expect(recommendedCards(wrapper)).toEqual(['CORE'])
  })

  it('recommends nothing when CORE is not for sale', async () => {
    const wrapper = await mountViewSelling('PRO', 'TEAM', 'BUSINESS')

    expect(wrapper.findAll('[data-testid="card-plan"]')).toHaveLength(3)
    expect(recommendedCards(wrapper)).toEqual([])
  })

  it.each(['CORE', 'PRO'])(
    'does not recommend CORE to an account that is on %s already',
    async (level) => {
      account.level = level
      const wrapper = await mountViewSelling('EDU', 'CORE', 'PRO')

      expect(recommendedCards(wrapper)).toEqual([])
    }
  )
})

describe('SubscriptionView — the highest plan', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it.each(['PRO', 'LPRO', 'TEAM', 'BUSINESS'])(
    'tells an account on %s it has the highest plan where the seats are all that is sold',
    async (level) => {
      account.level = level
      const wrapper = await mountViewSelling('EDU', 'CORE', 'PRO')

      expect(wrapper.text()).toContain(HIGHEST)
    }
  )

  it.each(['EDU', 'CORE'])('does not tell an account on %s so', async (level) => {
    account.level = level
    const wrapper = await mountViewSelling('EDU', 'CORE', 'PRO')

    expect(wrapper.text()).not.toContain(HIGHEST)
  })

  it('does not tell an account on PRO so while Team is for sale', async () => {
    account.level = 'PRO'
    const wrapper = await mountViewSelling('EDU', 'CORE', 'PRO', 'TEAM')

    expect(wrapper.text()).not.toContain(HIGHEST)
  })

  it('says nothing about a highest plan when no plan is for sale', async () => {
    account.level = 'BUSINESS'
    const wrapper = await mountViewSelling()

    expect(wrapper.text()).not.toContain(HIGHEST)
  })
})
