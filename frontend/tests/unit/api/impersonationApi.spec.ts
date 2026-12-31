/**
 * "View as user" on the web swaps cookies. The app has none: it presents its
 * own tokens, takes one access token from the answer, and never replaces the
 * administrator's refresh token.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const device = vi.hoisted(() => ({
  native: true,
  setNativeTokens: vi.fn(async () => undefined),
}))

vi.mock('@/services/api/httpClient', () => ({
  getApiBaseUrl: () => 'https://synaplan.example.test',
}))
vi.mock('@/services/api/nativeRuntime', () => ({ isNativeApp: () => device.native }))
vi.mock('@/services/api/nativeAuth', () => ({
  getNativeAccessToken: () => 'admin-access',
  getNativeRefreshToken: () => 'admin-refresh',
  setNativeTokens: device.setNativeTokens,
}))

import { impersonationApi } from '@/services/api/impersonationApi'

const admin = { id: 1, email: 'admin@example.com', level: 'ADMIN' }
const target = { id: 7, email: 'user@example.com', level: 'PRO' }
const tokens = { accessToken: 'new-access', tokenType: 'Bearer', expiresIn: 300 }

const calls = [
  {
    name: 'start',
    run: () => impersonationApi.start(7),
    path: '/api/v1/admin/impersonate/7',
    body: { success: true, user: target, impersonator: admin },
  },
  {
    name: 'stop',
    run: () => impersonationApi.stop(),
    path: '/api/v1/admin/impersonate/exit',
    body: { success: true, user: admin },
  },
]

describe.each(calls)('impersonationApi.$name', ({ run, path, body }) => {
  let fetchSpy: ReturnType<typeof vi.spyOn>

  function answer(payload: unknown, status = 200): void {
    fetchSpy.mockResolvedValue(new Response(JSON.stringify(payload), { status }))
  }

  function sent(): [string, RequestInit] {
    return fetchSpy.mock.calls[0] as unknown as [string, RequestInit]
  }

  beforeEach(() => {
    device.native = true
    device.setNativeTokens.mockClear()
    fetchSpy = vi.spyOn(globalThis, 'fetch')
  })

  afterEach(() => {
    fetchSpy.mockRestore()
  })

  it('sends the tokens of the app and no cookie, and keeps only the new access token', async () => {
    answer({ ...body, tokens })

    expect((await run()).success).toBe(true)

    const [url, init] = sent()
    expect(url).toBe(`https://synaplan.example.test${path}`)
    expect(init.credentials).toBe('omit')
    expect(new Headers(init.headers).get('Authorization')).toBe('Bearer admin-access')
    expect(JSON.parse(String(init.body))).toEqual({ refreshToken: 'admin-refresh' })
    expect(device.setNativeTokens).toHaveBeenCalledExactlyOnceWith({ accessToken: 'new-access' })
  })

  it('fails in the app when the answer has no token', async () => {
    answer(body)

    expect((await run()).success).toBe(false)
    expect(device.setNativeTokens).not.toHaveBeenCalled()
  })

  it('keeps the tokens and reports the reason when the server refuses', async () => {
    answer({ error: 'Not allowed' }, 403)

    expect(await run()).toEqual({ success: false, status: 403, error: 'Not allowed' })
    expect(device.setNativeTokens).not.toHaveBeenCalled()
  })

  it('sends the cookie and nothing else on the web', async () => {
    device.native = false
    answer(body)

    expect((await run()).success).toBe(true)
    expect(sent()[1]).toEqual({ method: 'POST', credentials: 'include' })
    expect(device.setNativeTokens).not.toHaveBeenCalled()
  })
})
