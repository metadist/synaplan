/**
 * The app has no refresh cookie. A chat stream that meets an expired access
 * token must renew it the way every other request does: the stored refresh
 * token in the body, the new Bearer token out of the answer. chatApi's own
 * cookie refresh sent neither, so a stream after a long time in the
 * background failed until some other request happened to refresh.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const device = vi.hoisted(() => ({
  refreshToken: null as string | null,
  accessToken: null as string | null,
  setNativeTokens: vi.fn(async () => undefined),
  clearNativeTokens: vi.fn(async () => undefined),
}))

vi.mock('@/services/api/nativeRuntime', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/nativeRuntime')>()),
  isNativeApp: () => true,
  getNativeApiBaseUrl: () => 'https://synaplan.example.test',
}))

vi.mock('@/services/api/nativeAuth', () => ({
  getNativeAccessToken: () => device.accessToken,
  getNativeRefreshToken: () => device.refreshToken,
  hasNativeTokens: () => null !== device.refreshToken,
  nativeSessionUnknown: () => false,
  loadNativeTokens: vi.fn(async () => undefined),
  setNativeTokens: device.setNativeTokens,
  clearNativeTokens: device.clearNativeTokens,
}))

import { refreshAccessToken } from '@/services/api/chatApi'

describe('chatApi.refreshAccessToken in the app', () => {
  let fetchSpy: ReturnType<typeof vi.spyOn>

  function answerRefresh(response: Response): void {
    fetchSpy.mockImplementation(((url: RequestInfo | URL) =>
      Promise.resolve(
        String(url).includes('/api/v1/auth/refresh') ? response : new Response('', { status: 404 })
      )) as typeof fetch)
  }

  function refreshRequests(): RequestInit[] {
    return (fetchSpy.mock.calls as unknown as [string, RequestInit][])
      .filter(([url]) => String(url).includes('/api/v1/auth/refresh'))
      .map(([, init]) => init)
  }

  beforeEach(() => {
    device.refreshToken = 'stored-refresh-token'
    device.accessToken = 'expired-access-token'
    device.setNativeTokens.mockClear()
    device.clearNativeTokens.mockClear()
    fetchSpy = vi.spyOn(globalThis, 'fetch')
  })

  afterEach(() => {
    fetchSpy.mockRestore()
  })

  it('sends the stored refresh token in the body and keeps the new Bearer token', async () => {
    const tokens = { accessToken: 'new-access-token', refreshToken: 'stored-refresh-token' }
    answerRefresh(
      new Response(JSON.stringify({ success: true, tokens }), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
      })
    )

    expect(await refreshAccessToken()).toBe(true)

    const [request] = refreshRequests()
    expect(request.method).toBe('POST')
    expect(JSON.parse(String(request.body))).toEqual({
      refreshToken: 'stored-refresh-token',
      // Names the account being viewed while an administrator impersonates.
      accessToken: 'expired-access-token',
    })
    expect(device.setNativeTokens).toHaveBeenCalledWith(tokens)
  })

  it('asks nothing when the app holds no refresh token', async () => {
    device.refreshToken = null
    answerRefresh(new Response('', { status: 500 }))

    expect(await refreshAccessToken()).toBe(false)
    expect(refreshRequests()).toHaveLength(0)
  })

  it('keeps the tokens when something in between answers with its own 403', async () => {
    answerRefresh(new Response('<html>Forbidden</html>', { status: 403 }))

    expect(await refreshAccessToken()).toBe(false)
    expect(device.clearNativeTokens).not.toHaveBeenCalled()
  })

  it('drops the tokens when Synaplan ends the session', async () => {
    answerRefresh(
      new Response(JSON.stringify({ error: 'expired', code: 'INVALID_REFRESH_TOKEN' }), {
        status: 401,
        headers: { 'Content-Type': 'application/json' },
      })
    )

    expect(await refreshAccessToken()).toBe(false)
    expect(device.clearNativeTokens).toHaveBeenCalledTimes(1)
  })

  /** Answer the refresh after `meanwhile` has run, as a slow network would. */
  function answerRefreshAfter(meanwhile: () => void, response: Response): void {
    fetchSpy.mockImplementation((async (url: RequestInfo | URL) => {
      if (!String(url).includes('/api/v1/auth/refresh')) return new Response('', { status: 404 })
      meanwhile()
      return response
    }) as typeof fetch)
  }

  it('does not bring a session back whose refresh is answered after the sign-out', async () => {
    const tokens = { accessToken: 'new-access-token', refreshToken: 'stored-refresh-token' }
    answerRefreshAfter(
      () => {
        device.refreshToken = null
      },
      new Response(JSON.stringify({ success: true, tokens }), { status: 200 })
    )

    expect(await refreshAccessToken()).toBe(false)
    expect(device.setNativeTokens).not.toHaveBeenCalled()
  })

  it('does not go back to the account just left when its refresh is answered late', async () => {
    const tokens = { accessToken: 'access-token-of-the-viewed-account' }
    answerRefreshAfter(
      () => {
        device.accessToken = 'access-token-of-the-administrator'
      },
      new Response(JSON.stringify({ success: true, tokens }), { status: 200 })
    )

    expect(await refreshAccessToken()).toBe(true)
    expect(device.setNativeTokens).not.toHaveBeenCalled()
  })

  it('leaves a newer sign-in alone when the refresh of the session before it is refused', async () => {
    answerRefreshAfter(
      () => {
        device.refreshToken = 'refresh-token-of-the-new-sign-in'
      },
      new Response(JSON.stringify({ error: 'expired', code: 'INVALID_REFRESH_TOKEN' }), {
        status: 401,
      })
    )

    expect(await refreshAccessToken()).toBe(true)
    expect(device.clearNativeTokens).not.toHaveBeenCalled()
  })
})
