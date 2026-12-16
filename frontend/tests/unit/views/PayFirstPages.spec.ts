import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'

const { start, claim, replace, config, current } = vi.hoisted(() => ({
  start: vi.fn(),
  claim: vi.fn(),
  replace: vi.fn(),
  config: { payFirst: true },
  current: { route: { query: {} as Record<string, string> } },
}))

// The route is reactive, as the router's is: a link on the start page leads
// to the same page with another plan in its address.
vi.mock('vue-router', async () => {
  const { reactive } = await import('vue')
  current.route = reactive(current.route)
  return {
    useRoute: () => current.route,
    useRouter: () => ({ replace }),
  }
})

vi.mock('@/services/api/httpClient', () => ({
  getConfigSync: () => ({ auth: { payFirst: config.payFirst } }),
  ApiError: class ApiError extends Error {},
}))

vi.mock('@/composables/useSignupChallenge', () => ({
  useSignupChallenge: () => ({ getToken: vi.fn().mockResolvedValue('challenge') }),
}))

const getPlans = vi.hoisted(() => vi.fn())
vi.mock('@/services/api/subscriptionApi', () => ({
  subscriptionApi: { getPlans },
}))

vi.mock('@/services/api/checkoutApi', () => ({
  checkoutApi: { start, claim },
}))

const native = { app: false }
vi.mock('@/services/api/nativeRuntime', () => ({
  isNativeApp: () => native.app,
}))

const { getCurrentUser, refreshToken, handleOAuthCallback, refreshUser } = vi.hoisted(() => ({
  getCurrentUser: vi.fn(),
  refreshToken: vi.fn(),
  handleOAuthCallback: vi.fn(),
  refreshUser: vi.fn(),
}))

vi.mock('@/services/authService', () => ({
  authService: { getCurrentUser, refreshToken },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ refreshUser, handleOAuthCallback }),
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ reload: vi.fn().mockResolvedValue(undefined) }),
}))

import StartView from '@/views/StartView.vue'
import WelcomeView from '@/views/WelcomeView.vue'
import { payFirstStartGuard } from '@/router/payFirstRoutes'

/** A plan as the plan list sends it. Without a Stripe price it cannot be bought on the web. */
function listed(id: string, price: number, stripePriceId: string | null = `price_test_${id}`) {
  return { id, name: id, price, currency: 'EUR', stripePriceId }
}

/** A seat as the plans API describes it: its usage a month and the frontier models it reaches. */
function seatWith(id: string, price: number, includedBudget: number, frontierModels: string[]) {
  return { ...listed(id, price), seat: true, includedBudget, frontierModels }
}

const SEATS = [listed('EDU', 10), listed('CORE', 30), listed('PRO', 50)]

function mountStart() {
  return mount(StartView, { global: { stubs: { RouterLink: RouterLinkStub } } })
}

/** The plans the page offers as cards, by their code. */
function offeredPlans(page: ReturnType<typeof mountStart>): string[] {
  return page
    .findAll('[role="radio"]')
    .map((card) => (card.attributes('data-testid') ?? '').slice(5))
}

/** The card that is picked, by its code, or null. */
function pickedPlan(page: ReturnType<typeof mountStart>): string | null {
  const card = page.find('[role="radio"][aria-checked="true"]')
  return card.exists() ? (card.attributes('data-testid') ?? '').slice(5) : null
}

describe('Start page', () => {
  beforeEach(() => {
    config.payFirst = true
    current.route.query = { plan: 'PRO' }
    start.mockReset()
    replace.mockReset()
    getPlans.mockReset().mockResolvedValue({ plans: SEATS })
  })

  it('is absent when pay first is off', () => {
    config.payFirst = false
    mountStart()
    expect(replace).toHaveBeenCalledWith('/register')
  })

  it('lets a visitor change the language of the page', () => {
    const page = mountStart()
    expect(page.get('[data-testid="btn-language-toggle"]').text()).toBe('EN')
  })

  it('opens the payment page for the chosen plan', async () => {
    start.mockResolvedValue({ success: true, checkoutUrl: 'https://checkout.stripe.test/s/1' })
    const assign = vi.fn()
    vi.stubGlobal('location', { ...window.location, assign })
    const page = mountStart()
    await flushPromises()
    await page.get('[data-testid="start-email"]').setValue('ada@example.com')
    await page.get('[data-testid="start-continue"]').trigger('submit')
    await flushPromises()

    expect(start).toHaveBeenCalledWith('ada@example.com', 'PRO', 'challenge')
    expect(assign).toHaveBeenCalledWith('https://checkout.stripe.test/s/1')
    vi.unstubAllGlobals()
  })

  it('names the seat by its code until the plan list is in, then as the server names it', async () => {
    getPlans.mockResolvedValue({ plans: [{ ...listed('PRO', 50), name: 'PRO seat' }] })
    const page = mountStart()
    expect(page.get('h1').text()).toBe('Start with PRO')

    await flushPromises()
    expect(page.get('h1').text()).toBe('Start with PRO seat')
    expect(page.get('[data-testid="plan-PRO"]').text()).toContain('€50.00 / month')
  })

  it('names and prices the plan in the address when only the address changes', async () => {
    getPlans.mockResolvedValue({
      plans: [
        { ...listed('EDU', 10), name: 'EDU seat' },
        { ...listed('CORE', 30), name: 'CORE seat' },
      ],
    })
    current.route.query = { plan: 'EDU' }
    const page = mountStart()
    await flushPromises()
    expect(page.get('h1').text()).toBe('Start with EDU seat')

    current.route.query = { plan: 'CORE' }
    await flushPromises()

    expect(page.get('h1').text()).toBe('Start with CORE seat')
    expect(pickedPlan(page)).toBe('CORE')
    expect(getPlans).toHaveBeenCalledTimes(1)
  })

  it('says on each card what the plan includes', async () => {
    current.route.query = {}
    getPlans.mockResolvedValue({
      plans: [
        seatWith('EDU', 10, 3, ['GPT-6 Luna']),
        seatWith('CORE', 30, 10, ['GPT-6.2 Sol', 'Claude Sonnet 5.5', 'GPT-6 Luna']),
        seatWith('PRO', 50, 20, [
          'Claude Opus 5.5',
          'GPT-6.3 Astra',
          'GPT-6.2 Sol',
          'Claude Sonnet 5.5',
          'GPT-6 Luna',
        ]),
      ],
    })
    const page = mountStart()
    await flushPromises()

    const lines = (id: string) =>
      page
        .get(`[data-testid="plan-${id}"]`)
        .findAll('[data-testid="plan-line"]')
        .map((line) => line.text())
    expect(lines('EDU')).toEqual([
      '€3.00 of usage included every month',
      'Frontier models: GPT-6 Luna',
    ])
    expect(lines('CORE')).toEqual([
      '€10.00 of usage included every month',
      'Frontier models: GPT-6.2 Sol, Claude Sonnet 5.5, and GPT-6 Luna',
    ])
    expect(lines('PRO')).toEqual([
      '€20.00 of usage included every month',
      'Frontier models: Claude Opus 5.5, GPT-6.3 Astra, GPT-6.2 Sol, and 2 more',
    ])
    expect(page.text()).toContain(
      'Every plan: open models such as Mistral, Qwen and DeepSeek, chat, API keys and the apps for iPhone and Android.'
    )
  })

  it('keeps the code as the name when the plan list does not come', async () => {
    getPlans.mockRejectedValue(new Error('offline'))
    const page = mountStart()
    await flushPromises()

    expect(page.get('h1').text()).toBe('Start with PRO')
    expect(page.find('[data-testid="start-email"]').exists()).toBe(true)
  })

  it('lists the plans that are for sale when the plan of the link is not', async () => {
    current.route.query = { plan: 'TEAM' }
    const page = mountStart()
    await flushPromises()

    expect(page.get('h1').text()).toBe('That plan is not available.')
    expect(page.find('[data-testid="start-email"]').exists()).toBe(false)
    expect(offeredPlans(page)).toEqual(['EDU', 'CORE', 'PRO'])
    expect(pickedPlan(page)).toBeNull()
  })

  it('lists them too when the link names no plan', async () => {
    current.route.query = {}
    const page = mountStart()
    await flushPromises()

    expect(page.get('h1').text()).toBe('Choose your plan')
    expect(offeredPlans(page)).toEqual(['EDU', 'CORE', 'PRO'])
  })

  it('lists them for a plan that is no plan at all', async () => {
    current.route.query = { plan: 'gold' }
    const page = mountStart()
    await flushPromises()

    expect(page.get('h1').text()).toBe('That plan is not available.')
    expect(offeredPlans(page)).toEqual(['EDU', 'CORE', 'PRO'])
  })

  it('leaves out a plan that only an app store sells', async () => {
    current.route.query = {}
    getPlans.mockResolvedValue({ plans: [...SEATS, listed('TEAM', 49.95, null)] })
    const page = mountStart()
    await flushPromises()

    expect(offeredPlans(page)).toEqual(['EDU', 'CORE', 'PRO'])
  })

  it('names a listed plan as the server names it', async () => {
    current.route.query = {}
    getPlans.mockResolvedValue({ plans: [{ ...listed('EDU', 10), name: 'EDU seat' }] })
    const page = mountStart()
    await flushPromises()

    expect(page.get('[data-testid="plan-EDU"]').text()).toContain('EDU seat')
    expect(page.get('[data-testid="plan-EDU"]').text()).toContain('€10.00 / month')
  })

  it('shows the form on the same page once a person picks a plan', async () => {
    current.route.query = { ref: 'partner' }
    const page = mountStart()
    await flushPromises()
    expect(page.find('[data-testid="start-email"]').exists()).toBe(false)

    // A pick writes the plan into the address and keeps the rest of it.
    await page.get('[data-testid="plan-EDU"]').trigger('click')
    expect(replace).toHaveBeenCalledWith({
      path: '/start',
      query: { ref: 'partner', plan: 'EDU', cancelled: undefined },
    })
    current.route.query = { ref: 'partner', plan: 'EDU' }
    await flushPromises()

    expect(page.get('h1').text()).toBe('Start with EDU')
    expect(page.find('[data-testid="start-email"]').exists()).toBe(true)
    expect(offeredPlans(page)).toEqual(['EDU', 'CORE', 'PRO'])
    expect(pickedPlan(page)).toBe('EDU')
  })

  it('offers the register page when nothing is for sale', async () => {
    current.route.query = { plan: 'TEAM' }
    getPlans.mockResolvedValue({ plans: [] })
    const page = mountStart()
    await flushPromises()

    expect(offeredPlans(page)).toEqual([])
    const register = page.findAllComponents(RouterLinkStub).map((link) => link.props('to'))
    expect(register).toEqual(['/register'])
  })

  it('does not offer the payment page inside the native app', () => {
    native.app = true
    const next = vi.fn()
    payFirstStartGuard({} as never, {} as never, next)
    expect(next).toHaveBeenCalledWith('/register')
    native.app = false
  })
})

describe('Welcome page', () => {
  beforeEach(() => {
    current.route.query = { plan: 'PRO', session_id: 'cs_test_1' }
    getPlans.mockReset().mockResolvedValue({ plans: [] })
    claim.mockReset()
    replace.mockReset()
    handleOAuthCallback.mockReset().mockResolvedValue(true)
    getCurrentUser.mockReset().mockResolvedValue(null)
    refreshToken.mockReset().mockResolvedValue(false)
    refreshUser.mockReset().mockResolvedValue(undefined)
  })

  /** The answer of the claim for a payment Stripe has confirmed. */
  function confirmed(status: 'ready' | 'existing', signedIn: boolean) {
    return { status, plan: 'PRO', email: 'ada@example.com', signedIn, success: true }
  }

  it('signs the buyer in and opens the chat by itself', async () => {
    vi.useFakeTimers()
    claim.mockResolvedValue(confirmed('ready', true))
    const page = mount(WelcomeView)
    await flushPromises()

    // The browser that paid was never signed in and holds no session hint:
    // the session is taken over by the step that asks the server anyway.
    expect(handleOAuthCallback).toHaveBeenCalledTimes(1)
    expect(page.get('[data-testid="welcome-status"]').text()).toContain('Your PRO plan is active.')
    expect(page.get('[data-testid="welcome-continuing"]').text()).toContain(
      'Your chat opens in a moment.'
    )
    expect(replace).not.toHaveBeenCalled()

    await vi.advanceTimersByTimeAsync(1500)
    expect(replace).toHaveBeenCalledWith('/')
    page.unmount()
    vi.useRealTimers()
  })

  it('points to the mailed link when the session cannot be taken over', async () => {
    handleOAuthCallback.mockResolvedValue(false)
    claim.mockResolvedValue(confirmed('ready', true))
    const page = mount(WelcomeView)
    await flushPromises()

    expect(page.get('[data-testid="welcome-status"]').text()).toContain(
      'Open the sign-in link we sent to ada@example.com'
    )
    expect(page.find('[data-testid="welcome-to-chat"]').exists()).toBe(false)
    expect(replace).not.toHaveBeenCalled()
  })

  it('lets someone through who is already signed in with the address that paid', async () => {
    // Like the real one: without a session hint it asks the server only when
    // given retries. A buyer whose first visit left no hint has the cookies.
    getCurrentUser.mockImplementation(async (retries = 0) =>
      retries > 0 ? { id: 7, email: 'Ada@Example.com' } : null
    )
    claim.mockResolvedValue(confirmed('ready', false))
    const page = mount(WelcomeView)
    await flushPromises()

    expect(page.get('[data-testid="welcome-status"]').text()).toContain('Your PRO plan is active.')
    expect(refreshUser).toHaveBeenCalledTimes(1)
    expect(handleOAuthCallback).not.toHaveBeenCalled()
    page.unmount()
  })

  it('renews an expired session with the refresh cookie before falling back', async () => {
    // No hint and an expired access token: the first ask finds nobody, the
    // refresh cookie still works, and the second ask finds the buyer.
    let renewed = false
    refreshToken.mockImplementation(async () => (renewed = true))
    getCurrentUser.mockImplementation(async (retries = 0) =>
      retries > 0 && renewed ? { id: 7, email: 'ada@example.com' } : null
    )
    claim.mockResolvedValue(confirmed('ready', false))
    const page = mount(WelcomeView)
    await flushPromises()

    expect(refreshToken).toHaveBeenCalledTimes(1)
    expect(page.get('[data-testid="welcome-status"]').text()).toContain('Your PRO plan is active.')
    page.unmount()
  })

  it('does not let another signed-in account through', async () => {
    getCurrentUser.mockResolvedValue({ id: 8, email: 'bob@example.com' })
    claim.mockResolvedValue(confirmed('existing', false))
    const page = mount(WelcomeView)
    await flushPromises()

    expect(page.get('[data-testid="welcome-status"]').text()).toContain(
      'This email already has a Synaplan account.'
    )
    expect(refreshUser).not.toHaveBeenCalled()
    expect(page.find('[data-testid="welcome-to-chat"]').exists()).toBe(false)
  })

  it('says the plan is active once the payment is confirmed', async () => {
    vi.useFakeTimers()
    claim.mockResolvedValueOnce({
      status: 'pending',
      plan: 'PRO',
      email: 'ada@example.com',
      signedIn: false,
      success: true,
    })
    claim.mockResolvedValueOnce({
      status: 'ready',
      plan: 'PRO',
      email: 'ada@example.com',
      signedIn: true,
      success: true,
    })
    const page = mount(WelcomeView)
    await flushPromises()
    expect(page.get('[data-testid="welcome-status"]').text()).toContain(
      'Setting up your PRO account'
    )

    await vi.advanceTimersByTimeAsync(2000)
    await flushPromises()
    expect(page.get('[data-testid="welcome-status"]').text()).toContain('Your PRO plan is active.')
    expect(page.find('[data-testid="welcome-to-chat"]').exists()).toBe(true)
    vi.useRealTimers()
  })

  it('names the plan as the server names it, and never by a word made from its code', async () => {
    getPlans.mockResolvedValue({ plans: [{ id: 'EDU', name: 'EDU' }] })
    claim.mockResolvedValue({
      status: 'ready',
      plan: 'EDU',
      email: 'ada@example.com',
      signedIn: true,
      success: true,
    })
    const page = mount(WelcomeView)
    await flushPromises()

    const text = page.get('[data-testid="welcome-status"]').text()
    expect(text).toContain('Your EDU plan is active.')
    expect(text).not.toContain('Edu')
    claim.mockReset()
  })

  it('does not claim the payment went through while it is still unconfirmed', async () => {
    vi.useFakeTimers()
    claim.mockResolvedValue({
      status: 'pending',
      plan: 'PRO',
      email: 'ada@example.com',
      signedIn: false,
      success: true,
    })
    const page = mount(WelcomeView)
    for (let i = 0; i < 6; i++) {
      await flushPromises()
      await vi.advanceTimersByTimeAsync(2000)
    }
    await flushPromises()
    const text = page.get('[data-testid="welcome-status"]').text()
    expect(text).toContain('not had confirmation')
    expect(text).not.toContain('went through')
    vi.useRealTimers()
  })
})
