/**
 * The session check has three answers: signed in, signed out, and "cannot
 * tell". Only Synaplan's own refusal is "signed out"; a missing hint, a dead
 * network, a 5xx or the page of something in between never is.
 *
 * `authService` keeps its state in the module, so every test loads it anew.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

type Reply = Response | Error

const USER = { id: 7, email: 'person@example.test', level: 'PRO' }

function json(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

const refused = (code: string, status = 401): Response => json(status, { error: code, code })

describe('authService.getCurrentUser — what the session check says', () => {
  let fetchSpy: ReturnType<typeof vi.spyOn>
  let calls: string[]

  /** Answers per endpoint, in the order they are asked for. */
  function serve(replies: { me?: Reply[]; refresh?: Reply[]; logout?: Reply[] }): void {
    fetchSpy.mockImplementation(((url: RequestInfo | URL) => {
      const target = String(url)
      const endpoint = (['refresh', 'me', 'logout'] as const).find((name) =>
        target.includes(`/api/v1/auth/${name}`)
      )
      calls.push(endpoint ?? target)
      const reply = endpoint ? replies[endpoint]?.shift() : undefined
      if (undefined === reply) {
        return Promise.resolve(new Response('', { status: 404 }))
      }
      return reply instanceof Error ? Promise.reject(reply) : Promise.resolve(reply)
    }) as typeof fetch)
  }

  /** What the n-th request carried besides its address. */
  function sent(n: number): { body: unknown; authorization: string | null } {
    const init = (fetchSpy.mock.calls as unknown as [string, RequestInit][])[n][1]
    return {
      body: 'string' === typeof init.body ? JSON.parse(init.body) : null,
      authorization: new Headers(init.headers).get('Authorization'),
    }
  }

  async function load() {
    vi.resetModules()
    const { authService } = await import('@/services/authService')
    const hint = await import('@/services/sessionHint')
    return { authService, hint, check: () => authService.getSessionCheck().value }
  }

  beforeEach(() => {
    localStorage.clear()
    calls = []
    fetchSpy = vi.spyOn(globalThis, 'fetch')
    vi.spyOn(console, 'error').mockImplementation(() => undefined)
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.doUnmock('@/services/api/nativeRuntime')
    vi.doUnmock('@/services/api/nativeAuth')
    localStorage.clear()
  })

  describe('in a browser whose hint is gone', () => {
    it('finds the session the cookie still holds: one refresh, then the user', async () => {
      const { authService, hint, check } = await load()
      serve({ refresh: [json(200, { success: true })], me: [json(200, { user: USER })] })

      const user = await authService.getCurrentUser()

      expect(user?.id).toBe(USER.id)
      expect(check()).toBe('signed-in')
      expect(hint.hasSessionHint()).toBe(true)
      expect(calls).toEqual(['refresh', 'me'])
    })

    it('learns from one refusal that nobody is signed in, and does not ask again', async () => {
      const { authService, hint, check } = await load()
      serve({ refresh: [refused('NO_REFRESH_TOKEN'), refused('NO_REFRESH_TOKEN')] })

      expect(await authService.getCurrentUser()).toBeNull()
      expect(check()).toBe('signed-out')
      expect(await authService.getCurrentUser()).toBeNull()

      // One request in all: no second probe, no /auth/me, no logout call.
      expect(calls).toEqual(['refresh'])
      expect(hint.hasSessionHint()).toBe(false)
    })

    it('writes the refusal down, so the next page load asks nothing', async () => {
      const first = await load()
      serve({ refresh: [refused('NO_REFRESH_TOKEN')] })
      await first.authService.getCurrentUser()
      calls = []

      const next = await load()
      next.authService.lookAheadForSession()

      expect(await next.authService.getCurrentUser()).toBeNull()
      expect(next.check()).toBe('signed-out')
      expect(calls).toEqual([])
    })

    it('writes nothing down while the question got no answer', async () => {
      const first = await load()
      serve({ refresh: [new Response('Bad Gateway', { status: 502 })] })
      await first.authService.getCurrentUser()

      expect(first.hint.sessionRuledOut()).toBe(false)
    })

    it('asks again later when the first question got no answer', async () => {
      const { authService, check } = await load()
      serve({
        refresh: [new TypeError('Failed to fetch'), json(200, { success: true })],
        me: [json(200, { user: USER })],
      })

      expect(await authService.getCurrentUser()).toBeNull()
      expect(check()).toBe('unreachable')

      expect((await authService.getCurrentUser())?.id).toBe(USER.id)
      expect(check()).toBe('signed-in')
      expect(calls).toEqual(['refresh', 'refresh', 'me'])
    })

    it('asks once when the look-ahead and the session check both want the answer', async () => {
      const { authService, check } = await load()
      let answer: (response: Response) => void = () => undefined
      fetchSpy.mockImplementation(((url: RequestInfo | URL) => {
        calls.push(String(url).includes('/api/v1/auth/refresh') ? 'refresh' : 'me')
        return String(url).includes('/api/v1/auth/refresh')
          ? new Promise<Response>((resolve) => {
              answer = resolve
            })
          : Promise.resolve(json(200, { user: USER }))
      }) as typeof fetch)

      authService.lookAheadForSession()
      const user = authService.getCurrentUser()
      await vi.waitFor(() => expect(calls).toEqual(['refresh']))
      answer(json(200, { success: true }))

      expect((await user)?.id).toBe(USER.id)
      expect(check()).toBe('signed-in')
      expect(calls).toEqual(['refresh', 'me'])
    })

    it('does not ask a second time when the look-ahead was refused before the session check', async () => {
      const { authService, check } = await load()
      serve({ refresh: [refused('NO_REFRESH_TOKEN')] })

      authService.lookAheadForSession()
      await vi.waitFor(() => expect(calls).toEqual(['refresh']))
      await new Promise((resolve) => setTimeout(resolve, 0))

      expect(await authService.getCurrentUser()).toBeNull()
      expect(check()).toBe('signed-out')
      expect(calls).toEqual(['refresh'])
    })

    it('trusts a sign-in that finished while its question was still on the way', async () => {
      const { authService, hint, check } = await load()
      fetchSpy.mockImplementation(((url: RequestInfo | URL) => {
        if (String(url).includes('/api/v1/auth/refresh')) {
          // The form was faster than the answer to the question asked before it.
          hint.setSessionHint()
          return Promise.resolve(refused('NO_REFRESH_TOKEN'))
        }
        return Promise.resolve(json(200, { user: USER }))
      }) as typeof fetch)

      expect((await authService.getCurrentUser())?.id).toBe(USER.id)
      expect(check()).toBe('signed-in')
      expect(hint.hasSessionHint()).toBe(true)
    })

    it('is signed in after the form, although the question before it was refused', async () => {
      const { authService, check } = await load()
      serve({ refresh: [refused('NO_REFRESH_TOKEN')] })
      await authService.getCurrentUser()
      expect(check()).toBe('signed-out')

      fetchSpy.mockImplementation((() =>
        Promise.resolve(json(200, { success: true, user: USER }))) as typeof fetch)
      expect((await authService.login('person@example.test', 'not-a-real-password')).success).toBe(
        true
      )
      expect(check()).toBe('signed-in')
    })
  })

  describe('signing out in a browser', () => {
    async function signedIn() {
      const loaded = await load()
      serve({ refresh: [json(200, { success: true })], me: [json(200, { user: USER })] })
      await loaded.authService.getCurrentUser()
      calls = []
      return loaded
    }

    /** The next page load: does it ask the server, and who does it find? */
    async function nextPageLoad() {
      calls = []
      const next = await load()
      const user = await next.authService.getCurrentUser()
      return { user, check: next.check() }
    }

    it('asks the server once and stays signed out on the next page load', async () => {
      const { authService, check } = await signedIn()
      serve({ logout: [json(200, { success: true })] })

      expect(await authService.logout()).toBe('ended')

      expect(calls).toEqual(['logout'])
      // The browser's session travels as a cookie: no token in the request.
      expect(sent(0)).toEqual({ body: null, authorization: null })
      expect(check()).toBe('signed-out')
      expect(await nextPageLoad()).toEqual({ user: null, check: 'signed-out' })
      expect(calls).toEqual([])
    })

    it('renews an expired access cookie so the server can end the session', async () => {
      const { authService } = await signedIn()
      // The tab sat idle for more than five minutes: logout itself needs a session.
      serve({
        logout: [json(401, { error: 'Authentication failed' }), json(200, { success: true })],
        refresh: [json(200, { success: true })],
      })

      expect(await authService.logout()).toBe('ended')

      expect(calls).toEqual(['logout', 'refresh', 'logout'])
    })

    it('counts a session the server has ended already as signed out there', async () => {
      const { authService } = await signedIn()
      serve({
        logout: [json(401, { error: 'Authentication failed' })],
        refresh: [refused('INVALID_REFRESH_TOKEN')],
      })

      expect(await authService.logout()).toBe('ended')

      expect(calls).toEqual(['logout', 'refresh'])
    })

    it('stays signed out here when the server could not be told', async () => {
      const { authService, check } = await signedIn()
      // The refresh cookie outlives this sign-out. The browser must not use it.
      serve({
        logout: [json(401, { error: 'Authentication failed' })],
        refresh: [new Response('Bad Gateway', { status: 502 }), json(200, { success: true })],
        me: [json(200, { user: USER })],
      })

      // The caller hears of it, so the person can be told.
      expect(await authService.logout()).toBe('unconfirmed')

      expect(calls).toEqual(['logout', 'refresh'])
      expect(check()).toBe('signed-out')
      expect(authService.getUser().value).toBeNull()
      expect(await nextPageLoad()).toEqual({ user: null, check: 'signed-out' })
      expect(calls).toEqual([])
    })

    it('stays signed out when the network is gone', async () => {
      const { authService } = await signedIn()
      serve({ logout: [new TypeError('Failed to fetch')] })

      expect(await authService.logout()).toBe('unconfirmed')

      expect(authService.getUser().value).toBeNull()
      expect(await nextPageLoad()).toEqual({ user: null, check: 'signed-out' })
      expect(calls).toEqual([])
    })

    it.each([
      ['a server error', () => [new Response('Bad Gateway', { status: 502 })]],
      [
        'the page of something in between',
        () => [new Response('<html>Sign in</html>', { status: 403 })],
      ],
      ["a 401 that is not Synaplan's own", () => [json(401, { message: 'Unauthorized' })]],
    ])('says that the server was not told when the renewal gets %s', async (_label, renewal) => {
      const { authService } = await signedIn()
      serve({ logout: [json(401, { error: 'Authentication failed' })], refresh: renewal() })

      expect(await authService.logout()).toBe('unconfirmed')
    })

    it('says that the server was not told when the sign-out itself fails', async () => {
      const { authService } = await signedIn()
      serve({ logout: [new Response('Bad Gateway', { status: 502 })] })

      expect(await authService.logout()).toBe('unconfirmed')

      expect(calls).toEqual(['logout'])
    })

    it('says that the server was not told when it fails after the renewal', async () => {
      const { authService } = await signedIn()
      serve({
        logout: [json(401, { error: 'Authentication failed' }), new TypeError('Failed to fetch')],
        refresh: [json(200, { success: true })],
      })

      expect(await authService.logout()).toBe('unconfirmed')

      expect(calls).toEqual(['logout', 'refresh', 'logout'])
    })

    it('asks the server nothing on a silent sign-out', async () => {
      const { authService } = await signedIn()

      expect(await authService.logout(true)).toBe('ended')

      expect(calls).toEqual([])
      expect((await nextPageLoad()).check).toBe('signed-out')
    })
  })

  describe('in a browser that holds the hint', () => {
    async function loadWithHint() {
      const loaded = await load()
      loaded.hint.setSessionHint()
      return loaded
    }

    it.each([
      ['no network', { me: [new TypeError('Failed to fetch')] }],
      ['a 503 while the backend restarts', { me: [new Response('', { status: 503 })] }],
      [
        'a refresh that a filter in between answers with its own 403 page',
        {
          me: [json(401, { error: 'Authentication failed' })],
          refresh: [
            new Response('<html><body>Forbidden</body></html>', {
              status: 403,
              headers: { 'Content-Type': 'text/html' },
            }),
          ],
        },
      ],
      [
        'a refresh that meets a 502',
        {
          me: [json(401, { error: 'Authentication failed' })],
          refresh: [new Response('Bad Gateway', { status: 502 })],
        },
      ],
      [
        "a 403 on /auth/me that is not Synaplan's",
        { me: [new Response('<html></html>', { status: 403 })] },
      ],
    ])('cannot tell on %s, and keeps the session', async (_label, replies) => {
      const { authService, hint, check } = await loadWithHint()
      serve(replies)

      expect(await authService.getCurrentUser()).toBeNull()

      expect(check()).toBe('unreachable')
      expect(hint.hasSessionHint()).toBe(true)
    })

    it.each([
      ['INVALID_REFRESH_TOKEN', 401],
      ['OIDC_SESSION_EXPIRED', 401],
      ['ACCOUNT_SUSPENDED', 403],
    ])('is signed out when the refresh is refused with %s', async (code, status) => {
      const { authService, hint, check } = await loadWithHint()
      serve({
        me: [json(401, { error: 'Authentication failed' })],
        refresh: [refused(code, status)],
      })

      expect(await authService.getCurrentUser()).toBeNull()

      expect(check()).toBe('signed-out')
      expect(hint.hasSessionHint()).toBe(false)
    })

    it('keeps the person it already knows while the server cannot be asked', async () => {
      const { authService, check } = await loadWithHint()
      serve({ me: [json(200, { user: USER }), new TypeError('Failed to fetch')] })
      await authService.getCurrentUser()

      const user = await authService.getCurrentUser()

      expect(user?.id).toBe(USER.id)
      expect(check()).toBe('signed-in')
    })
  })

  describe('in the app', () => {
    const tokens = {
      accessToken: null as string | null,
      refreshToken: null as string | null,
      unreadable: false,
      loads: 0,
    }
    const setNativeTokens = vi.fn(async () => undefined)

    async function loadNative() {
      vi.resetModules()
      vi.doMock('@/services/api/nativeRuntime', () => ({
        isNativeApp: () => true,
        getNativeApiBaseUrl: () => 'https://synaplan.example.test',
      }))
      vi.doMock('@/services/api/nativeAuth', () => ({
        getNativeAccessToken: () => tokens.accessToken,
        getNativeRefreshToken: () => tokens.refreshToken,
        hasNativeTokens: () => null !== tokens.refreshToken,
        nativeSessionUnknown: () => tokens.unreadable && null === tokens.refreshToken,
        loadNativeTokens: vi.fn(async () => {
          tokens.loads++
        }),
        setNativeTokens,
        clearNativeTokens: vi.fn(async () => {
          tokens.accessToken = null
          tokens.refreshToken = null
        }),
      }))
      const { authService } = await import('@/services/authService')
      return { authService, check: () => authService.getSessionCheck().value }
    }

    beforeEach(() => {
      tokens.accessToken = null
      tokens.refreshToken = null
      tokens.unreadable = false
      tokens.loads = 0
      setNativeTokens.mockClear()
    })

    /** A refresh whose body arrives after `meanwhile` has run, as on a slow network. */
    function slowRefresh(status: number, body: unknown, meanwhile: () => void): Response {
      const response = json(status, body)
      const read = response.clone()
      const late = async () => {
        meanwhile()
        return read.json()
      }
      return Object.assign(response, { json: late, clone: () => ({ json: late }) })
    }

    it('does not bring a session back whose refresh is answered after the sign-out', async () => {
      tokens.refreshToken = 'stored-refresh-token'
      const { authService } = await loadNative()
      const renewed = { accessToken: 'new-access-token', refreshToken: 'stored-refresh-token' }
      serve({
        refresh: [
          slowRefresh(200, { success: true, tokens: renewed, user: USER }, () => {
            tokens.refreshToken = null
          }),
        ],
      })

      expect(await authService.refreshToken()).toBe(false)

      expect(setNativeTokens).not.toHaveBeenCalled()
      expect(authService.getUser().value).toBeNull()
    })

    it('drops the answer for the account just left when "View as user" ended meanwhile', async () => {
      tokens.refreshToken = 'stored-refresh-token'
      tokens.accessToken = 'access-token-of-the-viewed-account'
      const { authService } = await loadNative()
      serve({
        refresh: [
          slowRefresh(200, { success: true, tokens: { accessToken: 'late' }, user: USER }, () => {
            tokens.accessToken = 'access-token-of-the-administrator'
          }),
        ],
      })

      expect(await authService.refreshToken()).toBe(true)

      expect(setNativeTokens).not.toHaveBeenCalled()
      expect(authService.getUser().value).toBeNull()
    })

    it('still names the administrator after a renewal while viewing another account', async () => {
      tokens.refreshToken = 'stored-refresh-token'
      const { authService } = await loadNative()
      const impersonator = { id: 1, email: 'admin@example.test', level: 'ADMIN' }
      serve({ refresh: [json(200, { success: true, user: USER, impersonator })] })

      expect(await authService.refreshToken()).toBe(true)

      expect(authService.getImpersonator().value).toEqual(impersonator)
    })

    it('leaves a newer sign-in alone when the refresh of the session before it is refused', async () => {
      tokens.refreshToken = 'stored-refresh-token'
      const { authService, check } = await loadNative()
      serve({
        refresh: [
          slowRefresh(401, { error: 'expired', code: 'INVALID_REFRESH_TOKEN' }, () => {
            tokens.refreshToken = 'refresh-token-of-the-new-sign-in'
          }),
        ],
      })

      expect(await authService.refreshToken()).toBe(true)

      expect(tokens.refreshToken).toBe('refresh-token-of-the-new-sign-in')
      expect(check()).not.toBe('signed-out')
    })

    it('cannot tell while secure storage is unreadable: reads again, asks nothing', async () => {
      tokens.unreadable = true
      const { authService, check } = await loadNative()
      serve({})

      expect(await authService.getCurrentUser()).toBeNull()

      expect(check()).toBe('unreachable')
      expect(tokens.loads).toBe(1)
      expect(calls).toEqual([])
    })

    it('names its refresh token on sign-out, so the server ends the session', async () => {
      tokens.accessToken = 'stored-access-token'
      tokens.refreshToken = 'stored-refresh-token'
      const { authService, check } = await loadNative()
      serve({ logout: [json(200, { success: true })] })

      expect(await authService.logout()).toBe('ended')

      expect(calls).toEqual(['logout'])
      expect(sent(0)).toEqual({
        body: { refreshToken: 'stored-refresh-token' },
        authorization: 'Bearer stored-access-token',
      })
      expect(tokens.refreshToken).toBeNull()
      expect(check()).toBe('signed-out')
    })

    it('renews an expired access token once and signs out with the new one', async () => {
      tokens.accessToken = 'expired-access-token'
      tokens.refreshToken = 'stored-refresh-token'
      const { authService } = await loadNative()
      const renewed = { accessToken: 'renewed-access-token', refreshToken: 'stored-refresh-token' }
      serve({
        logout: [json(401, { error: 'Authentication failed' }), json(200, { success: true })],
        refresh: [json(200, { success: true, tokens: renewed, user: USER })],
      })

      expect(await authService.logout()).toBe('ended')

      expect(calls).toEqual(['logout', 'refresh', 'logout'])
      // An expired Bearer would make the server refuse the renewal too.
      expect(sent(1)).toEqual({
        body: { refreshToken: 'stored-refresh-token' },
        authorization: null,
      })
      expect(sent(2)).toEqual({
        body: { refreshToken: 'stored-refresh-token' },
        authorization: 'Bearer renewed-access-token',
      })
      // The session ends here: its new access token is not stored.
      expect(setNativeTokens).not.toHaveBeenCalled()
      expect(tokens.refreshToken).toBeNull()
      expect(authService.getUser().value).toBeNull()
    })

    it('asks no second time when the server refuses the renewal: that session is over', async () => {
      tokens.accessToken = 'expired-access-token'
      tokens.refreshToken = 'stored-refresh-token'
      const { authService } = await loadNative()
      serve({
        logout: [json(401, { error: 'Authentication failed' })],
        refresh: [refused('INVALID_REFRESH_TOKEN')],
      })

      expect(await authService.logout()).toBe('ended')

      expect(calls).toEqual(['logout', 'refresh'])
      expect(tokens.refreshToken).toBeNull()
    })

    it('does not sign out with a renewal that carries no access token', async () => {
      tokens.accessToken = 'expired-access-token'
      tokens.refreshToken = 'stored-refresh-token'
      const { authService } = await loadNative()
      serve({
        logout: [json(401, { error: 'Authentication failed' })],
        refresh: [json(200, { success: true })],
      })

      expect(await authService.logout()).toBe('ended')

      expect(calls).toEqual(['logout', 'refresh'])
      expect(tokens.refreshToken).toBeNull()
    })

    it('has nothing to warn of after a sign-out the server did not hear: the tokens are deleted', async () => {
      tokens.refreshToken = 'stored-refresh-token'
      const { authService } = await loadNative()
      serve({ logout: [new TypeError('Failed to fetch')] })

      expect(await authService.logout()).toBe('ended')

      expect(tokens.refreshToken).toBeNull()
      expect(calls).toEqual(['logout'])
    })

    it('asks the server nothing when the app holds no session to end', async () => {
      const { authService } = await loadNative()
      serve({})

      expect(await authService.logout()).toBe('ended')

      expect(calls).toEqual([])
    })

    it('is signed out without a request when secure storage holds no token', async () => {
      const { authService, check } = await loadNative()
      serve({})

      expect(await authService.getCurrentUser()).toBeNull()

      expect(check()).toBe('signed-out')
      expect(calls).toEqual([])
    })

    it("sends the stored refresh token and keeps it when the answer is not Synaplan's", async () => {
      tokens.refreshToken = 'stored-refresh-token'
      tokens.accessToken = 'expired-access-token'
      const { authService, check } = await loadNative()
      serve({
        me: [json(401, { error: 'Authentication failed' })],
        refresh: [new Response('<html></html>', { status: 403 })],
      })

      expect(await authService.getCurrentUser()).toBeNull()

      expect(check()).toBe('unreachable')
      expect(tokens.refreshToken).toBe('stored-refresh-token')
      const refreshCall = (fetchSpy.mock.calls as unknown as [string, RequestInit][]).find(
        ([url]) => String(url).includes('/api/v1/auth/refresh')
      )
      expect(JSON.parse(String(refreshCall?.[1].body))).toEqual({
        refreshToken: 'stored-refresh-token',
        accessToken: tokens.accessToken,
      })
    })
  })
})
