import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createI18n } from 'vue-i18n'
import { ref } from 'vue'

const login = vi.fn()
const decideLogin = vi.fn()
const isAuthenticated = ref(true)
const isPro = ref(true)
const emailVerified = ref<boolean | undefined>(true)
const account = ref({ id: 1, email: 'demo@synaplan.com' })
const refreshUser = vi.fn()
const setPendingRedirect = vi.fn()
const rememberDesktopConnect = vi.fn()

vi.mock('@/services/api/codingClientApi', () => ({
  codingClientApi: {
    login: (code: string) => login(code),
    decideLogin: (code: string, approve: boolean, sameNetwork: boolean | null) =>
      decideLogin(code, approve, sameNetwork),
  },
}))

vi.mock('@/services/api/httpClient', () => {
  class ApiError extends Error {
    constructor(
      public readonly status: number,
      message: string,
      public readonly code?: string
    ) {
      super(message)
    }
  }
  return { ApiError }
})

vi.mock('@/stores/auth', () => ({
  authReady: Promise.resolve(),
  useAuthStore: () => ({
    get isAuthenticated() {
      return isAuthenticated.value
    },
    get isPro() {
      return isPro.value
    },
    get user() {
      return isAuthenticated.value ? { ...account.value, emailVerified: emailVerified.value } : null
    },
    logout: vi.fn(),
    refreshUser,
  }),
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ auth: { registrationEnabled: true, signupPaused: false } }),
}))

vi.mock('@/utils/pendingAuthRedirect', () => ({
  setPendingRedirect: (path: string) => setPendingRedirect(path),
}))

vi.mock('@/desktop-connect/resume', () => ({
  rememberDesktopConnect: (path: string) => rememberDesktopConnect(path),
  forgetDesktopConnect: vi.fn(),
}))

import CodingConnectView from '@/views/CodingConnectView.vue'
import { ApiError } from '@/services/api/httpClient'
import { COLLECT_POLL_MS } from '@/coding-connect/useCodingConnect'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'

const en = loadAllMessages('en')
const copy = (en.apps as { kiloCode: { login: Record<string, string> } }).kiloCode.login

const CODE = '7K3MPQ9XWR2T'
const PAGE = `/connect/coding?code=${CODE}`
const mounted: Array<{ unmount: () => void }> = []

async function mountAt(path: string) {
  setActivePinia(createPinia())
  const stub = (id: string) => ({ template: `<div data-testid="${id}" />` })
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/connect/coding', component: CodingConnectView },
      { path: '/login', component: stub('login') },
      { path: '/register', component: stub('register') },
      { path: '/subscription', component: stub('subscription') },
    ],
  })
  await router.push(path)
  await router.isReady()
  const i18n = createI18n({
    legacy: false,
    locale: 'en',
    messages: { en: asI18nSchema({ apps: en.apps, common: en.common }) },
  })
  const wrapper = mount(CodingConnectView, { global: { plugins: [router, i18n] } })
  mounted.push(wrapper)
  await flushPromises()
  return { wrapper, router }
}

describe('CodingConnectView', () => {
  beforeEach(() => {
    isAuthenticated.value = true
    isPro.value = true
    emailVerified.value = true
    account.value = { id: 1, email: 'demo@synaplan.com' }
    login.mockReset().mockResolvedValue({ status: 'waiting', sameNetwork: true })
    decideLogin.mockReset().mockResolvedValue('approved')
    refreshUser.mockReset().mockResolvedValue(undefined)
    setPendingRedirect.mockReset()
    rememberDesktopConnect.mockReset()
  })

  afterEach(() => {
    mounted.splice(0).forEach((wrapper) => wrapper.unmount())
    vi.useRealTimers()
  })

  it('shows the code to compare, the account and the warning before it allows anything', async () => {
    const { wrapper } = await mountAt(PAGE)

    expect(wrapper.get('[data-testid="text-code"]').text()).toBe(CODE)
    expect(wrapper.get('[data-testid="text-account"]').text()).toContain('demo@synaplan.com')
    expect(wrapper.text()).toContain(copy.onlyYourself)
    expect(wrapper.find('[data-testid="notice-network"]').exists()).toBe(false)
    expect(decideLogin).not.toHaveBeenCalled()
  })

  it.each([
    ['another network', false, copy.otherNetwork],
    ['a network that cannot be told', null, copy.unknownNetwork],
  ])('says so when the terminal is in %s', async (_label, sameNetwork, notice) => {
    login.mockResolvedValue({ status: 'waiting', sameNetwork })
    const { wrapper } = await mountAt(PAGE)

    expect(wrapper.get('[data-testid="notice-network"]').text()).toBe(notice)
  })

  it('waits after Allow until the terminal has its key', async () => {
    vi.useFakeTimers()
    const { wrapper } = await mountAt(PAGE)
    login.mockResolvedValue({ status: 'approved', sameNetwork: true })

    await wrapper.get('[data-testid="btn-allow"]').trigger('click')
    await flushPromises()
    expect(decideLogin).toHaveBeenCalledWith(CODE, true, true)
    expect(wrapper.find('[data-testid="section-approved"]').exists()).toBe(true)

    login.mockResolvedValue({ status: 'connected', sameNetwork: null })
    await vi.advanceTimersByTimeAsync(COLLECT_POLL_MS)
    await flushPromises()
    expect(wrapper.get('[data-testid="section-connected"]').text()).toContain(copy.connectedTitle)
    expect(wrapper.get('[data-testid="text-start"]').text()).toBe('kilo')

    const asked = login.mock.calls.length
    await vi.advanceTimersByTimeAsync(COLLECT_POLL_MS * 3)
    expect(login).toHaveBeenCalledTimes(asked)
  })

  it('says it when the terminal left before it got its key', async () => {
    vi.useFakeTimers()
    const { wrapper } = await mountAt(PAGE)
    login.mockResolvedValue({ status: 'approved', sameNetwork: true })
    await wrapper.get('[data-testid="btn-allow"]').trigger('click')
    await flushPromises()

    login.mockResolvedValue({ status: 'expired', sameNetwork: null })
    await vi.advanceTimersByTimeAsync(COLLECT_POLL_MS)
    await flushPromises()
    expect(wrapper.get('[data-testid="notice-expired"]').text()).toContain(copy.expiredBody)
  })

  it('denies', async () => {
    const { wrapper } = await mountAt(PAGE)
    login.mockResolvedValue({ status: 'denied', sameNetwork: null })

    await wrapper.get('[data-testid="btn-deny"]').trigger('click')
    await flushPromises()

    expect(decideLogin).toHaveBeenCalledWith(CODE, false, true)
    expect(wrapper.get('[data-testid="notice-denied"]').text()).toContain(copy.deniedBody)
  })

  it.each([
    ['is missing', '/connect/coding'],
    ['is not one of ours', '/connect/coding?code=0000'],
  ])('asks for a new login when the code %s', async (_label, path) => {
    const { wrapper } = await mountAt(path)

    expect(wrapper.find('[data-testid="notice-expired"]').exists()).toBe(true)
    expect(login).not.toHaveBeenCalled()
  })

  it('shows where the login stands when someone decided meanwhile', async () => {
    const { wrapper } = await mountAt(PAGE)
    decideLogin.mockRejectedValue(new ApiError(404, 'unknown_code', 'unknown_code'))
    login.mockResolvedValue({ status: 'expired', sameNetwork: null })

    await wrapper.get('[data-testid="btn-allow"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="notice-expired"]').exists()).toBe(true)
  })

  it('shows where the terminal is before it allows one that moved', async () => {
    const { wrapper } = await mountAt(PAGE)
    expect(wrapper.find('[data-testid="notice-network"]').exists()).toBe(false)
    decideLogin.mockRejectedValueOnce(new ApiError(409, 'network_changed', 'network_changed'))
    login.mockResolvedValue({ status: 'waiting', sameNetwork: false })

    await wrapper.get('[data-testid="btn-allow"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="notice-network"]').text()).toBe(copy.otherNetwork)
    expect(wrapper.find('[data-testid="section-ready"]').exists()).toBe(true)

    await wrapper.get('[data-testid="btn-allow"]').trigger('click')
    await flushPromises()
    expect(decideLogin).toHaveBeenLastCalledWith(CODE, true, false)
  })

  it.each([
    [409, 'api_key_limit', copy.errorKeyLimit],
    [403, 'impersonation', copy.errorImpersonation],
    [403, 'API_SESSION_ENDED', copy.errorLoad],
    [500, undefined, copy.errorLoad],
  ])('explains a refusal with %i %s and offers another try', async (status, code, message) => {
    const { wrapper } = await mountAt(PAGE)
    decideLogin.mockRejectedValue(new ApiError(status, 'no', code))

    await wrapper.get('[data-testid="btn-allow"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="notice-error"]').text()).toContain(message)

    await wrapper.get('[data-testid="btn-retry"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="section-ready"]').exists()).toBe(true)
  })

  it('says it when the plan ended while the page was open', async () => {
    const { wrapper } = await mountAt(PAGE)
    decideLogin.mockRejectedValue(new ApiError(403, 'no', 'API_PLAN_REQUIRED'))
    refreshUser.mockImplementation(async () => {
      isPro.value = false
    })

    await wrapper.get('[data-testid="btn-allow"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="notice-plan"]').exists()).toBe(true)
  })

  it('leads through the sign-in and back to this page', async () => {
    isAuthenticated.value = false
    const { wrapper, router } = await mountAt(PAGE)
    expect(login).not.toHaveBeenCalled()

    await wrapper.get('[data-testid="btn-sign-in"]').trigger('click')
    await flushPromises()

    expect(setPendingRedirect).toHaveBeenCalledWith(PAGE)
    expect(rememberDesktopConnect).toHaveBeenCalledWith(PAGE)
    expect(router.currentRoute.value.path).toBe('/login')
    expect(router.currentRoute.value.query.redirect).toBe(PAGE)
  })

  it('continues by itself once the account has a plan', async () => {
    isPro.value = false
    const { wrapper } = await mountAt(PAGE)
    expect(wrapper.find('[data-testid="notice-plan"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="btn-allow"]').exists()).toBe(false)

    refreshUser.mockImplementation(async () => {
      isPro.value = true
    })
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()

    expect(wrapper.find('[data-testid="section-ready"]').exists()).toBe(true)
  })

  it('asks again when another account signs in', async () => {
    const { wrapper } = await mountAt(PAGE)
    login.mockClear()

    account.value = { id: 2, email: 'other@synaplan.com' }
    await flushPromises()

    expect(login).toHaveBeenCalledTimes(1)
    expect(wrapper.get('[data-testid="text-account"]').text()).toContain('other@synaplan.com')
  })
})
