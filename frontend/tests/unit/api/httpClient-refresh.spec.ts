/**
 * Regression tests for issue #204: token refresh must NOT hit the network
 * when no client-side session hint exists. A fresh visit (incognito,
 * cleared storage) should never produce the 401 cascade
 *
 *   POST /api/v1/auth/refresh → 401 → "Token refresh failed, logging out"
 *
 * even though no user has ever logged in on this browser.
 */
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { refreshAccessToken, beginAuthMutation, endAuthMutation } from '@/services/api/httpClient'
import { setSessionHint, clearSessionHint, hasSessionHint } from '@/services/sessionHint'

describe('httpClient.refreshAccessToken — session hint guard (#204)', () => {
  let fetchSpy: ReturnType<typeof vi.spyOn>

  beforeEach(() => {
    clearSessionHint()
    fetchSpy = vi.spyOn(globalThis, 'fetch')
  })

  afterEach(() => {
    fetchSpy.mockRestore()
    clearSessionHint()
  })

  function refreshCalls(): unknown[][] {
    return (fetchSpy.mock.calls as unknown as unknown[][]).filter((call) =>
      String(call[0]).includes('/api/v1/auth/refresh')
    )
  }

  function answerRefresh(status: number, body: unknown, contentType = 'application/json'): void {
    fetchSpy.mockImplementation(((url: RequestInfo | URL) => {
      if (String(url).includes('/api/v1/auth/refresh')) {
        return Promise.resolve(
          new Response('string' === typeof body ? body : JSON.stringify(body), {
            status,
            headers: { 'Content-Type': contentType },
          })
        )
      }
      return Promise.resolve(new Response('', { status: 404 }))
    }) as typeof fetch)
  }

  it('short-circuits without a network call when no session hint is set', async () => {
    clearSessionHint()

    const result = await refreshAccessToken()

    expect(result).toEqual({ success: false })
    expect(refreshCalls()).toHaveLength(0)
  })

  it('asks the server when the hint is missing, because the cookie may still be there', async () => {
    localStorage.removeItem('sh')
    vi.resetModules()
    const { refreshAccessToken: refreshUnknown } = await import('@/services/api/httpClient')
    answerRefresh(200, { success: true })

    const result = await refreshUnknown()

    expect(result.success).toBe(true)
    expect(refreshCalls()).toHaveLength(1)
  })

  it('does perform the refresh once a session hint is present', async () => {
    setSessionHint()

    fetchSpy.mockImplementation(((url: RequestInfo | URL) => {
      if (String(url).includes('/api/v1/auth/refresh')) {
        return Promise.resolve(
          new Response(JSON.stringify({ success: true }), {
            status: 200,
            headers: { 'Content-Type': 'application/json' },
          })
        )
      }
      return Promise.resolve(new Response('', { status: 404 }))
    }) as typeof fetch)

    const result = await refreshAccessToken()

    expect(result.success).toBe(true)
    expect(refreshCalls()).toHaveLength(1)
  })

  it('clears the session hint when the server rejects the refresh', async () => {
    setSessionHint()
    answerRefresh(401, {
      error: 'Invalid or expired refresh token',
      code: 'INVALID_REFRESH_TOKEN',
    })

    await refreshAccessToken()

    // Subsequent call must short-circuit without hitting the network again.
    fetchSpy.mockClear()
    const secondResult = await refreshAccessToken()

    expect(secondResult).toEqual({ success: false })
    expect(refreshCalls()).toHaveLength(0)
  })

  it('keeps the session hint when refresh returns 502 during a restart', async () => {
    setSessionHint()

    fetchSpy.mockImplementation(((url: RequestInfo | URL) => {
      if (String(url).includes('/api/v1/auth/refresh')) {
        return Promise.resolve(new Response('Bad Gateway', { status: 502 }))
      }
      return Promise.resolve(new Response('', { status: 404 }))
    }) as typeof fetch)

    const result = await refreshAccessToken()

    expect(result).toEqual({ success: false, transient: true })
    expect(hasSessionHint()).toBe(true)

    fetchSpy.mockClear()
    await refreshAccessToken()
    expect(refreshCalls()).toHaveLength(1)
  })

  it('clears the session hint when the account may no longer sign in (403 with a code)', async () => {
    setSessionHint()
    answerRefresh(403, { error: 'Account suspended', code: 'ACCOUNT_SUSPENDED' })

    const result = await refreshAccessToken()

    expect(result).toEqual({ success: false })
    expect(hasSessionHint()).toBe(false)
  })

  it('reports an ended sign-in at the partner as such', async () => {
    setSessionHint()
    answerRefresh(401, { error: 'Session expired', code: 'OIDC_SESSION_EXPIRED' })

    const result = await refreshAccessToken()

    expect(result).toEqual({ success: false, oidcSessionExpired: true })
    expect(hasSessionHint()).toBe(false)
  })

  // A proxy, a captive portal or a bot filter answers in the server's place.
  // Its 4xx says nothing about the session (F22 of the stay-signed-in plan).
  it.each([
    ['a 403 page of a filter in between', 403, '<html><body>Forbidden</body></html>', 'text/html'],
    ["a 401 without Synaplan's code", 401, { error: 'expired' }, 'application/json'],
    ['a 400 without a code', 400, { error: 'bad_request' }, 'application/json'],
    ['a 401 whose JSON is broken', 401, '{"code": "INVALID_REFR', 'application/json'],
  ])('keeps the session hint on %s', async (_label, status, body, contentType) => {
    setSessionHint()
    answerRefresh(status, body, contentType)

    const result = await refreshAccessToken()

    expect(result).toEqual({ success: false, transient: true })
    expect(hasSessionHint()).toBe(true)
  })

  it('keeps the session hint when refresh returns 429', async () => {
    setSessionHint()

    fetchSpy.mockImplementation(((url: RequestInfo | URL) => {
      if (String(url).includes('/api/v1/auth/refresh')) {
        return Promise.resolve(new Response('Too Many Requests', { status: 429 }))
      }
      return Promise.resolve(new Response('', { status: 404 }))
    }) as typeof fetch)

    const result = await refreshAccessToken()

    expect(result).toEqual({ success: false, transient: true })
    expect(hasSessionHint()).toBe(true)
  })

  it('keeps the session hint when refresh cannot reach the server', async () => {
    setSessionHint()
    fetchSpy.mockRejectedValue(new TypeError('Failed to fetch'))

    const result = await refreshAccessToken()

    expect(result).toEqual({ success: false, transient: true })
    expect(hasSessionHint()).toBe(true)
  })
})

describe('httpClient.refreshAccessToken — auth-mutation lock (impersonation swap)', () => {
  let fetchSpy: ReturnType<typeof vi.spyOn>

  beforeEach(() => {
    clearSessionHint()
    fetchSpy = vi.spyOn(globalThis, 'fetch')
    setSessionHint()
  })

  afterEach(() => {
    // Safety net: never leak an open lock into the next test.
    endAuthMutation()
    fetchSpy.mockRestore()
    clearSessionHint()
  })

  function refreshCalls(): unknown[][] {
    return (fetchSpy.mock.calls as unknown as unknown[][]).filter((call) =>
      String(call[0]).includes('/api/v1/auth/refresh')
    )
  }

  function mockRefresh(status: number): void {
    fetchSpy.mockImplementation(((url: RequestInfo | URL) => {
      if (String(url).includes('/api/v1/auth/refresh')) {
        return Promise.resolve(
          new Response(JSON.stringify(status === 200 ? { success: true } : { error: 'expired' }), {
            status,
            headers: { 'Content-Type': 'application/json' },
          })
        )
      }
      return Promise.resolve(new Response('', { status: 404 }))
    }) as typeof fetch)
  }

  it('parks a concurrent refresh while a swap is in flight, then performs a REAL refresh', async () => {
    mockRefresh(200)
    beginAuthMutation()

    const pending = refreshAccessToken()
    // While the lock is held the refresh must be parked, not fired.
    await Promise.resolve()
    expect(refreshCalls()).toHaveLength(0)

    endAuthMutation()
    const result = await pending

    expect(result.success).toBe(true)
    // A genuine network refresh happened against the now-stable post-swap cookie
    // (not a synthetic success).
    expect(refreshCalls()).toHaveLength(1)
  })

  it('propagates a post-swap refresh failure instead of faking success (prevents spurious logout)', async () => {
    mockRefresh(401)
    beginAuthMutation()

    const pending = refreshAccessToken()
    endAuthMutation()
    const result = await pending

    // Crucially NOT { success: true }: the caller must learn the refresh failed
    // so it can decide, rather than retrying straight into handleAuthFailure().
    expect(result.success).toBe(false)
    expect(refreshCalls()).toHaveLength(1)
  })

  it('bypassMutationLock refreshes immediately while the lock is held (no deadlock)', async () => {
    mockRefresh(200)
    beginAuthMutation()
    try {
      const result = await refreshAccessToken({ bypassMutationLock: true })
      expect(result.success).toBe(true)
      expect(refreshCalls()).toHaveLength(1)
    } finally {
      endAuthMutation()
    }
  })
})
