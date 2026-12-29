/**
 * The reconnect screen asks again who is signed in until the server answers,
 * then goes on to the page the person wanted. It never opens the sign-in form
 * on its own for "cannot tell", with one exception: secure storage that stays
 * unreadable with the app in front. "Signed out" is an ended session only on a
 * device that held one; everyone else is a visitor the router decides about.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'

type Check = 'signed-in' | 'signed-out' | 'unreachable'

const session = vi.hoisted(() => ({
  recheck: vi.fn<() => Promise<Check>>(),
  storageUnreadable: false,
  /** This device holds a session: the hint in a browser, the tokens in the app. */
  stored: true,
}))

vi.mock('@/services/sessionRecheck', () => ({ recheckSession: () => session.recheck() }))
vi.mock('@/services/api/nativeAuth', () => ({
  nativeSessionUnknown: () => session.storageUnreadable,
}))
vi.mock('@/services/storedSession', () => ({ hasStoredSession: () => session.stored }))
vi.mock('@/stores/auth', async () => {
  const { reactive } = await import('vue')
  const store = reactive({ isAuthenticated: false })
  return { useAuthStore: () => store }
})

import { useSessionReconnect } from '@/composables/useSessionReconnect'
import { useAuthStore } from '@/stores/auth'

const auth = useAuthStore() as unknown as { isAuthenticated: boolean }

let router: Router
let wrapper: VueWrapper
let screen: ReturnType<typeof useSessionReconnect>

/** How often the router still answers the files page with the reconnect screen. */
let turnsBack = 0

const blank = { template: '<div />' }

async function open(path = '/reconnect?redirect=%2Ffiles%3Ffolder%3D3'): Promise<void> {
  router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', name: 'chat', component: blank },
      { path: '/files', name: 'files', component: blank },
      { path: '/login', name: 'login', component: blank },
      { path: '/reconnect', name: 'reconnect', component: blank },
    ],
  })
  router.beforeEach((to) => {
    if ('files' !== to.name || 0 === turnsBack) return true
    turnsBack--
    return { name: 'reconnect', query: { redirect: to.fullPath } }
  })
  await router.push(path)
  await router.isReady()
  wrapper = mount(
    defineComponent({
      setup() {
        screen = useSessionReconnect()
        return () => h('div')
      },
    }),
    { global: { plugins: [router] } }
  )
  await settle()
}

/** Let the running try and the navigation it starts finish. */
async function settle(): Promise<void> {
  await vi.advanceTimersByTimeAsync(0)
}

function answer(...checks: Check[]): void {
  for (const check of checks) {
    session.recheck.mockImplementationOnce(async () => {
      auth.isAuthenticated = 'signed-in' === check
      return check
    })
  }
}

const here = () => router.currentRoute.value

beforeEach(() => {
  vi.useFakeTimers()
  session.recheck.mockReset()
  session.recheck.mockResolvedValue('unreachable')
  session.storageUnreadable = false
  session.stored = true
  auth.isAuthenticated = false
  turnsBack = 0
})

afterEach(() => {
  wrapper?.unmount()
  vi.useRealTimers()
})

describe('useSessionReconnect', () => {
  it('asks at once and goes on to the page the person wanted', async () => {
    answer('signed-in')

    await open()

    expect(session.recheck).toHaveBeenCalledTimes(1)
    expect(here().fullPath).toBe('/files?folder=3')
  })

  it('opens the sign-in form with "session expired" when the server ended the session', async () => {
    answer('signed-out')

    await open()

    expect(here().name).toBe('login')
    expect(here().query).toEqual({ redirect: '/files?folder=3', reason: 'session_expired' })
  })

  it('says "session expired" for the session the device held before the check forgot it', async () => {
    session.recheck.mockImplementationOnce(async () => {
      // The refused check clears the hint, as authService does.
      session.stored = false
      return 'signed-out'
    })

    await open()

    expect(here().name).toBe('login')
    expect(here().query).toEqual({ redirect: '/files?folder=3', reason: 'session_expired' })
  })

  it('opens the page asked for, not "session expired", for a visitor who never signed in here', async () => {
    // A browser without the hint: a session could not be ruled out, and none was known.
    session.stored = false
    answer('signed-out')

    await open()

    // The router decides what a visitor gets there: guest chat, landing page or sign-in form.
    expect(here().fullPath).toBe('/files?folder=3')
  })

  it('tells the screen whether this device holds a session, and looks again after a try', async () => {
    session.stored = false
    session.recheck.mockImplementationOnce(async () => {
      // Secure storage could be read during the try and holds a session.
      session.stored = true
      return 'unreachable'
    })

    await open()

    expect(screen.sessionKnown.value).toBe(true)
    expect(here().name).toBe('reconnect')
  })

  it('says that no session is known while none is', async () => {
    session.stored = false

    await open()

    expect(screen.sessionKnown.value).toBe(false)
    expect(here().name).toBe('reconnect')
  })

  it('stays and says so while the server cannot be asked', async () => {
    await open()

    expect(here().name).toBe('reconnect')
    expect(screen.tried.value).toBe(true)
    expect(screen.checking.value).toBe(false)
  })

  it('tries again after 2, 4 and 8 seconds, and goes on when the server is back', async () => {
    answer('unreachable', 'unreachable', 'unreachable', 'signed-in')
    await open()
    expect(session.recheck).toHaveBeenCalledTimes(1)

    await vi.advanceTimersByTimeAsync(1999)
    expect(session.recheck).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(1)
    expect(session.recheck).toHaveBeenCalledTimes(2)

    await vi.advanceTimersByTimeAsync(4000)
    expect(session.recheck).toHaveBeenCalledTimes(3)
    expect(here().name).toBe('reconnect')

    await vi.advanceTimersByTimeAsync(8000)
    expect(session.recheck).toHaveBeenCalledTimes(4)
    expect(here().fullPath).toBe('/files?folder=3')
  })

  it('never waits longer than 30 seconds between two tries', async () => {
    await open()
    // 2 + 4 + 8 + 15 + 30 seconds: five more tries.
    await vi.advanceTimersByTimeAsync(59_000)
    expect(session.recheck).toHaveBeenCalledTimes(6)

    await vi.advanceTimersByTimeAsync(30_000)
    expect(session.recheck).toHaveBeenCalledTimes(7)
    expect(here().name).toBe('reconnect')
  })

  it('tries as soon as the browser reports a connection', async () => {
    await open()
    answer('signed-in')

    window.dispatchEvent(new Event('online'))
    await settle()

    expect(session.recheck).toHaveBeenCalledTimes(2)
    expect(here().fullPath).toBe('/files?folder=3')
  })

  it('tries when the tab or the app comes back to the front', async () => {
    await open()

    document.dispatchEvent(new Event('visibilitychange'))
    await settle()

    expect(session.recheck).toHaveBeenCalledTimes(2)
  })

  it('tries on the button, and not twice at the same time', async () => {
    await open()
    let finish: (check: Check) => void = () => undefined
    session.recheck.mockImplementationOnce(
      () =>
        new Promise<Check>((resolve) => {
          finish = resolve
        })
    )

    void screen.tryNow()
    void screen.tryNow()
    await settle()

    expect(screen.checking.value).toBe(true)
    expect(session.recheck).toHaveBeenCalledTimes(2)

    finish('unreachable')
    await settle()
    expect(screen.checking.value).toBe(false)
  })

  it('counts a try that hangs as "cannot tell" after 8 seconds and plans the next one', async () => {
    session.recheck.mockReset()
    session.recheck.mockImplementation(() => new Promise<Check>(() => undefined))
    await open()
    expect(screen.tried.value).toBe(false)

    await vi.advanceTimersByTimeAsync(8000)
    expect(screen.tried.value).toBe(true)
    expect(screen.checking.value).toBe(false)

    await vi.advanceTimersByTimeAsync(2000)
    expect(session.recheck).toHaveBeenCalledTimes(2)
  })

  it('goes on when a try that outlived its time limit signs the person in after all', async () => {
    session.recheck.mockReset()
    session.recheck.mockImplementation(() => new Promise<Check>(() => undefined))
    await open()
    await vi.advanceTimersByTimeAsync(8000)

    auth.isAuthenticated = true
    await settle()

    expect(here().fullPath).toBe('/files?folder=3')
  })

  it('"Sign in again" opens the form with the page asked for, without "session expired"', async () => {
    await open()

    screen.signIn()
    await settle()

    expect(here().name).toBe('login')
    expect(here().query).toEqual({ redirect: '/files?folder=3' })
  })

  it('opens the sign-in form after three tries when secure storage stays unreadable', async () => {
    session.storageUnreadable = true
    await open()
    await vi.advanceTimersByTimeAsync(2000)
    expect(here().name).toBe('reconnect')

    await vi.advanceTimersByTimeAsync(4000)

    expect(session.recheck).toHaveBeenCalledTimes(3)
    expect(here().name).toBe('login')
    expect(here().query).toEqual({ redirect: '/files?folder=3' })
  })

  it('says nothing of an expired session when storage that could not be read turns out empty', async () => {
    session.storageUnreadable = true
    session.stored = false
    session.recheck.mockImplementationOnce(async () => {
      session.storageUnreadable = false
      return 'signed-out'
    })

    await open()

    expect(here().name).toBe('files')
    expect(here().query).toEqual({ folder: '3' })
  })

  it('goes on trying when the router answers with this screen again', async () => {
    turnsBack = 1
    answer('signed-in')

    await open()
    expect(here().name).toBe('reconnect')

    await vi.advanceTimersByTimeAsync(2000)

    expect(session.recheck).toHaveBeenCalledTimes(2)
    expect(here().fullPath).toBe('/files?folder=3')
  })

  it('keeps its buttons after the router answered with this screen again', async () => {
    turnsBack = 1
    answer('signed-in')
    await open()
    auth.isAuthenticated = false

    screen.signIn()
    await settle()

    expect(here().name).toBe('login')
  })

  it('stops asking once the screen is left', async () => {
    await open()

    wrapper.unmount()
    await vi.advanceTimersByTimeAsync(60_000)
    window.dispatchEvent(new Event('online'))
    await settle()

    expect(session.recheck).toHaveBeenCalledTimes(1)
  })

  it.each([
    ['no page was asked for', '/reconnect'],
    ['the page asked for is this screen', '/reconnect?redirect=%2Freconnect'],
    ['the page asked for is another site', '/reconnect?redirect=https%3A%2F%2Fevil.example'],
    ['the page asked for is protocol-relative', '/reconnect?redirect=%2F%2Fevil.example'],
  ])('goes to the start page when %s', async (_label, path) => {
    answer('signed-in')

    await open(path)

    expect(here().fullPath).toBe('/')
  })

  it('opens the plain sign-in form for someone who came here on their own and is signed out', async () => {
    answer('signed-out')

    await open('/reconnect')

    expect(here().name).toBe('login')
    expect(here().query).toEqual({})
  })

  it('opens the start page for a visitor without a session who came here on their own', async () => {
    session.stored = false
    answer('signed-out')

    await open('/reconnect')

    expect(here().fullPath).toBe('/')
  })
})
