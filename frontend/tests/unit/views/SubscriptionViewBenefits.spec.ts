import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { i18n } from '@/i18n'

/**
 * `GET /api/v1/subscription/plans` returns English-only `features`. The plan
 * page used to print them verbatim, so a German user read English bullets
 * under German headings — visible on the very screen App Review looks at.
 * Both selling surfaces now translate through `planBenefits()`.
 *
 * A seat (EDU, CORE, PRO) says what it includes a month with the amount the
 * server sends, and "reloads itself" only where the install runs the
 * automatic reload.
 */

const mockGetPlans = vi.fn()
const mockGetReload = vi.fn()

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
    getReload: (...args: unknown[]) => mockGetReload(...args),
    getSubscriptionStatus: vi.fn().mockResolvedValue({ hasSubscription: false, plan: 'NEW' }),
    createCheckoutSession: vi.fn(),
    createPortalSession: vi.fn(),
  },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    user: { level: 'NEW' },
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

const SERVER_FEATURE = 'Advanced AI Models from the server'

function plan(id: string, includedBudget: number | null = null) {
  return {
    id,
    name: id,
    // What the server sends for the plan: `AccountLevel::isSeat()`.
    seat: ['EDU', 'CORE', 'PRO'].includes(id),
    stripePriceId: `price_${id.toLowerCase()}`,
    price: 19.95,
    appPrice: 24.99,
    currency: 'EUR',
    interval: 'month',
    includedBudget,
    features: [SERVER_FEATURE],
  }
}

function mountView() {
  return mount(SubscriptionView, {
    global: { stubs: { MainLayout: { template: '<div><slot /></div>' } } },
  })
}

describe('SubscriptionView — plan benefits', () => {
  const previousLocale = i18n.global.locale.value
  // jsdom has no layout, so the view's scroll call would throw. Stubbing the
  // prototype leaks across files, hence the restore below.
  const previousScrollIntoView = Element.prototype.scrollIntoView

  beforeEach(() => {
    vi.clearAllMocks()
    mockGetReload.mockResolvedValue({ auto_available: false })
    Element.prototype.scrollIntoView = () => {}
  })

  afterEach(() => {
    i18n.global.locale.value = previousLocale
    Element.prototype.scrollIntoView = previousScrollIntoView
  })

  it('translates the benefits instead of printing the English server list', async () => {
    i18n.global.locale.value = 'de'
    mockGetPlans.mockResolvedValue({ plans: [plan('TEAM')], stripeConfigured: true })

    const wrapper = mountView()
    await flushPromises()

    const card = wrapper.get('[data-plan-id="TEAM"]')
    expect(card.text()).toContain('40× mehr Nutzung als im Free-Plan')
    expect(card.text()).toContain('Erweiterte KI-Modelle')
    expect(card.text()).not.toContain(SERVER_FEATURE)
    wrapper.unmount()
  })

  it('shows on each seat what it includes, with the amount the server sends', async () => {
    i18n.global.locale.value = 'en'
    // The model line of a seat follows the frontier models the plans answer gives it.
    mockGetPlans.mockResolvedValue({
      plans: [
        { ...plan('EDU', 3), frontierModels: ['GPT-6 Luna'] },
        { ...plan('CORE', 10), frontierModels: ['GPT-6.2 Sol', 'GPT-6 Luna'] },
        { ...plan('PRO', 20), frontierModels: ['Claude Opus 5.5', 'GPT-6.2 Sol', 'GPT-6 Luna'] },
      ],
      stripeConfigured: true,
    })

    const wrapper = mountView()
    await flushPromises()

    const edu = wrapper.get('[data-plan-id="EDU"]').text()
    expect(edu).toContain('€3.00 of usage included every month')
    expect(edu).toContain('Frontier models: GPT-6 Luna')
    expect(edu).toContain('API keys')
    expect(edu).not.toContain(SERVER_FEATURE)

    const core = wrapper.get('[data-plan-id="CORE"]').text()
    expect(core).toContain('€10.00 of usage included every month')
    expect(core).toContain('Frontier models: GPT-6.2 Sol and GPT-6 Luna')

    const pro = wrapper.get('[data-plan-id="PRO"]').text()
    expect(pro).toContain('€20.00 of usage included every month')
    expect(pro).toContain('Frontier models: Claude Opus 5.5, GPT-6.2 Sol, and GPT-6 Luna')
    // The lines of the Pro plan of before are gone from the seat that has its name.
    expect(pro).not.toContain('more usage than the free plan')
    expect(pro).not.toContain('Priority support')
    wrapper.unmount()
  })

  it('follows the amount on the plan row, not one of its own', async () => {
    i18n.global.locale.value = 'de'
    mockGetPlans.mockResolvedValue({ plans: [plan('EDU', 4.5)], stripeConfigured: true })

    const wrapper = mountView()
    await flushPromises()

    expect(wrapper.get('[data-plan-id="EDU"]').text()).toContain(
      '4,50\u00a0€ Nutzung jeden Monat inklusive'
    )
    wrapper.unmount()
  })

  it('names no amount where the server sends none', async () => {
    i18n.global.locale.value = 'en'
    mockGetPlans.mockResolvedValue({
      plans: [plan('EDU'), plan('CORE', 0)],
      stripeConfigured: true,
    })

    const wrapper = mountView()
    await flushPromises()

    for (const seat of ['EDU', 'CORE']) {
      // The list under the price: the price itself is an amount, and it stays.
      const benefits = wrapper.get(`[data-plan-id="${seat}"] ul`).text()
      expect(benefits).toContain('Usage included every month')
      expect(benefits).not.toMatch(/[€$]\s?\d|\d\s?[€$]/)
    }
    wrapper.unmount()
  })

  it('says a seat reloads itself only where the install reloads automatically', async () => {
    i18n.global.locale.value = 'en'
    mockGetPlans.mockResolvedValue({
      plans: [plan('EDU', 3), plan('TEAM')],
      stripeConfigured: true,
    })

    const off = mountView()
    await flushPromises()
    expect(off.text()).not.toContain('Reloads itself')
    off.unmount()

    mockGetReload.mockResolvedValue({ auto_available: true })
    const on = mountView()
    await flushPromises()
    expect(on.get('[data-plan-id="EDU"]').text()).toContain('Reloads itself')
    // Team and Business buy a top-up; they have no reload.
    expect(on.get('[data-plan-id="TEAM"]').text()).not.toContain('Reloads itself')
    on.unmount()
  })

  it('leaves the reload line out when the reload settings cannot be read', async () => {
    i18n.global.locale.value = 'en'
    mockGetPlans.mockResolvedValue({ plans: [plan('EDU', 3)], stripeConfigured: true })
    mockGetReload.mockRejectedValue(new Error('offline'))

    const wrapper = mountView()
    await flushPromises()

    const card = wrapper.get('[data-plan-id="EDU"]').text()
    expect(card).toContain('€3.00 of usage included every month')
    expect(card).not.toContain('Reloads itself')
    wrapper.unmount()
  })

  it('spells out what Team includes and says "Everything in Pro" on no card', async () => {
    i18n.global.locale.value = 'en'
    mockGetPlans.mockResolvedValue({
      plans: [plan('PRO', 20), plan('TEAM'), plan('BUSINESS')],
      stripeConfigured: true,
    })

    const wrapper = mountView()
    await flushPromises()

    const team = wrapper.get('[data-plan-id="TEAM"]').text()
    expect(team).toContain('Advanced AI models')
    expect(team).toContain('API access')
    expect(team).toContain('40× more usage than the free plan')
    expect(team).toContain('Team collaboration')
    expect(wrapper.text()).not.toContain('Everything in Pro')
    expect(wrapper.get('[data-plan-id="BUSINESS"]').text()).toContain('Everything in Team')
    wrapper.unmount()
  })

  it('falls back to the server list for a tier this build has no copy for', async () => {
    mockGetPlans.mockResolvedValue({ plans: [plan('STUDIO')], stripeConfigured: true })

    const wrapper = mountView()
    await flushPromises()

    const card = wrapper.get('[data-plan-id="STUDIO"]')
    expect(card.text()).toContain(SERVER_FEATURE)
    // The heading must not degrade into the raw key path either.
    expect(card.text()).not.toContain('subscription.plans.studio')
    wrapper.unmount()
  })
})

/**
 * App Store Review Guideline 3.1.2 wants the renewal terms and working links to
 * the terms of use and the privacy policy on the screen that sells the
 * subscription — not only in the paywall modal.
 */
describe('SubscriptionView — purchase disclosure', () => {
  const previousLocale = i18n.global.locale.value
  const previousScrollIntoView = Element.prototype.scrollIntoView

  beforeEach(() => {
    vi.clearAllMocks()
    Element.prototype.scrollIntoView = () => {}
  })

  afterEach(() => {
    i18n.global.locale.value = previousLocale
    Element.prototype.scrollIntoView = previousScrollIntoView
  })

  it('states the renewal terms and links to the terms and the privacy policy', async () => {
    // Pinned, so the assertion below does not depend on whichever locale the
    // runner happens to start in.
    i18n.global.locale.value = 'de'
    mockGetPlans.mockResolvedValue({ plans: [plan('PRO')], stripeConfigured: true })

    const wrapper = mountView()
    await flushPromises()

    const disclosure = wrapper.get('[data-testid="section-purchase-disclosure"]')
    expect(disclosure.text()).toContain('Abonnements verlängern sich automatisch')

    const hrefs = disclosure.findAll('a').map((a) => a.attributes('href'))
    expect(hrefs).toContain('https://example.test/terms')
    expect(hrefs).toContain('https://example.test/privacy')
    wrapper.unmount()
  })
})
