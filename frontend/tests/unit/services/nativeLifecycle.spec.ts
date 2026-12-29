/**
 * What the app does when it goes to the background and comes back: write
 * tokens that are not in secure storage yet, look for a session that could not
 * be read behind a lock screen, and ask the server again after a longer time
 * away.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

type Check = 'signed-in' | 'signed-out' | 'unreachable'

const app = vi.hoisted(() => ({
  listener: null as ((state: { isActive: boolean }) => void) | null,
  /** The refresh token in memory, and the one a new read of secure storage finds. */
  held: false,
  stored: false,
  route: { name: 'login', path: '/login', query: { redirect: '/files' }, hash: '' },
  saveUnsaved: vi.fn(async () => undefined),
  load: vi.fn(async () => undefined),
  recheck: vi.fn<() => Promise<Check>>(),
  replace: vi.fn(async () => undefined),
  refreshUser: vi.fn(async () => undefined),
}))

vi.mock('@capacitor/app', () => ({
  App: {
    addListener: vi.fn(async (_event: string, listener: (state: { isActive: boolean }) => void) => {
      app.listener = listener
    }),
  },
}))
vi.mock('@/services/api/nativeRuntime', () => ({ isNativeApp: () => true }))
vi.mock('@/services/api/nativeAuth', () => ({
  saveUnsavedNativeTokens: app.saveUnsaved,
  loadNativeTokens: app.load,
  hasNativeTokens: () => app.held,
}))
vi.mock('@/services/sessionRecheck', () => ({ recheckSession: app.recheck }))
vi.mock('@/router', () => ({
  default: { currentRoute: { value: app.route }, replace: app.replace },
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ isAuthenticated: true, refreshUser: app.refreshUser }),
}))
vi.mock('@/stores/realtime', () => ({
  useRealtimeStore: () => ({ reconnect: vi.fn(async () => undefined) }),
}))

import { initNativeLifecycle } from '@/services/nativeLifecycle'

/** Let the listener's work finish, the modules it loads on demand included. */
async function settle(): Promise<void> {
  for (let i = 0; i < 3; i++) {
    await vi.dynamicImportSettled()
    await vi.advanceTimersByTimeAsync(0)
  }
}

async function leaveAndReturn(awayMs: number): Promise<void> {
  app.listener?.({ isActive: false })
  await vi.advanceTimersByTimeAsync(awayMs)
  app.listener?.({ isActive: true })
  await settle()
}

describe('nativeLifecycle', () => {
  beforeEach(async () => {
    vi.useFakeTimers()
    await initNativeLifecycle()
    vi.clearAllMocks()
    app.held = true
    app.stored = false
    app.route.name = 'login'
    app.load.mockImplementation(async () => {
      app.held = app.stored
    })
    app.recheck.mockResolvedValue('signed-in')
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('writes tokens that are not in secure storage yet on the way out and on the way in', async () => {
    app.listener?.({ isActive: false })
    expect(app.saveUnsaved).toHaveBeenCalledTimes(1)

    app.listener?.({ isActive: true })
    await settle()
    expect(app.saveUnsaved).toHaveBeenCalledTimes(2)
  })

  it('asks the server again after 30 seconds away', async () => {
    await leaveAndReturn(30_000)

    expect(app.refreshUser).toHaveBeenCalledTimes(1)
  })

  it('does not ask the server again after a shorter time away', async () => {
    await leaveAndReturn(29_999)

    expect(app.refreshUser).not.toHaveBeenCalled()
  })

  describe('an app that holds no session when it comes to the front', () => {
    beforeEach(() => {
      app.held = false
    })

    it('reads secure storage again, signs the person in and takes them off the sign-in form', async () => {
      app.stored = true

      await leaveAndReturn(1000)

      expect(app.load).toHaveBeenCalledTimes(1)
      expect(app.recheck).toHaveBeenCalledTimes(1)
      expect(app.replace).toHaveBeenCalledWith({
        path: '/login',
        query: { redirect: '/files' },
        hash: '',
        force: true,
      })
    })

    it('reads only after the writes that were still open', async () => {
      const order: string[] = []
      app.saveUnsaved.mockImplementationOnce(async () => {
        await new Promise((resolve) => setTimeout(resolve, 50))
        order.push('saved')
      })
      app.load.mockImplementationOnce(async () => {
        order.push('read')
      })

      app.listener?.({ isActive: true })
      await vi.advanceTimersByTimeAsync(50)
      await settle()

      expect(order).toEqual(['saved', 'read'])
    })

    it('leaves the page alone when it is not a sign-in form', async () => {
      app.stored = true
      app.route.name = 'reconnect'

      await leaveAndReturn(1000)

      expect(app.recheck).toHaveBeenCalledTimes(1)
      expect(app.replace).not.toHaveBeenCalled()
    })

    it('stays on the sign-in form while the server cannot confirm the session', async () => {
      app.stored = true
      app.recheck.mockResolvedValue('unreachable')

      await leaveAndReturn(1000)

      expect(app.replace).not.toHaveBeenCalled()
    })

    it('asks nobody when storage holds nothing', async () => {
      await leaveAndReturn(1000)

      expect(app.load).toHaveBeenCalledTimes(1)
      expect(app.recheck).not.toHaveBeenCalled()
      expect(app.replace).not.toHaveBeenCalled()
    })
  })

  it('does not read secure storage for an app that holds its session', async () => {
    await leaveAndReturn(1000)

    expect(app.load).not.toHaveBeenCalled()
    expect(app.recheck).not.toHaveBeenCalled()
  })
})
