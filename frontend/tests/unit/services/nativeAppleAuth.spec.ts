import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const authorize = vi.hoisted(() => vi.fn())

vi.mock('@capacitor-community/apple-sign-in', () => ({ SignInWithApple: { authorize } }))
vi.mock('@/i18n', () => ({ i18n: { global: { locale: { value: 'en' } } } }))
vi.mock('@/services/api/nativeRuntime', () => ({
  getNativeApiBaseUrl: () => 'https://api.example',
}))
vi.mock('@/services/api/nativeAuth', () => ({ setNativeTokens: vi.fn() }))

import { startNativeAppleSignIn } from '@/services/api/nativeAppleAuth'
import { oauthErrorText } from '@/utils/oauthErrorMessage'

const t = (key: string) => key

const answer = (body: unknown) =>
  vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, json: async () => body }))

describe('startNativeAppleSignIn failures', () => {
  beforeEach(() => {
    authorize.mockReset().mockResolvedValue({ response: { identityToken: 'token' } })
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('stays silent when the person closes the sheet', async () => {
    authorize.mockRejectedValue(new Error('The operation failed (1001).'))

    await expect(startNativeAppleSignIn()).resolves.toEqual({ success: false, cancelled: true })
  })

  it('names what the sign-in page can translate', async () => {
    answer({ error: 'This account is suspended.', code: 'ACCOUNT_SUSPENDED' })
    expect(oauthErrorText(t, await startNativeAppleSignIn())).toBe('auth.signupBlocked.suspended')

    answer({ error: 'server_busy' })
    expect(oauthErrorText(t, await startNativeAppleSignIn())).toBe('auth.signupBlocked.busy')

    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')))
    expect(oauthErrorText(t, await startNativeAppleSignIn())).toBe('auth.signupBlocked.network')
  })

  it('has no sentence of its own for the rest', async () => {
    answer({ error: 'Invalid identity token' })
    expect(oauthErrorText(t, await startNativeAppleSignIn())).toBeNull()

    authorize.mockRejectedValue(new Error('The operation failed (1000).'))
    expect(oauthErrorText(t, await startNativeAppleSignIn())).toBeNull()
  })
})
