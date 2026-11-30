import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createI18n } from 'vue-i18n'
import { ref } from 'vue'

const createPairingCode = vi.fn()
const desktopEnabled = ref(true)
const isAuthenticated = ref(true)
const isPro = ref(true)
const emailVerified = ref<boolean | undefined>(true)
const account = ref({ id: 1, email: 'demo@synaplan.com' })
const signupEnabled = ref(true)
const logout = vi.fn()
const refreshUser = vi.fn()
const setPendingRedirect = vi.fn()
const rememberDesktopConnect = vi.fn()
const forgetDesktopConnect = vi.fn()

vi.mock('@/services/api/desktopApi', () => ({
  desktopApi: { createPairingCode: () => createPairingCode() },
}))

vi.mock('@/services/api/httpClient', () => {
  class ApiError extends Error {
    constructor(
      public readonly status: number,
      message: string
    ) {
      super(message)
    }
  }
  return { ApiError }
})

vi.mock('@/composables/useDesktopAgentFeature', () => ({
  isDesktopAgentEnabled: () => desktopEnabled.value,
}))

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
    logout,
    refreshUser,
  }),
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({
    get auth() {
      return { registrationEnabled: signupEnabled.value, signupPaused: false }
    },
  }),
}))

vi.mock('@/utils/pendingAuthRedirect', () => ({
  setPendingRedirect: (path: string) => setPendingRedirect(path),
}))

vi.mock('@/desktop-connect/resume', () => ({
  rememberDesktopConnect: (path: string) => rememberDesktopConnect(path),
  forgetDesktopConnect: () => forgetDesktopConnect(),
}))

import DesktopConnectView from '@/views/DesktopConnectView.vue'
import { ApiError } from '@/services/api/httpClient'
import { HANDOVER_GRACE_MS } from '@/desktop-connect/useDesktopConnect'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'

const en = loadAllMessages('en')
const copy = (en.config as { desktop: { connect: Record<string, string> } }).desktop.connect

const STATE = 'b'.repeat(64)
const PAGE = `/connect/desktop?port=50123&state=${STATE}&name=Jan%27s%20laptop`
const assign = vi.fn()
const mounted: Array<{ unmount: () => void }> = []

async function mountAt(path: string) {
  setActivePinia(createPinia())
  const stub = (id: string) => ({ template: `<div data-testid="${id}" />` })
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/connect/desktop', name: 'desktop-connect', component: DesktopConnectView },
      { path: '/login', name: 'login', component: stub('login') },
      { path: '/register', name: 'register', component: stub('register') },
      { path: '/subscription', name: 'subscription', component: stub('subscription') },
    ],
  })
  await router.push(path)
  await router.isReady()
  const i18n = createI18n({
    legacy: false,
    locale: 'en',
    messages: { en: asI18nSchema({ config: en.config }) },
  })
  const wrapper = mount(DesktopConnectView, { global: { plugins: [router, i18n] } })
  mounted.push(wrapper)
  await flushPromises()
  return { wrapper, router }
}

const find = (wrapper: Awaited<ReturnType<typeof mountAt>>['wrapper'], id: string) =>
  wrapper.find(`[data-testid="${id}"]`)

describe('DesktopConnectView', () => {
  beforeEach(() => {
    desktopEnabled.value = true
    isAuthenticated.value = true
    isPro.value = true
    emailVerified.value = true
    account.value = { id: 1, email: 'demo@synaplan.com' }
    signupEnabled.value = true
    createPairingCode.mockReset().mockResolvedValue({ code: 'AB3K7Q2M', expiresAt: 0 })
    logout.mockReset().mockResolvedValue(undefined)
    refreshUser.mockReset().mockResolvedValue(undefined)
    setPendingRedirect.mockReset()
    rememberDesktopConnect.mockReset()
    forgetDesktopConnect.mockReset()
    assign.mockReset()
    vi.stubGlobal('location', { ...window.location, assign })
  })

  afterEach(() => {
    mounted.splice(0).forEach((wrapper) => wrapper.unmount())
    vi.useRealTimers()
    vi.unstubAllGlobals()
  })

  describe('a request that did not come from the app', () => {
    it.each([
      ['without a state', '/connect/desktop?port=50123'],
      ['without a port', `/connect/desktop?state=${STATE}`],
      ['with a host in the port', `/connect/desktop?port=8080%40evil.example&state=${STATE}`],
    ])('is refused %s', async (_label, path) => {
      const { wrapper } = await mountAt(path)

      expect(find(wrapper, 'error-message').text()).toContain(copy.errorInvalid)
      expect(find(wrapper, 'btn-retry').exists()).toBe(false)
      expect(find(wrapper, 'btn-connect').exists()).toBe(false)
      expect(createPairingCode).not.toHaveBeenCalled()
    })

    it('says so when Synaplan Desktop is switched off here', async () => {
      desktopEnabled.value = false
      const { wrapper } = await mountAt(PAGE)

      expect(find(wrapper, 'error-message').text()).toContain(copy.errorDisabled)
      expect(find(wrapper, 'btn-connect').exists()).toBe(false)
    })
  })

  describe('a visitor who is not signed in', () => {
    beforeEach(() => {
      isAuthenticated.value = false
    })

    it('is offered sign-in and comes back to this page afterwards', async () => {
      const { wrapper, router } = await mountAt(PAGE)
      expect(find(wrapper, 'section-signed-out').exists()).toBe(true)

      await find(wrapper, 'btn-sign-in').trigger('click')
      await flushPromises()

      expect(router.currentRoute.value.path).toBe('/login')
      expect(router.currentRoute.value.query.redirect).toBe(PAGE)
      expect(setPendingRedirect).toHaveBeenCalledWith(PAGE)
    })

    it('keeps the way back for a sign-in in the tab a confirmation mail opens', async () => {
      const { wrapper } = await mountAt(PAGE)
      expect(rememberDesktopConnect).not.toHaveBeenCalled()

      await find(wrapper, 'btn-create-account').trigger('click')
      await flushPromises()

      expect(rememberDesktopConnect).toHaveBeenCalledWith(PAGE)
      expect(forgetDesktopConnect).not.toHaveBeenCalled()
    })

    it('can create an account on the way', async () => {
      const { wrapper, router } = await mountAt(PAGE)

      await find(wrapper, 'btn-create-account').trigger('click')
      await flushPromises()

      expect(router.currentRoute.value.path).toBe('/register')
      expect(router.currentRoute.value.query.redirect).toBe(PAGE)
      expect(setPendingRedirect).toHaveBeenCalledWith(PAGE)
    })

    it('is not offered an account where sign-up is closed', async () => {
      signupEnabled.value = false
      const { wrapper } = await mountAt(PAGE)

      expect(find(wrapper, 'btn-sign-in').exists()).toBe(true)
      expect(find(wrapper, 'btn-create-account').exists()).toBe(false)
    })

    it('continues when the person signs in in another tab', async () => {
      const { wrapper } = await mountAt(PAGE)

      isAuthenticated.value = true
      await flushPromises()

      expect(find(wrapper, 'section-ready').exists()).toBe(true)
    })
  })

  describe('an account that may not have a key yet', () => {
    it('is led to the plans in a new tab and keeps this page', async () => {
      isPro.value = false
      const { wrapper } = await mountAt(PAGE)

      expect(find(wrapper, 'notice-plan').text()).toContain(copy.planTitle)
      expect(find(wrapper, 'btn-connect').exists()).toBe(false)
      const plans = find(wrapper, 'link-see-plans')
      expect(plans.attributes('href')).toBe('/subscription')
      expect(plans.attributes('target')).toBe('_blank')
      expect(createPairingCode).not.toHaveBeenCalled()
    })

    it('is told to confirm its address first', async () => {
      emailVerified.value = false
      const { wrapper } = await mountAt(PAGE)

      expect(find(wrapper, 'notice-unverified').text()).toContain('demo@synaplan.com')
      expect(find(wrapper, 'link-see-plans').exists()).toBe(false)
      expect(find(wrapper, 'btn-connect').exists()).toBe(false)
    })

    it('treats an account without that field as confirmed', async () => {
      emailVerified.value = undefined
      const { wrapper } = await mountAt(PAGE)

      expect(find(wrapper, 'section-ready').exists()).toBe(true)
    })

    it('continues by itself when the person comes back with a plan', async () => {
      isPro.value = false
      refreshUser.mockImplementation(async () => {
        isPro.value = true
      })
      const { wrapper } = await mountAt(PAGE)
      expect(find(wrapper, 'section-blocked').exists()).toBe(true)

      document.dispatchEvent(new Event('visibilitychange'))
      await flushPromises()

      expect(refreshUser).toHaveBeenCalledTimes(1)
      expect(find(wrapper, 'section-ready').exists()).toBe(true)
    })

    it('stops listening for the tab once the page is left', async () => {
      isPro.value = false
      const { wrapper } = await mountAt(PAGE)
      wrapper.unmount()

      document.dispatchEvent(new Event('visibilitychange'))
      await flushPromises()

      expect(refreshUser).not.toHaveBeenCalled()
    })

    it('checks again on request and stays put while nothing changed', async () => {
      isPro.value = false
      const { wrapper } = await mountAt(PAGE)

      await find(wrapper, 'btn-check-again').trigger('click')
      await flushPromises()

      expect(refreshUser).toHaveBeenCalledTimes(1)
      expect(find(wrapper, 'section-blocked').exists()).toBe(true)
    })
  })

  describe('an account that may connect', () => {
    it('names the computer and the account, and asks before doing anything', async () => {
      const { wrapper } = await mountAt(PAGE)

      expect(find(wrapper, 'text-computer').text()).toBe("Jan's laptop")
      expect(find(wrapper, 'text-account').text()).toBe('demo@synaplan.com')
      expect(find(wrapper, 'section-ready').text()).toContain(copy.onlyFromApp)
      expect(createPairingCode).not.toHaveBeenCalled()
      expect(assign).not.toHaveBeenCalled()
    })

    it('drops the note for another tab, because the person is here', async () => {
      await mountAt(PAGE)

      expect(forgetDesktopConnect).toHaveBeenCalled()
    })

    it('falls back to "this computer" when the app sent no name', async () => {
      const { wrapper } = await mountAt(`/connect/desktop?port=50123&state=${STATE}`)

      expect(find(wrapper, 'text-computer').text()).toBe(copy.thisComputer)
    })

    it('carries a pairing code to the app on this computer', async () => {
      const { wrapper } = await mountAt(PAGE)

      await find(wrapper, 'btn-connect').trigger('click')
      await flushPromises()

      expect(createPairingCode).toHaveBeenCalledTimes(1)
      expect(assign).toHaveBeenCalledTimes(1)
      expect(assign).toHaveBeenCalledWith(
        `http://127.0.0.1:50123/callback?code=AB3K7Q2M&state=${STATE}`
      )
      expect(find(wrapper, 'section-busy').text()).toContain(copy.handingOver)
    })

    it('sends the browser nowhere when the person left before the code arrived', async () => {
      vi.useFakeTimers()
      let arrive!: (value: { code: string; expiresAt: number }) => void
      createPairingCode.mockReturnValueOnce(
        new Promise((resolve) => {
          arrive = resolve
        })
      )
      const { wrapper } = await mountAt(PAGE)
      await find(wrapper, 'btn-connect').trigger('click')
      wrapper.unmount()

      arrive({ code: 'AB3K7Q2M', expiresAt: 0 })
      await flushPromises()
      vi.advanceTimersByTime(HANDOVER_GRACE_MS)

      expect(assign).not.toHaveBeenCalled()
    })

    it('reports nothing when the code fails after the person left', async () => {
      let refuse!: (reason: unknown) => void
      createPairingCode.mockReturnValueOnce(
        new Promise((_resolve, reject) => {
          refuse = reject
        })
      )
      const { wrapper } = await mountAt(PAGE)
      await find(wrapper, 'btn-connect').trigger('click')
      wrapper.unmount()

      refuse(new ApiError(429, 'slow down'))
      await flushPromises()

      expect(assign).not.toHaveBeenCalled()
    })

    describe('when the account changes while a code is on its way', () => {
      /** A code request whose answer the test hands over when it chooses to. */
      function slowCode() {
        let arrive!: (value: { code: string; expiresAt: number }) => void
        createPairingCode.mockReturnValueOnce(
          new Promise((resolve) => {
            arrive = resolve
          })
        )
        return () => arrive({ code: 'AB3K7Q2M', expiresAt: 0 })
      }

      it('does not connect the app to the account that was signed in before', async () => {
        const arrive = slowCode()
        const { wrapper } = await mountAt(PAGE)
        await find(wrapper, 'btn-connect').trigger('click')

        account.value = { id: 2, email: 'other@synaplan.com' }
        await flushPromises()
        arrive()
        await flushPromises()

        expect(assign).not.toHaveBeenCalled()
        // The other account is asked on its own.
        expect(find(wrapper, 'text-account').text()).toBe('other@synaplan.com')
        expect(find(wrapper, 'btn-connect').exists()).toBe(true)
      })

      it('does not connect the app after the person signed out', async () => {
        const arrive = slowCode()
        const { wrapper } = await mountAt(PAGE)
        await find(wrapper, 'btn-connect').trigger('click')

        isAuthenticated.value = false
        await flushPromises()
        expect(find(wrapper, 'section-signed-out').exists()).toBe(true)
        arrive()
        await flushPromises()

        expect(assign).not.toHaveBeenCalled()
        expect(find(wrapper, 'section-signed-out').exists()).toBe(true)
      })

      it('stops waiting for the app once another account is here', async () => {
        vi.useFakeTimers()
        const { wrapper } = await mountAt(PAGE)
        await find(wrapper, 'btn-connect').trigger('click')
        await flushPromises()
        expect(assign).toHaveBeenCalledTimes(1)

        account.value = { id: 2, email: 'other@synaplan.com' }
        await flushPromises()
        vi.advanceTimersByTime(HANDOVER_GRACE_MS)
        await flushPromises()

        expect(find(wrapper, 'error-message').exists()).toBe(false)
        expect(find(wrapper, 'text-account').text()).toBe('other@synaplan.com')
      })
    })

    describe('when only the query changes', () => {
      const OTHER = `/connect/desktop?port=50999&state=${'c'.repeat(64)}&name=Other%20box`

      it('reads the new request instead of keeping the old verdict', async () => {
        const { wrapper, router } = await mountAt('/connect/desktop?port=50123')
        expect(find(wrapper, 'error-message').text()).toContain(copy.errorInvalid)

        await router.push(PAGE)
        await flushPromises()

        expect(find(wrapper, 'section-ready').exists()).toBe(true)
        expect(find(wrapper, 'text-computer').text()).toBe("Jan's laptop")
      })

      it('refuses a request that turned invalid', async () => {
        const { wrapper, router } = await mountAt(PAGE)

        await router.push('/connect/desktop?port=80')
        await flushPromises()

        expect(find(wrapper, 'error-message').text()).toContain(copy.errorInvalid)
        expect(find(wrapper, 'btn-connect').exists()).toBe(false)
      })

      it('drops a code that was asked for the request before', async () => {
        let arrive!: (value: { code: string; expiresAt: number }) => void
        createPairingCode.mockReturnValueOnce(
          new Promise((resolve) => {
            arrive = resolve
          })
        )
        const { wrapper, router } = await mountAt(PAGE)
        await find(wrapper, 'btn-connect').trigger('click')

        await router.push(OTHER)
        await flushPromises()
        arrive({ code: 'AB3K7Q2M', expiresAt: 0 })
        await flushPromises()

        expect(assign).not.toHaveBeenCalled()
        expect(find(wrapper, 'text-computer').text()).toBe('Other box')
      })

      it('stops waiting for the answer to the request before', async () => {
        vi.useFakeTimers()
        const { wrapper, router } = await mountAt(PAGE)
        await find(wrapper, 'btn-connect').trigger('click')
        await flushPromises()
        expect(assign).toHaveBeenCalledTimes(1)

        await router.push(OTHER)
        await flushPromises()
        vi.advanceTimersByTime(HANDOVER_GRACE_MS)
        await flushPromises()

        expect(find(wrapper, 'section-ready').exists()).toBe(true)
        expect(find(wrapper, 'error-message').exists()).toBe(false)
      })
    })

    it('says so when the app never takes the code', async () => {
      vi.useFakeTimers()
      const { wrapper } = await mountAt(PAGE)

      await find(wrapper, 'btn-connect').trigger('click')
      await flushPromises()
      vi.advanceTimersByTime(HANDOVER_GRACE_MS)
      await flushPromises()

      expect(find(wrapper, 'error-message').text()).toContain(copy.errorNoAnswer)
      expect(find(wrapper, 'btn-retry').exists()).toBe(true)
    })

    it('lets the person try again after too many codes', async () => {
      createPairingCode.mockRejectedValueOnce(new ApiError(429, 'slow down'))
      const { wrapper } = await mountAt(PAGE)

      await find(wrapper, 'btn-connect').trigger('click')
      await flushPromises()
      expect(find(wrapper, 'error-message').text()).toContain(copy.errorTooMany)
      expect(assign).not.toHaveBeenCalled()

      await find(wrapper, 'btn-retry').trigger('click')
      await flushPromises()
      await find(wrapper, 'btn-connect').trigger('click')
      await flushPromises()

      expect(assign).toHaveBeenCalledTimes(1)
    })

    it('reports a code that could not be made', async () => {
      createPairingCode.mockRejectedValueOnce(new Error('network'))
      const { wrapper } = await mountAt(PAGE)

      await find(wrapper, 'btn-connect').trigger('click')
      await flushPromises()

      expect(find(wrapper, 'error-message').text()).toContain(copy.errorCode)
      expect(find(wrapper, 'btn-retry').exists()).toBe(true)
    })

    it('does not offer a retry when the server has the feature off', async () => {
      createPairingCode.mockRejectedValueOnce(new ApiError(404, 'off'))
      const { wrapper } = await mountAt(PAGE)

      await find(wrapper, 'btn-connect').trigger('click')
      await flushPromises()

      expect(find(wrapper, 'error-message').text()).toContain(copy.errorDisabled)
      expect(find(wrapper, 'btn-retry').exists()).toBe(false)
    })

    it('lets someone else sign in and come back here', async () => {
      const { wrapper, router } = await mountAt(PAGE)

      await find(wrapper, 'btn-not-you').trigger('click')
      await flushPromises()

      expect(logout).toHaveBeenCalledTimes(1)
      expect(setPendingRedirect).toHaveBeenCalledWith(PAGE)
      expect(router.currentRoute.value.path).toBe('/login')
      expect(router.currentRoute.value.query.redirect).toBe(PAGE)
    })
  })
})
