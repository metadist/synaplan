import { beforeEach, describe, expect, it, vi } from 'vitest'

type Check = 'signed-in' | 'signed-out' | 'unreachable'

const state = vi.hoisted(() => ({
  check: 'unreachable' as Check,
  /** What happened, in order. */
  log: [] as string[],
  store: { isAuthenticated: false, refreshUser: vi.fn(), adoptCurrentSession: vi.fn() },
  getCurrentUser: vi.fn(),
  reloadConfig: vi.fn(),
}))

vi.mock('@/services/authService', () => ({
  authService: {
    getSessionCheck: () => ({ value: state.check }),
    getCurrentUser: state.getCurrentUser,
  },
}))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => state.store }))
vi.mock('@/stores/config', () => ({ useConfigStore: () => ({ reload: state.reloadConfig }) }))

/** A page load: the module starts without having found anybody. */
async function loadPage() {
  vi.resetModules()
  return import('@/services/sessionRecheck')
}

/** What the server says to the next question. */
function serverSays(check: Check): void {
  state.getCurrentUser.mockImplementationOnce(async () => {
    state.check = check
    return 'signed-in' === check ? { id: 7 } : null
  })
}

describe('recheckSession', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    state.check = 'unreachable'
    state.log = []
    state.store.isAuthenticated = false
    state.store.adoptCurrentSession.mockImplementation(() => {
      state.log.push('store shows the person')
      state.store.isAuthenticated = true
    })
    state.reloadConfig.mockImplementation(async () => {
      state.log.push('config loaded')
    })
  })

  it('loads the config of the person it found before the store shows them as signed in', async () => {
    const { recheckSession, signedInByRecheck } = await loadPage()
    serverSays('signed-in')
    expect(signedInByRecheck()).toBe(false)

    expect(await recheckSession()).toBe('signed-in')

    // A page that opens when the store flips reads the config: it has to be there.
    expect(state.log).toEqual(['config loaded', 'store shows the person'])
    expect(signedInByRecheck()).toBe(true)
  })

  it.each(['unreachable', 'signed-out'] as const)('reports %s and loads nothing', async (check) => {
    const { recheckSession, signedInByRecheck } = await loadPage()
    serverSays(check)

    expect(await recheckSession()).toBe(check)

    expect(state.reloadConfig).not.toHaveBeenCalled()
    expect(state.store.adoptCurrentSession).not.toHaveBeenCalled()
    expect(signedInByRecheck()).toBe(false)
  })

  it('leaves the person a visitor while their config cannot be loaded', async () => {
    const { recheckSession, signedInByRecheck } = await loadPage()
    serverSays('signed-in')
    state.reloadConfig.mockRejectedValueOnce(new TypeError('Failed to fetch'))

    await expect(recheckSession()).rejects.toThrow('Failed to fetch')

    expect(state.store.isAuthenticated).toBe(false)
    expect(signedInByRecheck()).toBe(false)
  })

  it('asks through the store for someone who was signed in all along, and loads no config', async () => {
    const { recheckSession, signedInByRecheck } = await loadPage()
    state.store.isAuthenticated = true
    state.store.refreshUser.mockImplementationOnce(async () => {
      state.check = 'signed-in'
    })

    expect(await recheckSession()).toBe('signed-in')

    expect(state.store.refreshUser).toHaveBeenCalledTimes(1)
    expect(state.getCurrentUser).not.toHaveBeenCalled()
    expect(state.reloadConfig).not.toHaveBeenCalled()
    // The first check signed them in; the router still waits for it.
    expect(signedInByRecheck()).toBe(false)
  })
})
