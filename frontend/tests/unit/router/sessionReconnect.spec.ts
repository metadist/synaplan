import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { Router } from 'vue-router'

const session = vi.hoisted(() => ({
  check: 'pending' as 'pending' | 'signed-in' | 'signed-out' | 'unreachable',
  held: false,
  authenticated: false,
  ready: null as (() => void) | null,
}))

vi.mock('@/services/authService', () => ({
  authService: { getSessionCheck: () => ({ value: session.check }) },
}))

vi.mock('@/services/storedSession', () => ({ mayHoldSession: () => session.held }))
vi.mock('@/services/sessionRecheck', () => ({ signedInByRecheck: () => false }))

vi.mock('@/stores/auth', () => ({
  authReady: new Promise<void>((resolve) => {
    session.ready = resolve
  }),
  useAuthStore: () => ({ isAuthenticated: session.authenticated }),
}))

import {
  RECONNECT_ROUTE,
  reconnectIfUnreachable,
  reconnectRoutes,
  resolveReconnect,
} from '@/router/sessionReconnect'
import { leaveSignInOnceSignedIn, resolveLateCheck } from '@/router/lateSessionCheck'

type Meta = { public?: boolean; requiresAuth?: boolean; allowGuest?: boolean }

const page = (name: string, fullPath: string, meta: Meta = {}) => ({ name, fullPath, meta })

const files = page('files', '/files?folder=3')
const chat = page('chat', '/', { requiresAuth: false, allowGuest: true })
const login = page('login', '/login', { requiresAuth: false, public: true })
const sharedChat = page('shared-chat', '/shared/abc', { requiresAuth: false, public: true })
const reconnect = page(RECONNECT_ROUTE, '/reconnect', { requiresAuth: false, public: true })

const RECONNECT_FOR_FILES = { name: RECONNECT_ROUTE, query: { redirect: '/files?folder=3' } }

beforeEach(() => {
  session.check = 'pending'
  session.held = false
  session.authenticated = false
})

describe('resolveReconnect', () => {
  const undecided = { authenticated: false, undecided: true, holdsSession: true }

  it('sends a stored session that cannot be checked to the reconnect screen, with the page asked for', () => {
    expect(resolveReconnect({ to: files, ...undecided })).toEqual(RECONNECT_FOR_FILES)
  })

  it('does not hand the guest chat to someone who is signed in', () => {
    expect(resolveReconnect({ to: chat, ...undecided })).toEqual({
      name: RECONNECT_ROUTE,
      query: { redirect: '/' },
    })
  })

  it.each([
    ['the sign-in form', login],
    ['a shared chat', sharedChat],
    ['the reconnect screen itself', reconnect],
  ])('leaves %s open: it works without a session', (_label, to) => {
    expect(resolveReconnect({ to, ...undecided })).toBeNull()
  })

  it.each([
    ['the person is signed in', { authenticated: true }],
    ['the check has answered', { undecided: false }],
    ['this device holds no session', { holdsSession: false }],
  ])('goes on when %s', (_label, change) => {
    expect(resolveReconnect({ to: files, ...undecided, ...change })).toBeNull()
  })
})

describe('reconnectIfUnreachable', () => {
  it('reads "cannot tell" from the session check and the stored session', () => {
    session.check = 'unreachable'
    session.held = true

    expect(reconnectIfUnreachable(files, false)).toEqual(RECONNECT_FOR_FILES)
  })

  it.each(['signed-out', 'signed-in', 'pending'] as const)(
    'goes on when the check says %s',
    (check) => {
      session.check = check
      session.held = true

      expect(reconnectIfUnreachable(files, false)).toBeNull()
    }
  )

  it('goes on for a visitor who never signed in, whatever the network does', () => {
    session.check = 'unreachable'

    expect(reconnectIfUnreachable(files, false)).toBeNull()
  })
})

describe('the reconnect route', () => {
  it('is public, so the guard never sends it to the sign-in form or to itself', () => {
    expect(reconnectRoutes).toHaveLength(1)
    expect(reconnectRoutes[0]).toMatchObject({
      path: '/reconnect',
      name: RECONNECT_ROUTE,
      meta: { public: true, requiresAuth: false, i18n: ['auth'] },
    })
  })
})

describe('resolveLateCheck — the first session check has not answered in time', () => {
  it('shows the reconnect screen to a device that holds a session', () => {
    expect(resolveLateCheck(files, null, true, true)).toEqual({
      target: RECONNECT_FOR_FILES,
      signIn: false,
    })
  })

  it('reads the stored session itself when it is not passed in', () => {
    session.held = true

    expect(resolveLateCheck(files, null, true).target).toEqual(RECONNECT_FOR_FILES)
  })

  it('sends a visitor without a session to the sign-in form, which remembers the page', () => {
    expect(resolveLateCheck(files, null, true, false)).toEqual({
      target: { name: 'login', query: { redirect: '/files?folder=3', reason: 'auth_timeout' } },
      signIn: true,
    })
  })

  it('opens pages that work signed out as they are', () => {
    const open = { target: null, signIn: false }

    expect(resolveLateCheck(login, null, true, false)).toEqual(open)
    expect(resolveLateCheck(sharedChat, null, true, false)).toEqual(open)
    expect(resolveLateCheck(chat, null, true, false)).toEqual(open)
  })

  it('counts the guest chat as protected while the trial is off', () => {
    expect(resolveLateCheck(chat, null, false, false).signIn).toBe(true)
  })

  it('leaves a setup wizard that is not needed for the sign-in form', () => {
    expect(resolveLateCheck(page('setup', '/setup'), 'release', true, true)).toEqual({
      target: { name: 'login' },
      signIn: false,
    })
  })
})

describe('leaveSignInOnceSignedIn', () => {
  function routerOn(name: string) {
    return {
      currentRoute: { value: { name } },
      replace: vi.fn(async () => undefined),
    }
  }

  it('takes the person off the sign-in form when the late check finds their session', async () => {
    const onLogin = routerOn('login')
    const elsewhere = routerOn('register')
    session.authenticated = true

    leaveSignInOnceSignedIn(onLogin as unknown as Router, '/files?folder=3')
    leaveSignInOnceSignedIn(elsewhere as unknown as Router, '/files?folder=3')
    expect(onLogin.replace).not.toHaveBeenCalled()

    session.ready?.()
    await Promise.resolve()
    await Promise.resolve()

    expect(onLogin.replace).toHaveBeenCalledWith('/files?folder=3')
    // They went somewhere else in the meantime: leave them there.
    expect(elsewhere.replace).not.toHaveBeenCalled()
  })

  it('leaves the sign-in form alone when the late check finds nobody', async () => {
    const onLogin = routerOn('login')

    leaveSignInOnceSignedIn(onLogin as unknown as Router, '/files')
    session.ready?.()
    await Promise.resolve()
    await Promise.resolve()

    expect(onLogin.replace).not.toHaveBeenCalled()
  })
})
