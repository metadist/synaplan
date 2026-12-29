import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'

const config = {
  auth: { registrationEnabled: true, signupPaused: false },
  branding: { name: 'Synaplan', homepageUrl: 'https://synaplan.com', showPoweredBy: false },
  setup: { demoLoginHint: false },
  billing: { enabled: false },
  appBaseUrl: '',
}

vi.mock('@/stores/config', () => ({ useConfigStore: () => config }))
vi.mock('@/services/api/nativeRuntime', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/api/nativeRuntime')>()
  return {
    ...actual,
    isNativeApp: () => false,
    getNativePlatform: () => 'web',
  }
})
vi.mock('@/services/api/nativeServer', () => ({
  isNativeServerControlAvailable: () => false,
  openNativeServerOverlay: vi.fn(),
}))
vi.mock('@/services/api/nativeOAuth', () => ({ startNativeOAuth: vi.fn() }))
vi.mock('@/services/api/nativeAppleAuth', () => ({ startNativeAppleSignIn: vi.fn() }))
vi.mock('@/composables/useSignupChallenge', () => ({
  useSignupChallenge: () => ({
    getToken: vi.fn(async () => ''),
    isEnabled: false,
    provider: null,
    prepare: vi.fn(),
  }),
}))
const authState = vi.hoisted(() => ({
  error: { value: '' },
  errorCode: { value: null as string | null },
  login: vi.fn(),
}))

vi.mock('@/composables/useAuth', () => ({
  useAuth: () => ({
    login: (...args: unknown[]) => authState.login(...args),
    error: authState.error,
    errorCode: authState.errorCode,
    loading: { value: false },
    clearError: vi.fn(),
  }),
}))
vi.mock('@/composables/useTheme', () => ({
  useTheme: () => ({ theme: { value: 'light' }, setTheme: vi.fn() }),
}))
vi.mock('@/composables/useBrandLogo', () => ({
  useBrandLogo: () => ({ logoSrc: '', iconSrc: '' }),
}))

import LoginView from '@/views/LoginView.vue'
import { i18n } from '@/i18n'
import { rememberDesktopConnect, takeDesktopConnectResume } from '@/desktop-connect/resume'
import { setPendingRedirect } from '@/utils/pendingAuthRedirect'

let router: ReturnType<typeof createRouter>

async function mountView(path = '/login') {
  router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { template: '<div />' } },
      { path: '/login', name: 'login', component: { template: '<div />' } },
      { path: '/register', name: 'register', component: { template: '<div />' } },
      { path: '/forgot-password', name: 'forgot-password', component: { template: '<div />' } },
      { path: '/connect/desktop', component: { template: '<div />' } },
      { path: '/files', component: { template: '<div />' } },
    ],
  })
  await router.push(path)
  await router.isReady()
  return mount(LoginView, {
    global: {
      plugins: [router],
      stubs: {
        Icon: true,
        DemoLoginHint: true,
        RegistrationClosedHint: {
          template: '<p data-testid="login-registration-closed">closed</p>',
        },
      },
    },
  })
}

describe('LoginView registration closed', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    config.auth.registrationEnabled = true
    config.auth.signupPaused = false
    authState.error.value = ''
    authState.errorCode.value = null
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ json: async () => ({ providers: [] }) }))
  })

  it('tells a password manager which field is the account and which the password', async () => {
    const wrapper = await mountView()
    await flushPromises()

    expect(wrapper.find('#email').attributes()).toMatchObject({
      name: 'email',
      autocomplete: 'username',
    })
    expect(wrapper.find('#password').attributes()).toMatchObject({
      name: 'password',
      autocomplete: 'current-password',
    })
  })

  it('offers sign-up while self-registration is on', async () => {
    const wrapper = await mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="link-signup"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="login-registration-closed"]').exists()).toBe(false)
  })

  it('replaces sign-up with the closed notice when registration is off', async () => {
    config.auth.registrationEnabled = false
    const wrapper = await mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="link-signup"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="login-registration-closed"]').exists()).toBe(true)
    expect(wrapper.find('#email').exists()).toBe(true)
    expect(wrapper.find('#password').exists()).toBe(true)
  })

  it('keeps every social sign-in when registration is off or paused', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue({
        json: async () => ({
          providers: [
            { id: 'google', name: 'Google' },
            { id: 'github', name: 'GitHub' },
          ],
        }),
      })
    )

    config.auth.registrationEnabled = false
    const closed = await mountView()
    await flushPromises()
    expect(closed.find('[data-testid="btn-social-google"]').exists()).toBe(true)
    expect(closed.find('[data-testid="btn-social-github"]').exists()).toBe(true)
    expect(closed.find('[data-testid="link-signup"]').exists()).toBe(false)

    config.auth.registrationEnabled = true
    config.auth.signupPaused = true
    const paused = await mountView()
    await flushPromises()
    expect(paused.find('[data-testid="btn-social-google"]').exists()).toBe(true)
    expect(paused.find('[data-testid="btn-social-github"]').exists()).toBe(true)
    expect(paused.find('[data-testid="link-signup"]').exists()).toBe(false)
    expect(paused.find('#password').exists()).toBe(true)
  })
})

describe('LoginView unverified email', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ json: async () => ({ providers: [] }) }))
    authState.error.value = 'Email not verified'
    authState.errorCode.value = 'EMAIL_NOT_VERIFIED'
  })

  it('replaces the raw error with the way to confirm the address', async () => {
    const wrapper = await mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="alert-login-unverified"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="alert-login-error"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Email not verified')
  })
})

describe('LoginView in another language', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ json: async () => ({ providers: [] }) }))
    authState.error.value = ''
    authState.errorCode.value = null
    authState.login.mockReset()
    i18n.global.locale.value = 'de'
  })

  afterEach(() => {
    i18n.global.locale.value = 'en'
    authState.error.value = ''
    authState.errorCode.value = null
  })

  it('translates the answer to a wrong address or password', async () => {
    authState.error.value = 'Invalid credentials'
    authState.errorCode.value = 'INVALID_CREDENTIALS'
    const wrapper = await mountView()
    await flushPromises()

    const alert = wrapper.get('[data-testid="alert-login-error"]').text()
    expect(alert).toContain('Die E-Mail-Adresse oder das Passwort ist falsch.')
    expect(alert).not.toContain('Invalid credentials')
  })

  it('translates the hint at an address that is none, and drops it once it is one', async () => {
    const wrapper = await mountView()
    const email = wrapper.get('[data-testid="input-email"]')
    await email.setValue('abc')
    await email.trigger('blur')
    expect(wrapper.text()).toContain('Gib eine gültige E-Mail-Adresse ein.')

    await email.setValue('abc@example.com')
    await email.trigger('blur')
    expect(wrapper.text()).not.toContain('Gib eine gültige E-Mail-Adresse ein.')

    await email.setValue('abc')
    await wrapper.get('[data-testid="input-password"]').setValue('secret')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.text()).toContain('Gib eine gültige E-Mail-Adresse ein.')
    expect(authState.login).not.toHaveBeenCalled()
  })
})

describe('LoginView after sign-in', () => {
  const CONNECT = `/connect/desktop?port=50123&state=${'a'.repeat(64)}`

  async function signIn(path?: string) {
    const wrapper = await mountView(path)
    await flushPromises()
    await wrapper.find('#email').setValue('person@example.com')
    await wrapper.find('#password').setValue('a-password')
    await wrapper.find('form').trigger('submit')
    await flushPromises()
    await vi.advanceTimersByTimeAsync(500)
    await flushPromises()
  }

  beforeEach(() => {
    setActivePinia(createPinia())
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ json: async () => ({ providers: [] }) }))
    vi.useFakeTimers()
    localStorage.clear()
    sessionStorage.clear()
    authState.error.value = ''
    authState.errorCode.value = null
    authState.login.mockReset().mockResolvedValue(true)
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('lands on the start page when nothing is waiting', async () => {
    await signIn()

    expect(router.currentRoute.value.fullPath).toBe('/')
  })

  it('goes back to the connect page a new person left in another tab', async () => {
    rememberDesktopConnect(CONNECT)

    await signIn()

    expect(router.currentRoute.value.fullPath).toBe(CONNECT)
  })

  it('follows the redirect it was given before anything else', async () => {
    rememberDesktopConnect(CONNECT)

    await signIn('/login?redirect=/files')

    expect(router.currentRoute.value.fullPath).toBe('/files')
  })

  it('stays on the sign-in page when the sign-in fails', async () => {
    authState.login.mockResolvedValue(false)
    rememberDesktopConnect(CONNECT)

    await signIn()

    expect(router.currentRoute.value.path).toBe('/login')
  })
})

describe('LoginView social sign-in', () => {
  const CONNECT = `/connect/desktop?port=50123&state=${'a'.repeat(64)}`

  /** What the round trip to the provider will come back to. */
  function keptDestination(): string | null {
    const raw = sessionStorage.getItem('synaplan.pendingAuthRedirect')
    return raw ? (JSON.parse(raw) as { path: string }).path : null
  }

  async function pressGoogle(path?: string) {
    const wrapper = await mountView(path)
    await flushPromises()
    await wrapper.find('[data-testid="btn-social-google"]').trigger('click')
    await flushPromises()
  }

  beforeEach(() => {
    setActivePinia(createPinia())
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue({
        json: async () => ({ providers: [{ id: 'google', name: 'Google' }] }),
      })
    )
    vi.stubGlobal('location', { ...window.location, href: 'http://localhost/login' })
    localStorage.clear()
    sessionStorage.clear()
    authState.error.value = ''
    authState.errorCode.value = null
    config.auth.registrationEnabled = true
    config.auth.signupPaused = false
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('leaves for the provider', async () => {
    await pressGoogle()

    expect(window.location.href).toContain('/api/v1/auth/google/login')
    expect(keptDestination()).toBeNull()
  })

  it('keeps the connect page a new person left in another tab', async () => {
    rememberDesktopConnect(CONNECT)

    await pressGoogle()

    expect(keptDestination()).toBe(CONNECT)
  })

  it('keeps the redirect it was given before anything else', async () => {
    rememberDesktopConnect(CONNECT)

    await pressGoogle('/login?redirect=/files')

    expect(keptDestination()).toBe('/files')
    expect(takeDesktopConnectResume()).toBe(CONNECT)
  })

  it('keeps a destination this tab already had before the connect page', async () => {
    setPendingRedirect('/files')
    rememberDesktopConnect(CONNECT)

    await pressGoogle()

    expect(keptDestination()).toBe('/files')
    expect(takeDesktopConnectResume()).toBe(CONNECT)
  })
})

describe('LoginView sign-in partners', () => {
  const MAIN_AUTO = { id: 'keycloak', name: 'SSO', enabled: true, icon: 'key', auto_redirect: true }
  const ALPHA = {
    id: 'partner/alpha',
    name: 'Alpha School',
    enabled: true,
    icon: 'key',
    custom_label: true,
  }

  function serve(providers: unknown[]) {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ json: async () => ({ providers }) }))
  }

  beforeEach(() => {
    setActivePinia(createPinia())
    vi.stubGlobal('location', { ...window.location, href: 'http://localhost/login' })
    localStorage.clear()
    sessionStorage.clear()
    authState.error.value = ''
    authState.errorCode.value = null
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('lists a partner below the password form, apart from the other providers', async () => {
    serve([{ id: 'google', name: 'Google' }, ALPHA])

    const wrapper = await mountView()
    await flushPromises()

    const html = wrapper.html()
    expect(
      wrapper
        .find('[data-testid="section-social"] [data-testid="btn-social-partner/alpha"]')
        .exists()
    ).toBe(false)
    expect(html.indexOf('data-testid="btn-login"')).toBeLessThan(
      html.indexOf('btn-social-partner/alpha')
    )
  })

  it('still sends an auto-redirect install to its own sign-in, with or without listed partners', async () => {
    for (const providers of [[MAIN_AUTO], [MAIN_AUTO, ALPHA]]) {
      vi.stubGlobal('location', { ...window.location, href: 'http://localhost/login' })
      serve(providers)

      await mountView()
      await flushPromises()

      expect(window.location.href).toContain('/api/v1/auth/keycloak/login')
    }
  })

  it('offers the listed partners where the auto-redirect is held back after an expired session', async () => {
    serve([MAIN_AUTO, ALPHA])
    // A redirect just happened, so this visit shows the manual page.
    sessionStorage.setItem('synaplan_expired_autoredirect_at', String(Date.now()))

    const wrapper = await mountView('/login?reason=session_expired')
    await flushPromises()

    expect(window.location.href).toBe('http://localhost/login')
    const fallback = wrapper.get('[data-testid="section-oidc-session-expired"]')
    expect(fallback.find('[data-testid="btn-social-keycloak"]').exists()).toBe(true)
    await fallback.get('[data-testid="btn-social-partner/alpha"]').trigger('click')
    await flushPromises()
    expect(window.location.href).toContain('/api/v1/auth/partner/alpha/login')
  })
})
