import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const getToken = vi.fn(async () => 'challenge-token')
const prepare = vi.fn()
let challengeEnabled = true
const startNativeOAuth = vi.fn()
const startNativeAppleSignIn = vi.fn(async () => ({ success: true }))
const handleOAuthCallback = vi.fn(async () => true)
let native = true
let platform = 'android'

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ appBaseUrl: 'https://app.example' }),
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ handleOAuthCallback }),
}))
vi.mock('@/services/api/nativeRuntime', () => ({
  isNativeApp: () => native,
  getNativePlatform: () => platform,
}))
vi.mock('@/services/api/nativeOAuth', () => ({
  startNativeOAuth: (...args: unknown[]) => startNativeOAuth(...args),
}))
vi.mock('@/services/api/nativeAppleAuth', () => ({
  startNativeAppleSignIn: () => startNativeAppleSignIn(),
}))
vi.mock('@/utils/pendingAuthRedirect', () => ({ setPendingRedirect: vi.fn() }))
vi.mock('@/composables/useSignupChallenge', () => ({
  useSignupChallenge: () => ({
    getToken,
    isEnabled: challengeEnabled,
    provider: 'turnstile',
    prepare,
  }),
}))
vi.mock('vue-i18n', () => ({
  useI18n: () => ({ locale: { value: 'en' }, t: (key: string) => key }),
}))

import { useSocialAuth } from '@/composables/useSocialAuth'
import { captureReferralClick, forgetReferralClick } from '@/utils/referralClick'

describe('useSocialAuth native human check', () => {
  beforeEach(() => {
    getToken.mockReset()
    getToken.mockResolvedValue('challenge-token')
    challengeEnabled = true
    startNativeOAuth.mockReset()
    startNativeOAuth.mockResolvedValue({ success: true })
    startNativeAppleSignIn.mockReset()
    startNativeAppleSignIn.mockResolvedValue({ success: true })
    handleOAuthCallback.mockClear()
    native = true
    platform = 'android'
  })

  it('solves the human check before opening the system browser', async () => {
    const auth = useSocialAuth()

    await expect(auth.signInWith('github')).resolves.toBe(true)

    expect(getToken).toHaveBeenCalledWith('signup')
    expect(startNativeOAuth).toHaveBeenCalledWith('github', 'challenge-token')
    expect(startNativeAppleSignIn).not.toHaveBeenCalled()
  })

  it('does not open the browser when the human check produces no token', async () => {
    getToken.mockResolvedValue('')
    const auth = useSocialAuth()

    await expect(auth.signInWith('google')).resolves.toBe(false)

    expect(auth.error.value).toBe('auth.signupBlocked.challengeFailed')
    expect(startNativeOAuth).not.toHaveBeenCalled()
    expect(auth.busy.value).toBe(false)
  })

  it('says in the interface language that a sign-in did not work', async () => {
    const auth = useSocialAuth()

    startNativeOAuth.mockResolvedValue({ success: false })
    await expect(auth.signInWith('github')).resolves.toBe(false)
    expect(auth.error.value).toBe('auth.signupBlocked.loginFailed')

    startNativeOAuth.mockResolvedValue({ success: true })
    handleOAuthCallback.mockResolvedValueOnce(false)
    await expect(auth.signInWith('github')).resolves.toBe(false)
    expect(auth.error.value).toBe('auth.signupBlocked.loginFailed')
  })

  it.each([
    ['Failed to authenticate with Google', undefined, 'auth.signupBlocked.loginFailed'],
    ['Could not open the browser', undefined, 'auth.signupBlocked.loginFailed'],
    ['Network error', undefined, 'auth.signupBlocked.network'],
    ['server_busy', undefined, 'auth.signupBlocked.busy'],
    ['This account is suspended.', 'account_suspended', 'auth.signupBlocked.suspended'],
    ['Sign-in was refused.', 'oidc_not_authorized', 'auth.oidcNotAuthorized'],
    ['Sign-in failed.', 'something_new', 'auth.signupBlocked.loginFailed'],
  ])('never shows the English reason "%s" (code %s)', async (error, errorCode, sentence) => {
    const log = vi.spyOn(console, 'error').mockImplementation(() => {})
    startNativeOAuth.mockResolvedValue({ success: false, error, errorCode })
    const auth = useSocialAuth()

    await expect(auth.signInWith('google')).resolves.toBe(false)

    expect(auth.error.value).toBe(sentence)
    expect(log).toHaveBeenCalledWith('Native sign-in failed:', errorCode, error)
    log.mockRestore()
  })

  it('leaves the iOS Apple sheet on its signed-token path', async () => {
    platform = 'ios'
    const auth = useSocialAuth()

    await expect(auth.signInWith('apple')).resolves.toBe(true)

    expect(getToken).not.toHaveBeenCalled()
    expect(startNativeAppleSignIn).toHaveBeenCalledOnce()
    expect(startNativeOAuth).not.toHaveBeenCalled()
  })
})

describe('useSocialAuth web redirect', () => {
  const original = window.location

  beforeEach(() => {
    native = false
    getToken.mockReset()
    getToken.mockResolvedValue('challenge-token')
    Object.defineProperty(window, 'location', {
      configurable: true,
      value: { href: 'https://app.example/register' },
    })
  })

  afterEach(() => {
    Object.defineProperty(window, 'location', { configurable: true, value: original })
    forgetReferralClick()
  })

  it('carries the referral click id of this visit to the OAuth start', async () => {
    captureReferralClick(
      { href: 'https://app.example/register?dub_id=Rk4jQnU2tV9xLb1A' },
      { state: null, replaceState: vi.fn() }
    )

    await expect(useSocialAuth().signInWith('google')).resolves.toBe(false)

    const url = new URL(window.location.href)
    expect(url.pathname).toBe('/api/v1/auth/google/login')
    expect(url.searchParams.get('referralClickId')).toBe('Rk4jQnU2tV9xLb1A')
    expect(url.searchParams.get('challenge')).toBe('challenge-token')
  })

  it('sends no referral field when the visit came without one', async () => {
    await useSocialAuth().signInWith('github')

    expect(new URL(window.location.href).searchParams.has('referralClickId')).toBe(false)
  })
})

describe('useSocialAuth provider list', () => {
  beforeEach(() => {
    prepare.mockClear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  const serve = (providers: unknown[]) =>
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ json: async () => ({ providers }) }))

  it('starts the human check while the providers show, so the click does not wait', async () => {
    serve([{ id: 'google', name: 'Google', enabled: true, icon: 'google' }])
    const auth = useSocialAuth()

    await auth.loadProviders()

    expect(auth.providers.value).toHaveLength(1)
    expect(prepare).toHaveBeenCalledWith('signup')
  })

  it('keeps sign-in partners apart from the other providers', async () => {
    serve([
      { id: 'keycloak', name: 'SSO', enabled: true, icon: 'keycloak' },
      { id: 'partner/alpha', name: 'Alpha School', enabled: true, icon: 'key', custom_label: true },
    ])
    const auth = useSocialAuth()

    await auth.loadProviders()

    expect(auth.providers.value.map((p) => p.id)).toEqual(['keycloak'])
    expect(auth.partners.value.map((p) => p.id)).toEqual(['partner/alpha'])
  })

  it('starts the human check when only a sign-in partner can be clicked', async () => {
    serve([{ id: 'partner/alpha', name: 'Alpha School', enabled: true, icon: 'key' }])
    const auth = useSocialAuth()

    await auth.loadProviders()

    expect(auth.providers.value).toHaveLength(0)
    expect(prepare).toHaveBeenCalledWith('signup')
  })

  it('starts no check when there is no provider to click', async () => {
    serve([])

    await useSocialAuth().loadProviders()

    expect(prepare).not.toHaveBeenCalled()
  })
})
