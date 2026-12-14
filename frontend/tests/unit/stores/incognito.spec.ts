import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { useIncognitoStore } from '@/stores/incognito'
import { useAuthStore } from '@/stores/auth'
import { ApiError, httpClient } from '@/services/api/httpClient'
import {
  leaveIncognitoSession,
  leaveIncognitoSessionLater,
  resumeIncognitoSession,
  touchIncognitoSession,
} from '@/services/api/incognitoApi'

vi.mock('@/services/api/httpClient', () => {
  class ApiError extends Error {
    constructor(
      public readonly status: number,
      message: string
    ) {
      super(message)
    }
  }
  return { ApiError, httpClient: vi.fn().mockResolvedValue({}) }
})

vi.mock('@/services/api/incognitoApi', () => ({
  touchIncognitoSession: vi.fn().mockResolvedValue(undefined),
  resumeIncognitoSession: vi.fn().mockResolvedValue(['RUN']),
  leaveIncognitoSession: vi.fn().mockResolvedValue(undefined),
  leaveIncognitoSessionLater: vi.fn(),
}))

const STORAGE_KEY = 'synaplan.incognito'
const SECRET = /^[A-Za-z0-9_-]{43}$/

describe('Incognito Store', () => {
  let activeStore: ReturnType<typeof useIncognitoStore> | null = null

  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    sessionStorage.clear()
    activeStore = null
  })

  afterEach(async () => {
    // A session registers window listeners and a timer: end it so nothing leaks into the next test.
    if (activeStore?.active) {
      await activeStore.endSession()
    }
    vi.useRealTimers()
  })

  function started(): ReturnType<typeof useIncognitoStore> {
    const store = useIncognitoStore()
    activeStore = store
    store.startSession()
    return store
  }

  it('is inactive with no session and no tracked files initially', () => {
    const store = useIncognitoStore()
    activeStore = store
    expect(store.active).toBe(false)
    expect(store.secret).toBeNull()
    expect(store.ephemeralFileIds).toEqual([])
    expect(store.hasEphemeralFiles).toBe(false)
  })

  it('opens a session with a fresh random secret that only this tab keeps', () => {
    const store = started()

    expect(store.active).toBe(true)
    expect(store.secret).toMatch(SECRET)
    expect(touchIncognitoSession).toHaveBeenCalledWith(store.secret, [])
    expect(JSON.parse(sessionStorage.getItem(STORAGE_KEY) ?? '{}').secret).toBe(store.secret)
    expect(localStorage.getItem(STORAGE_KEY)).toBeNull()
  })

  it('every session gets its own secret', async () => {
    const store = started()
    const first = store.secret
    await store.endSession()
    store.startSession()

    expect(store.secret).toMatch(SECRET)
    expect(store.secret).not.toBe(first)
  })

  it('registerFile tracks ids only during an active session, without duplicates', () => {
    const store = useIncognitoStore()
    activeStore = store

    store.registerFile(5)
    expect(store.ephemeralFileIds).toEqual([])

    store.startSession()
    store.registerFile(5)
    store.registerFile(5)
    store.registerFile(9)
    store.registerFile(0)
    store.registerFile(-3)

    expect(store.ephemeralFileIds).toEqual([5, 9])
    expect(store.hasEphemeralFiles).toBe(true)
  })

  it('leaving deletes the session and its files, and forgets the tab copy', async () => {
    const store = started()
    const secret = store.secret
    store.registerFile(11)
    store.registerFile(22)

    await store.endSession()

    expect(store.active).toBe(false)
    expect(store.secret).toBeNull()
    expect(store.ephemeralFileIds).toEqual([])
    expect(leaveIncognitoSession).toHaveBeenCalledWith(secret)
    expect(httpClient).toHaveBeenCalledWith('/api/v1/files/11', { method: 'DELETE' })
    expect(httpClient).toHaveBeenCalledWith('/api/v1/files/22', { method: 'DELETE' })
    expect(sessionStorage.getItem(STORAGE_KEY)).toBeNull()
  })

  it('leaving swallows failures: the server ends the session on its own later', async () => {
    vi.mocked(httpClient).mockRejectedValueOnce(new Error('network down'))
    vi.mocked(leaveIncognitoSession).mockRejectedValueOnce(new Error('network down'))
    const store = started()
    store.registerFile(11)

    await expect(store.endSession()).resolves.toBeUndefined()
    expect(store.active).toBe(false)
  })

  it('endSession is a no-op when not active', async () => {
    const store = useIncognitoStore()
    activeStore = store
    await store.endSession()

    expect(httpClient).not.toHaveBeenCalled()
    expect(leaveIncognitoSession).not.toHaveBeenCalled()
  })

  it('a closing tab asks for a delayed leave and keeps its copy for a reload', () => {
    const store = started()
    store.registerFile(7)

    window.dispatchEvent(new Event('pagehide'))

    // The files go along: one made since the last sign of life is not yet in the session.
    expect(leaveIncognitoSessionLater).toHaveBeenCalledWith(store.secret, [7])
    expect(httpClient).not.toHaveBeenCalled()
    expect(JSON.parse(sessionStorage.getItem(STORAGE_KEY) ?? '{}').files).toEqual([7])
  })

  it('the pagehide listener is removed after endSession', async () => {
    const store = started()
    await store.endSession()

    window.dispatchEvent(new Event('pagehide'))

    expect(leaveIncognitoSessionLater).not.toHaveBeenCalled()
  })

  it('gives a sign of life every five minutes, naming its files', async () => {
    vi.useFakeTimers()
    const store = started()
    store.registerFile(3)
    vi.mocked(touchIncognitoSession).mockClear()

    vi.advanceTimersByTime(5 * 60 * 1000)

    expect(touchIncognitoSession).toHaveBeenCalledWith(store.secret, [3])
    await store.endSession()
    vi.mocked(touchIncognitoSession).mockClear()
    vi.advanceTimersByTime(10 * 60 * 1000)
    expect(touchIncognitoSession).not.toHaveBeenCalled()
  })

  it('a reload takes back the chat while the server keeps the session', async () => {
    const first = started()
    first.registerFile(4)
    first.setUseSavedContext(false)
    first.keep([{ id: 'm1' }], { m2: 'RUN' })
    const secret = first.secret

    setActivePinia(createPinia())
    const reloaded = useIncognitoStore()
    activeStore = reloaded
    const saved = await reloaded.resume()

    expect(resumeIncognitoSession).toHaveBeenCalledWith(secret, [4])
    expect(saved?.sessionRuns).toEqual(['RUN'])
    expect(reloaded.active).toBe(true)
    expect(reloaded.secret).toBe(secret)
    expect(reloaded.useSavedContext).toBe(false)
    expect(reloaded.ephemeralFileIds).toEqual([4])
    expect(saved?.transcript).toEqual([{ id: 'm1' }])
    expect(saved?.runs).toEqual({ m2: 'RUN' })
    // The first store's listeners still run in this window: end it too.
    await first.endSession()
  })

  it('a session that ended on the server does not come back, and its copy is forgotten', async () => {
    sessionStorage.setItem(
      STORAGE_KEY,
      JSON.stringify({ secret: 'a'.repeat(43), files: [1], transcript: [{ id: 'm1' }], runs: {} })
    )
    vi.mocked(resumeIncognitoSession).mockRejectedValueOnce(new ApiError(404, 'Session not found'))
    const store = useIncognitoStore()
    activeStore = store

    expect(await store.resume()).toBeNull()
    expect(store.active).toBe(false)
    expect(store.secret).toBeNull()
    expect(sessionStorage.getItem(STORAGE_KEY)).toBeNull()
  })

  it('a chat another account left in this tab does not come back', async () => {
    sessionStorage.setItem(
      STORAGE_KEY,
      JSON.stringify({ secret: 'c'.repeat(43), owner: 7, files: [], transcript: [{ id: 'm1' }] })
    )
    useAuthStore().user = { id: 8 } as ReturnType<typeof useAuthStore>['user']
    const store = useIncognitoStore()
    activeStore = store

    expect(await store.resume()).toBeNull()
    expect(resumeIncognitoSession).not.toHaveBeenCalled()
    expect(sessionStorage.getItem(STORAGE_KEY)).toBeNull()
  })

  it('a saved chat names the account that opened it', () => {
    useAuthStore().user = { id: 8 } as ReturnType<typeof useAuthStore>['user']
    const store = started()
    store.registerFile(1)

    expect(JSON.parse(sessionStorage.getItem(STORAGE_KEY) ?? '{}').owner).toBe(8)
  })

  it('ignores a stored copy whose secret is not one this store makes', async () => {
    sessionStorage.setItem(STORAGE_KEY, JSON.stringify({ secret: 'short', transcript: [] }))
    const store = useIncognitoStore()
    activeStore = store

    expect(await store.resume()).toBeNull()
    expect(resumeIncognitoSession).not.toHaveBeenCalled()
  })

  it('a session the server could not be asked about comes back without its run list', async () => {
    sessionStorage.setItem(
      STORAGE_KEY,
      JSON.stringify({ secret: 'b'.repeat(43), files: [], transcript: [], runs: {} })
    )
    vi.mocked(resumeIncognitoSession).mockRejectedValueOnce(new Error('offline'))
    const store = useIncognitoStore()
    activeStore = store

    const saved = await store.resume()

    expect(store.active).toBe(true)
    expect(saved?.sessionRuns).toEqual([])
  })
})
