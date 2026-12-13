import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const { start, claim, replace, config } = vi.hoisted(() => ({
  start: vi.fn(),
  claim: vi.fn(),
  replace: vi.fn(),
  config: { payFirst: true },
}))

// The address can change while a page stays open, so the route is reactive.
const { route, FIRST_ADDRESS } = vi.hoisted(() => ({
  route: { current: { query: {} as Record<string, string> } },
  FIRST_ADDRESS: { plan: 'PRO', session_id: 'cs_test_1' },
}))

vi.mock('vue-router', async () => {
  const { reactive } = await import('vue')
  route.current = reactive({ query: { ...FIRST_ADDRESS } })
  return { useRoute: () => route.current, useRouter: () => ({ replace }) }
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

vi.mock('@/services/authService', () => ({
  authService: { getCurrentUser: vi.fn().mockResolvedValue({ id: 1 }) },
}))

vi.mock('@/services/sessionHint', () => ({ setSessionHint: vi.fn() }))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ refreshUser: vi.fn().mockResolvedValue(undefined) }),
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ reload: vi.fn().mockResolvedValue(undefined) }),
}))

import StartView from '@/views/StartView.vue'
import WelcomeView from '@/views/WelcomeView.vue'
import { payFirstStartGuard } from '@/router/payFirstRoutes'

describe('Start page', () => {
  beforeEach(() => {
    route.current.query = { ...FIRST_ADDRESS }
    config.payFirst = true
    start.mockReset()
    replace.mockReset()
    getPlans.mockReset().mockResolvedValue({ plans: [] })
  })

  it('is absent when pay first is off', () => {
    config.payFirst = false
    mount(StartView)
    expect(replace).toHaveBeenCalledWith('/register')
  })

  it('opens the payment page for the chosen plan', async () => {
    start.mockResolvedValue({ success: true, checkoutUrl: 'https://checkout.stripe.test/s/1' })
    const assign = vi.fn()
    vi.stubGlobal('location', { ...window.location, assign })
    const page = mount(StartView)
    await page.get('[data-testid="start-email"]').setValue('ada@example.com')
    await page.get('[data-testid="start-continue"]').trigger('submit')
    await flushPromises()

    expect(start).toHaveBeenCalledWith('ada@example.com', 'PRO', 'challenge')
    expect(assign).toHaveBeenCalledWith('https://checkout.stripe.test/s/1')
    vi.unstubAllGlobals()
  })

  it('names the seat by its code until the plan list is in, then as the server names it', async () => {
    getPlans.mockResolvedValue({
      plans: [{ id: 'PRO', name: 'PRO seat', price: 50, currency: 'EUR' }],
    })
    const page = mount(StartView)
    expect(page.get('h1').text()).toBe('Start with PRO')

    await flushPromises()
    expect(page.get('h1').text()).toBe('Start with PRO seat')
    expect(page.text()).toContain('50 EUR / month')
  })

  it('names and prices the plan in the address when only the address changes', async () => {
    getPlans.mockResolvedValue({
      plans: [
        { id: 'EDU', name: 'EDU seat', price: 10, currency: 'EUR' },
        { id: 'CORE', name: 'CORE seat', price: 30, currency: 'EUR' },
      ],
    })
    route.current.query = { plan: 'EDU' }
    const page = mount(StartView)
    await flushPromises()
    expect(page.get('h1').text()).toBe('Start with EDU seat')

    route.current.query = { plan: 'CORE' }
    await flushPromises()

    expect(page.get('h1').text()).toBe('Start with CORE seat')
    expect(page.text()).toContain('30 EUR / month')
    expect(page.text()).not.toContain('10 EUR')
    expect(getPlans).toHaveBeenCalledTimes(1)
  })

  it('keeps the code as the name when the plan list does not come', async () => {
    getPlans.mockRejectedValue(new Error('offline'))
    const page = mount(StartView)
    await flushPromises()

    expect(page.get('h1').text()).toBe('Start with PRO')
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
    getPlans.mockReset().mockResolvedValue({ plans: [] })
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
