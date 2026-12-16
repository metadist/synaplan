import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

/**
 * The paywall is a store-facing purchase surface in the native shell, so this
 * spec pins the rules Apple/Google check: it is always dismissible (3.1.2),
 * "Restore Purchases" is reachable in the app (3.1.1), and a guest — who has no
 * account to attach an entitlement to — is routed through sign-up instead of
 * straight into a purchase.
 */

let nativeShell = false
const mockGetPlans = vi.fn()
const mockRouterPush = vi.fn()
const mockSetPendingRedirect = vi.fn()
const mockRestore = vi.fn().mockResolvedValue(true)
const mockAuth = {
  isAuthenticated: false,
  user: null as { id?: number; level: string } | null,
  refreshUser: vi.fn().mockResolvedValue(undefined),
}

vi.mock('@/services/api/nativeRuntime', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/api/nativeRuntime')>()
  return { ...actual, isNativeApp: () => nativeShell }
})

vi.mock('@/services/nativeIap', () => ({
  getStorePrice: () => null,
  initNativeIap: vi.fn().mockResolvedValue(false),
  isNativeIapAvailable: () => false,
  purchaseProduct: vi.fn(),
  restoreNativePurchases: () => mockRestore(),
}))

vi.mock('@/services/api/subscriptionApi', () => ({
  subscriptionApi: {
    getPlans: (...args: unknown[]) => mockGetPlans(...args),
  },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => mockAuth,
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({
    branding: {
      termsUrl: 'https://example.test/terms',
      privacyUrl: 'https://example.test/privacy',
    },
  }),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ alert: vi.fn().mockResolvedValue(undefined) }),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn(), error: vi.fn() }),
}))

vi.mock('@/utils/pendingAuthRedirect', () => ({
  setPendingRedirect: (...args: unknown[]) => mockSetPendingRedirect(...args),
}))

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: mockRouterPush }),
}))

vi.mock('@iconify/vue', () => ({
  Icon: { template: '<i />' },
}))

import SubscriptionPaywallModal from '@/components/subscription/SubscriptionPaywallModal.vue'

function plan(id: string, price: number, includedBudget: number | null = null) {
  return {
    id,
    name: id,
    // What the server sends for the plan: `AccountLevel::isSeat()`.
    seat: ['EDU', 'CORE', 'PRO'].includes(id),
    stripePriceId: `price_${id.toLowerCase()}`,
    iapProductId: `com.synaplan.app.${id.toLowerCase()}.monthly`,
    price,
    appPrice: price + 5,
    currency: 'EUR',
    interval: 'month',
    includedBudget,
    features: ['from the server'],
  }
}

/**
 * The three seats as an install sells them, with what each includes a month
 * and the frontier models it reaches, which make its model line.
 */
const SEATS = [
  { ...plan('EDU', 10, 3), frontierModels: ['GPT-6 Luna'] },
  { ...plan('CORE', 30, 10), frontierModels: ['GPT-6.2 Sol', 'GPT-6 Luna'] },
  { ...plan('PRO', 50, 20), frontierModels: ['Claude Opus 5.5', 'GPT-6.2 Sol', 'GPT-6 Luna'] },
]

async function mountPaywall() {
  const wrapper = mount(SubscriptionPaywallModal, {
    props: { isOpen: true, reason: 'guest_limit' as const },
    global: { stubs: { teleport: true } },
  })
  await flushPromises()
  return wrapper
}

describe('SubscriptionPaywallModal', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    nativeShell = false
    mockAuth.isAuthenticated = false
    mockAuth.user = null
    mockGetPlans.mockResolvedValue({
      plans: [plan('PRO', 19.95), plan('TEAM', 49.95), plan('BUSINESS', 99.95)],
      stripeConfigured: true,
    })
  })

  it('renders one card per plan and recommends CORE', async () => {
    mockGetPlans.mockResolvedValue({ plans: SEATS, stripeConfigured: true })

    const wrapper = await mountPaywall()

    const cards = wrapper.findAll('[data-testid="paywall-plan-card"]')
    expect(cards.map((card) => card.attributes('data-plan-id'))).toEqual(['EDU', 'CORE', 'PRO'])
    const recommended = wrapper.findAll('[data-testid="paywall-recommended"]')
    expect(recommended).toHaveLength(1)
    expect(
      wrapper.get('[data-plan-id="CORE"]').find('[data-testid="paywall-recommended"]').exists()
    ).toBe(true)
  })

  it('recommends nothing when CORE is not for sale', async () => {
    const wrapper = await mountPaywall()

    expect(wrapper.findAll('[data-testid="paywall-plan-card"]')).toHaveLength(3)
    expect(wrapper.find('[data-plan-id="CORE"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="paywall-recommended"]').exists()).toBe(false)
  })

  it('recommends nothing to an account that already has CORE or more', async () => {
    mockAuth.isAuthenticated = true
    mockAuth.user = { level: 'CORE' }
    mockGetPlans.mockResolvedValue({ plans: SEATS, stripeConfigured: true })

    const wrapper = await mountPaywall()

    const offered = wrapper
      .findAll('[data-testid="paywall-plan-card"]')
      .map((card) => card.attributes('data-plan-id'))
    expect(offered).toEqual(['PRO'])
    expect(wrapper.find('[data-testid="paywall-recommended"]').exists()).toBe(false)
  })

  it('shows localized benefits instead of the English server strings', async () => {
    mockGetPlans.mockResolvedValue({ plans: SEATS, stripeConfigured: true })

    const wrapper = await mountPaywall()

    const eduCard = wrapper.get('[data-plan-id="EDU"]')
    expect(eduCard.text()).toContain('€3.00 of usage included every month')
    expect(eduCard.text()).toContain('Frontier models: GPT-6 Luna')
    expect(eduCard.text()).toContain('API keys')
    expect(eduCard.text()).not.toContain('from the server')
    expect(wrapper.get('[data-plan-id="PRO"]').text()).toContain(
      'Frontier models: Claude Opus 5.5, GPT-6.2 Sol, and GPT-6 Luna'
    )
  })

  it('keeps the lines of Team, and no card says "Everything in Pro"', async () => {
    const wrapper = await mountPaywall()

    const teamCard = wrapper.get('[data-plan-id="TEAM"]')
    expect(teamCard.text()).toContain('40× more usage than the free plan')
    expect(teamCard.text()).toContain('Team collaboration')
    expect(wrapper.text()).not.toContain('Everything in Pro')
    expect(wrapper.get('[data-plan-id="BUSINESS"]').text()).toContain('Everything in Team')
  })

  it('is dismissible via the close button', async () => {
    const wrapper = await mountPaywall()

    await wrapper.find('[data-testid="paywall-close"]').trigger('click')

    expect(wrapper.emitted('close')).toHaveLength(1)
  })

  it('sends a guest through sign-up, carrying the picked tier', async () => {
    const wrapper = await mountPaywall()

    await wrapper.find('[data-testid="paywall-select-team"]').trigger('click')
    await flushPromises()

    expect(mockSetPendingRedirect).toHaveBeenCalledWith('/subscription?plan=TEAM')
    expect(mockRouterPush).toHaveBeenCalledWith({
      path: '/register',
      query: { redirect: '/subscription?plan=TEAM' },
    })
    expect(wrapper.emitted('close')).toHaveLength(1)
  })

  it('only offers tiers above the current plan', async () => {
    mockAuth.isAuthenticated = true
    mockAuth.user = { level: 'PRO' }

    const wrapper = await mountPaywall()

    const offered = wrapper
      .findAll('[data-testid="paywall-plan-card"]')
      .map((card) => card.attributes('data-plan-id'))
    expect(offered).toEqual(['TEAM', 'BUSINESS'])
  })

  it('keeps offering a tier the hierarchy does not know', async () => {
    mockAuth.isAuthenticated = true
    mockAuth.user = { level: 'PRO' }
    mockGetPlans.mockResolvedValue({
      plans: [plan('PRO', 19.95), plan('STUDIO', 29.95)],
      stripeConfigured: true,
    })

    const wrapper = await mountPaywall()

    const offered = wrapper
      .findAll('[data-testid="paywall-plan-card"]')
      .map((card) => card.attributes('data-plan-id'))
    expect(offered).toEqual(['STUDIO'])
  })

  it('names an unknown tier from the server instead of printing i18n keys', async () => {
    mockGetPlans.mockResolvedValue({
      plans: [{ ...plan('STUDIO', 29.95), name: 'Studio' }],
      stripeConfigured: true,
    })

    const wrapper = await mountPaywall()

    const card = wrapper.find('[data-plan-id="STUDIO"]')
    expect(card.text()).toContain('Studio')
    expect(card.text()).not.toContain('subscription.plans.studio')
    expect(card.text()).not.toContain('paywall.plans.studio.tagline')
  })

  it('reports that there is nothing to sell when the catalogue is empty', async () => {
    mockGetPlans.mockResolvedValue({ plans: [], stripeConfigured: true })

    const wrapper = await mountPaywall()

    expect(wrapper.emitted('unavailable')).toHaveLength(1)
    expect(wrapper.find('[data-testid="paywall-unavailable"]').exists()).toBe(true)
  })

  it('reports the same when the plan request fails', async () => {
    mockGetPlans.mockRejectedValue(new Error('offline'))

    const wrapper = await mountPaywall()

    expect(wrapper.emitted('unavailable')).toHaveLength(1)
  })

  it('keeps its catalogue for the same account and loads it again for another one', async () => {
    const wrapper = await mountPaywall()
    expect(mockGetPlans).toHaveBeenCalledTimes(1)

    await wrapper.setProps({ isOpen: false })
    await wrapper.setProps({ isOpen: true })
    await flushPromises()
    expect(mockGetPlans).toHaveBeenCalledTimes(1)

    // In the app the list depends on who pays for the account that is signed in.
    await wrapper.setProps({ isOpen: false })
    mockAuth.isAuthenticated = true
    mockAuth.user = { id: 7, level: 'NEW' }
    await wrapper.setProps({ isOpen: true })
    await flushPromises()
    expect(mockGetPlans).toHaveBeenCalledTimes(2)
  })

  it('drops the offers of another account when its own list fails, and asks again on the next open', async () => {
    const wrapper = await mountPaywall()
    expect(wrapper.findAll('[data-testid="paywall-plan-card"]')).toHaveLength(3)

    await wrapper.setProps({ isOpen: false })
    mockAuth.isAuthenticated = true
    mockAuth.user = { id: 7, level: 'NEW' }
    mockGetPlans.mockRejectedValueOnce(new Error('offline'))
    await wrapper.setProps({ isOpen: true })
    await flushPromises()

    expect(mockGetPlans).toHaveBeenCalledTimes(2)
    expect(wrapper.findAll('[data-testid="paywall-plan-card"]')).toHaveLength(0)

    await wrapper.setProps({ isOpen: false })
    await wrapper.setProps({ isOpen: true })
    await flushPromises()

    expect(mockGetPlans).toHaveBeenCalledTimes(3)
    expect(wrapper.findAll('[data-testid="paywall-plan-card"]')).toHaveLength(3)
  })

  it('stays quiet while it has something to offer', async () => {
    const wrapper = await mountPaywall()

    expect(wrapper.emitted('unavailable')).toBeUndefined()
  })

  it('announces the reason it was opened for', async () => {
    const wrapper = await mountPaywall()

    const dialog = wrapper.find('[data-testid="subscription-paywall"]')
    expect(dialog.attributes('aria-labelledby')).toBe('paywall-title')
    expect(wrapper.find('#paywall-title').text()).toBe('Your free messages are used up')
  })

  it('offers Restore Purchases and drops the backdrop in the native shell', async () => {
    nativeShell = true

    const wrapper = await mountPaywall()

    expect(wrapper.find('[data-testid="paywall-restore"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="paywall-backdrop"]').exists()).toBe(false)

    await wrapper.find('[data-testid="paywall-restore"]').trigger('click')
    expect(mockRestore).toHaveBeenCalled()
  })

  it('has no restore path on the web, where the backdrop dismisses it', async () => {
    const wrapper = await mountPaywall()

    expect(wrapper.find('[data-testid="paywall-restore"]').exists()).toBe(false)

    await wrapper.find('[data-testid="paywall-backdrop"]').trigger('click')
    expect(wrapper.emitted('close')).toHaveLength(1)
  })
})
