import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const native = vi.hoisted(() => ({
  listeners: {} as Record<string, (event: { url: string }) => void>,
  open: vi.fn(),
}))
const listen = (name: string, listener: (event: { url: string }) => void) => {
  native.listeners[name] = listener
  return Promise.resolve({ remove: vi.fn(async () => undefined) })
}

vi.mock('@capacitor/app', () => ({
  App: { addListener: (...args: Parameters<typeof listen>) => listen(...args) },
}))
vi.mock('@capacitor/browser', () => ({
  Browser: {
    open: native.open,
    close: vi.fn(async () => undefined),
    addListener: (...args: Parameters<typeof listen>) => listen(...args),
  },
}))
vi.mock('@/i18n', () => ({ i18n: { global: { locale: { value: 'en' } } } }))
vi.mock('@/services/api/nativeRuntime', () => ({
  getNativeApiBaseUrl: () => 'https://api.example',
}))
vi.mock('@/services/api/nativeAuth', () => ({ setNativeTokens: vi.fn() }))

import { nativeProviderLoginUrl, startNativeOAuth } from '@/services/api/nativeOAuth'
import { oauthErrorText } from '@/utils/oauthErrorMessage'

describe('nativeProviderLoginUrl', () => {
  it('sends the human-check token and keeps native as the return-path flag', () => {
    const url = new URL(
      nativeProviderLoginUrl('https://api.example', 'github', 'de', 'challenge-token')
    )

    expect(url.origin + url.pathname).toBe('https://api.example/api/v1/auth/github/login')
    expect(url.searchParams.get('native')).toBe('1')
    expect(url.searchParams.get('language')).toBe('de')
    expect(url.searchParams.get('challenge')).toBe('challenge-token')
  })

  it('omits the challenge when the instance has no human check', () => {
    const url = new URL(nativeProviderLoginUrl('https://api.example', 'google', 'en'))

    expect(url.searchParams.get('native')).toBe('1')
    expect(url.searchParams.has('challenge')).toBe(false)
  })
})

describe('startNativeOAuth failures', () => {
  const t = (key: string, named?: Record<string, unknown>) =>
    named ? `${key} ${JSON.stringify(named)}` : key

  beforeEach(() => {
    native.open.mockReset().mockResolvedValue(undefined)
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  /** Runs the sign-in and lets the provider come back with this deep link. */
  async function comeBack(query: string) {
    const result = startNativeOAuth('keycloak')
    native.listeners.appUrlOpen({ url: `com.synaplan.app://oauth/callback?${query}` })
    return result
  }

  it('passes on the code and the refused permission of the server', async () => {
    const result = await comeBack(
      'error=The+provider+refused+groups&error_code=oidc_invalid_scope&scope=groups'
    )

    expect(oauthErrorText(t, result)).toBe('auth.oidcInvalidScope {"scope":"groups"}')
  })

  it('tells a lost connection apart from a refused exchange', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')))
    expect(oauthErrorText(t, await comeBack('handoff=abc'))).toBe('auth.signupBlocked.network')

    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false }))
    const refused = await comeBack('handoff=abc')
    expect(refused.success).toBe(false)
    expect(oauthErrorText(t, refused)).toBeNull()
  })

  it('fails without a sentence of its own when no browser opens', async () => {
    native.open.mockRejectedValue(new Error('no browser'))

    const result = await startNativeOAuth('google')

    expect(result.success).toBe(false)
    expect(result.cancelled).toBeUndefined()
    expect(oauthErrorText(t, result)).toBeNull()
  })
})
