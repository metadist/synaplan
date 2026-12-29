/**
 * The router waits for the first session check, which loads the person's
 * config with them. It does not wait for longer than a navigation may take,
 * and not at all once the reconnect screen has signed the person in.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const first = vi.hoisted(() => ({
  check: Promise.resolve(),
  answer: (): void => undefined,
  recheckSignedIn: false,
  store: { isAuthenticated: false },
}))

vi.mock('@/stores/auth', () => ({
  // The first check of this test, not of the module: every test gets its own.
  authReady: { then: (onAnswer: () => void) => first.check.then(onAnswer) },
  useAuthStore: () => first.store,
}))
vi.mock('@/services/sessionRecheck', () => ({ signedInByRecheck: () => first.recheckSignedIn }))
vi.mock('@/services/authService', () => ({
  authService: { getSessionCheck: () => ({ value: 'pending' }) },
}))
vi.mock('@/services/storedSession', () => ({ mayHoldSession: () => true }))

/** A page load of its own for every test: the module remembers that a wait ran out. */
let sessionAnswer: typeof import('@/router/lateSessionCheck').sessionAnswer

/** How the wait ended so far. */
function watchWait(wait: Promise<void>): { state: () => 'waiting' | 'answered' | 'gave up' } {
  let state: 'waiting' | 'answered' | 'gave up' = 'waiting'
  wait.then(
    () => {
      state = 'answered'
    },
    () => {
      state = 'gave up'
    }
  )
  return { state: () => state }
}

beforeEach(async () => {
  vi.resetModules()
  ;({ sessionAnswer } = await import('@/router/lateSessionCheck'))
  vi.useFakeTimers()
  first.store.isAuthenticated = false
  first.recheckSignedIn = false
  first.check = new Promise<void>((resolve) => {
    first.answer = resolve
  })
})

afterEach(() => {
  vi.useRealTimers()
})

describe('sessionAnswer — the router waits for the first session check', () => {
  it('goes on when the first check answers', async () => {
    const wait = watchWait(sessionAnswer())
    await vi.advanceTimersByTimeAsync(3000)
    expect(wait.state()).toBe('waiting')

    first.answer()
    await vi.advanceTimersByTimeAsync(0)

    expect(wait.state()).toBe('answered')
    expect(vi.getTimerCount()).toBe(0)
  })

  it('gives up after ten seconds when nobody is signed in', async () => {
    const wait = watchWait(sessionAnswer())

    await vi.advanceTimersByTimeAsync(9999)
    expect(wait.state()).toBe('waiting')
    await vi.advanceTimersByTimeAsync(1)

    expect(wait.state()).toBe('gave up')
  })

  it('keeps waiting while the first check has set the user and still loads their config', async () => {
    const wait = watchWait(sessionAnswer())

    // checkAuth() shows the user first and resolves authReady after the config reload.
    first.store.isAuthenticated = true
    await vi.advanceTimersByTimeAsync(2000)
    expect(wait.state()).toBe('waiting')

    first.answer()
    await vi.advanceTimersByTimeAsync(0)
    expect(wait.state()).toBe('answered')
  })

  it('does not wait at all once the reconnect screen has signed the person in', async () => {
    // Their config is loaded; the first check of this page still hangs.
    first.recheckSignedIn = true
    first.store.isAuthenticated = true

    const wait = watchWait(sessionAnswer())
    await vi.advanceTimersByTimeAsync(0)

    expect(wait.state()).toBe('answered')
    expect(vi.getTimerCount()).toBe(0)
  })

  it('waits again when that person has signed out since', async () => {
    first.recheckSignedIn = true

    const wait = watchWait(sessionAnswer())
    await vi.advanceTimersByTimeAsync(5000)

    expect(wait.state()).toBe('waiting')
  })

  it('lets someone through who is signed in after the full wait, instead of turning them back', async () => {
    // The sign-in form was faster than a first check that still hangs.
    const wait = watchWait(sessionAnswer())
    first.store.isAuthenticated = true

    await vi.advanceTimersByTimeAsync(10_000)

    expect(wait.state()).toBe('answered')
  })

  it('waits as long as it is told to', async () => {
    const wait = watchWait(sessionAnswer(500))

    await vi.advanceTimersByTimeAsync(500)

    expect(wait.state()).toBe('gave up')
  })

  it('waits the full time once: the navigation that follows a wait that ran out is answered at once', async () => {
    // The guard sends the person to the reconnect screen, and that navigation asks again.
    const firstWait = watchWait(sessionAnswer())
    await vi.advanceTimersByTimeAsync(10_000)
    expect(firstWait.state()).toBe('gave up')

    const second = watchWait(sessionAnswer())
    await vi.advanceTimersByTimeAsync(0)

    expect(second.state()).toBe('gave up')
  })

  it('after a wait that ran out, goes on once the first check has answered', async () => {
    watchWait(sessionAnswer())
    await vi.advanceTimersByTimeAsync(10_000)
    first.answer()

    const later = watchWait(sessionAnswer())
    await vi.advanceTimersByTimeAsync(0)

    expect(later.state()).toBe('answered')
    expect(vi.getTimerCount()).toBe(0)
  })

  it('after a wait that ran out, lets someone through who has signed in since', async () => {
    watchWait(sessionAnswer())
    await vi.advanceTimersByTimeAsync(10_000)
    first.store.isAuthenticated = true

    const later = watchWait(sessionAnswer())
    await vi.advanceTimersByTimeAsync(0)

    expect(later.state()).toBe('answered')
  })
})
