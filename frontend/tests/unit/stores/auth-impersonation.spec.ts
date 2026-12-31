import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'

import { useAuthStore } from '@/stores/auth'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'
import { endSessionTeardown, isSessionTerminating } from '@/services/sessionTeardown'
import { useNotification } from '@/composables/useNotification'

const ACTIVE_CHAT_STORAGE_KEY = 'synaplan_active_chat_id'

vi.mock('@/services/api/httpClient', () => ({
  getApiBaseUrl: () => 'http://localhost:8000',
  refreshAccessToken: vi.fn().mockResolvedValue(true),
  getConfigSync: () => ({ realtime: { enabled: false, wsUrl: '' } }),
  beginAuthMutation: vi.fn(),
  endAuthMutation: vi.fn(),
  getInFlightRefresh: vi.fn().mockReturnValue(null),
  isAuthMutationInProgress: vi.fn().mockReturnValue(false),
  awaitAuthMutation: vi.fn().mockResolvedValue(undefined),
}))

// auth.logout() dynamically imports the realtime store so it can disconnect
// the Centrifuge client. Mock it here so we can assert it is invoked
// without pulling in the full realtime stack (centrifuge-js, tokenApi, …).
const realtimeDisconnectMock = vi.fn().mockResolvedValue(undefined)
vi.mock('@/stores/realtime', () => ({
  useRealtimeStore: () => ({
    disconnect: realtimeDisconnectMock,
  }),
}))

// #1381: auth.ts tears down mediaJobs and re-subscribes it on a principal swap.
const mediaJobsSubscribeMock = vi.fn().mockResolvedValue(undefined)
const mediaJobsUnsubscribeMock = vi.fn()
vi.mock('@/stores/mediaJobs', () => ({
  useMediaJobsStore: () => ({
    subscribe: mediaJobsSubscribeMock,
    unsubscribe: mediaJobsUnsubscribeMock,
  }),
}))

const refreshUserMock = vi.fn()
vi.mock('@/services/authService', async () => {
  const { ref } = await import('vue')
  const userRef = ref<{
    id: number
    email: string
    level: string
    isAdmin?: boolean
  } | null>(null)
  const impersonatorRef = ref<{ id: number; email: string; level: string } | null>(null)

  return {
    authService: {
      getUser: () => userRef,
      getImpersonator: () => impersonatorRef,
      adoptSwappedAccount: (
        account: { id: number; email: string; level: string },
        viewer: { id: number; email: string; level: string } | null
      ) => {
        userRef.value = account
        impersonatorRef.value = viewer
      },
      // The store re-fetches /me through this hook on impersonation start/stop.
      // We script its return value per-test via __setNextUser / __setNextImpersonator.
      getCurrentUser: vi.fn().mockImplementation(async () => {
        refreshUserMock()
        return userRef.value
      }),
      login: vi.fn(),
      logout: vi.fn(),
      revokeAllSessions: vi.fn(),
      handleOAuthCallback: vi.fn(),
      getInFlightRefresh: vi.fn().mockReturnValue(null),
      getSessionCheck: () => ({ value: userRef.value ? 'signed-in' : 'signed-out' }),
      // chatsStore / historyStore guard their network methods behind this
      // helper; even though our tests only touch synchronous setters, leave
      // the door open so a future test doesn't trip a redirect-to-login.
      isAuthenticated: vi.fn().mockReturnValue(true),
    },
    /** Test-only handles to drive the mocked refs from the spec. */
    __setUser: (next: { id: number; email: string; level: string; isAdmin?: boolean } | null) => {
      userRef.value = next
    },
    __setImpersonator: (next: { id: number; email: string; level: string } | null) => {
      impersonatorRef.value = next
    },
  }
})

const configReloadMock = vi.fn().mockResolvedValue(undefined)
vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({
    reload: (...args: unknown[]) => configReloadMock(...args),
    billing: { enabled: false },
    branding: { name: 'Acme Cloud' },
  }),
}))

const startApiMock = vi.fn()
const stopApiMock = vi.fn()
vi.mock('@/services/api/impersonationApi', () => ({
  impersonationApi: {
    start: (...args: unknown[]) => startApiMock(...args),
    stop: (...args: unknown[]) => stopApiMock(...args),
  },
}))

vi.mock('@/services/api/chatApi', () => ({
  clearSseToken: vi.fn(),
  getInFlightRefresh: vi.fn().mockReturnValue(null),
}))

vi.mock('@/services/apiService', () => ({
  getInFlightRefresh: vi.fn().mockReturnValue(null),
}))

vi.mock('@/stores/userMemories', () => ({
  useMemoriesStore: () => ({ $reset: vi.fn() }),
}))

vi.mock('@/stores/userFeedback', () => ({
  useFeedbackStore: () => ({ $reset: vi.fn() }),
}))

const keepGuestChatMock = vi.hoisted(() => vi.fn().mockResolvedValue(undefined))
const forgetGuestChatMock = vi.hoisted(() => vi.fn())
vi.mock('@/services/guestChatHandover', () => ({
  keepGuestChatAfterSignIn: keepGuestChatMock,
  forgetGuestChatToKeep: forgetGuestChatMock,
}))

describe('useAuthStore — impersonation', () => {
  beforeEach(async () => {
    setActivePinia(createPinia())
    // Module-scoped and deliberately not cleared by logout itself.
    endSessionTeardown()
    refreshUserMock.mockClear()
    startApiMock.mockReset()
    stopApiMock.mockReset()
    // Module-scoped mocks accumulate across tests otherwise — reset the
    // realtime/mediaJobs teardown spies so per-test call counts are accurate.
    realtimeDisconnectMock.mockClear()
    mediaJobsSubscribeMock.mockClear()
    mediaJobsUnsubscribeMock.mockClear()
    configReloadMock.mockReset()
    configReloadMock.mockResolvedValue(undefined)
    keepGuestChatMock.mockClear()
    forgetGuestChatMock.mockClear()
    localStorage.clear()
    const chatApi = await import('@/services/api/chatApi')
    vi.mocked(chatApi.getInFlightRefresh).mockReturnValue(null)
  })

  afterEach(() => {
    vi.restoreAllMocks()
    localStorage.clear()
  })

  it('starts in non-impersonating state', () => {
    const store = useAuthStore()

    expect(store.impersonator).toBeNull()
    expect(store.isImpersonating).toBe(false)
    expect(store.canSeeAdminDiagnostics).toBe(false)
  })

  it('startImpersonation calls the API, refreshes auth, and reflects the new state', async () => {
    const authServiceModule = (await import('@/services/authService')) as unknown as {
      __setUser: (u: unknown) => void
      __setImpersonator: (i: unknown) => void
    }

    startApiMock.mockResolvedValueOnce({ success: true })

    // After /me re-fetch the principal flips to the target user and the
    // impersonator is now populated.
    authServiceModule.__setUser({ id: 99, email: 'target@example.com', level: 'PRO' })
    authServiceModule.__setImpersonator({ id: 1, email: 'admin@example.com', level: 'ADMIN' })

    const store = useAuthStore()
    const result = await store.startImpersonation(99)

    expect(startApiMock).toHaveBeenCalledWith(99)
    expect(result.success).toBe(true)
    expect(store.user?.email).toBe('target@example.com')
    expect(store.impersonator?.email).toBe('admin@example.com')
    expect(store.isImpersonating).toBe(true)
    expect(store.isAdmin).toBe(false)
    expect(store.canSeeAdminDiagnostics).toBe(true)
    // /auth/me must have been called as part of the post-swap refresh.
    expect(refreshUserMock).toHaveBeenCalled()
  })

  it('names both accounts from the answer, so a lost /auth/me cannot hide the banner', async () => {
    const authServiceModule = (await import('@/services/authService')) as unknown as {
      __setUser: (u: unknown) => void
      __setImpersonator: (i: unknown) => void
    }
    const admin = { id: 1, email: 'admin@example.com', level: 'ADMIN' }
    const target = { id: 99, email: 'target@example.com', level: 'PRO' }
    // The mocked getCurrentUser answers with whoever is known, as it does offline.
    authServiceModule.__setUser(admin)
    authServiceModule.__setImpersonator(null)
    const store = useAuthStore()

    startApiMock.mockResolvedValueOnce({
      success: true,
      data: { success: true, user: target, impersonator: admin },
    })
    await store.startImpersonation(99)
    expect(store.user?.id).toBe(99)
    expect(store.impersonator?.id).toBe(1)

    stopApiMock.mockResolvedValueOnce({ success: true, data: { success: true, user: admin } })
    await store.stopImpersonation()
    expect(store.user?.id).toBe(1)
    expect(store.isImpersonating).toBe(false)
  })

  it('startImpersonation hands no guest chat to the account the admin looks into', async () => {
    const authServiceModule = (await import('@/services/authService')) as unknown as {
      __setUser: (u: unknown) => void
      __setImpersonator: (i: unknown) => void
    }
    startApiMock.mockResolvedValueOnce({ success: true })
    authServiceModule.__setUser({ id: 99, email: 'target@example.com', level: 'PRO' })
    authServiceModule.__setImpersonator({ id: 1, email: 'admin@example.com', level: 'ADMIN' })

    await useAuthStore().startImpersonation(99)

    expect(keepGuestChatMock).not.toHaveBeenCalled()
  })

  it.each([
    ['a sign-out removes unsent text', false, false],
    ['a session that ended keeps unsent text for the same person', true, true],
  ])('%s', async (_what, silent, left) => {
    const key = 'synaplan_input_u2_chat_7'
    localStorage.setItem(key, JSON.stringify({ message: 'Half', timestamp: Date.now() }))

    const { authService } = await import('@/services/authService')
    const told = () => JSON.parse(localStorage.getItem('synaplan_auth_principal') ?? 'null')
    let toldAtOnce: unknown
    vi.mocked(authService.logout).mockImplementationOnce(async () => {
      toldAtOnce = told()
      localStorage.removeItem('synaplan_auth_principal')
      return 'ended'
    })

    await useAuthStore().logout(silent)

    expect(localStorage.getItem(key) !== null).toBe(left)
    expect(toldAtOnce).toMatchObject({ userId: null, signedOut: !silent })
    // Once more when the server has ended the session: a tab may have asked it too early.
    if (silent) expect(told()).toBeNull()
    else expect(told()).toMatchObject({ userId: null, signedOut: true })
  })

  it('logout gives a guest chat still waiting to be kept to nobody', async () => {
    await useAuthStore().logout(true)

    expect(forgetGuestChatMock).toHaveBeenCalled()
  })

  it('startImpersonation mints a fresh token (bypassing the lock) as the last writer before the swap', async () => {
    const httpClient = await import('@/services/api/httpClient')
    const authServiceModule = (await import('@/services/authService')) as unknown as {
      __setUser: (u: unknown) => void
      __setImpersonator: (i: unknown) => void
    }

    vi.mocked(httpClient.beginAuthMutation).mockClear()
    vi.mocked(httpClient.endAuthMutation).mockClear()
    vi.mocked(httpClient.refreshAccessToken).mockClear()

    startApiMock.mockResolvedValueOnce({ success: true })
    authServiceModule.__setUser({ id: 99, email: 'target@example.com', level: 'PRO' })
    authServiceModule.__setImpersonator({ id: 1, email: 'admin@example.com', level: 'ADMIN' })

    const store = useAuthStore()
    await store.startImpersonation(99)

    // The whole swap is wrapped in the auth-mutation lock…
    expect(httpClient.beginAuthMutation).toHaveBeenCalledTimes(1)
    expect(httpClient.endAuthMutation).toHaveBeenCalledTimes(1)
    // …and a bypass refresh is issued so the impersonate call never goes out
    // with an expired cookie.
    expect(httpClient.refreshAccessToken).toHaveBeenCalledWith({ bypassMutationLock: true })

    // Ordering: the pre-swap refresh must run BEFORE the impersonate request.
    const refreshOrder = vi.mocked(httpClient.refreshAccessToken).mock.invocationCallOrder[0]
    const startOrder = startApiMock.mock.invocationCallOrder[0]
    expect(refreshOrder).toBeLessThan(startOrder)
  })

  it('startImpersonation waits for a chatApi refresh already on the wire before swapping', async () => {
    const chatApi = await import('@/services/api/chatApi')
    const authServiceModule = (await import('@/services/authService')) as unknown as {
      __setUser: (u: unknown) => void
      __setImpersonator: (i: unknown) => void
    }

    let resolveRefresh: (value: boolean) => void = () => undefined
    const refreshPromise = new Promise<boolean>((resolve) => {
      resolveRefresh = resolve
    })
    vi.mocked(chatApi.getInFlightRefresh).mockReturnValue(refreshPromise)

    startApiMock.mockResolvedValueOnce({ success: true })
    authServiceModule.__setUser({ id: 99, email: 'target@example.com', level: 'PRO' })
    authServiceModule.__setImpersonator({ id: 1, email: 'admin@example.com', level: 'ADMIN' })

    const store = useAuthStore()
    const startPromise = store.startImpersonation(99)

    await vi.waitFor(() => {
      expect(chatApi.getInFlightRefresh).toHaveBeenCalled()
    })
    expect(startApiMock).not.toHaveBeenCalled()

    resolveRefresh(true)
    const result = await startPromise

    expect(result.success).toBe(true)
    expect(startApiMock).toHaveBeenCalledTimes(1)
  })

  it('startImpersonation surfaces a server error verbatim and leaves state untouched', async () => {
    // Use a refusal that is still actually thrown by the backend — self
    // impersonation is the one inline guard the UI also enforces. The point
    // here is that the server message is propagated verbatim and the store
    // is not mutated on failure, regardless of which rule fired.
    startApiMock.mockResolvedValueOnce({
      success: false,
      error: 'You cannot impersonate yourself.',
    })

    const store = useAuthStore()
    const result = await store.startImpersonation(2)

    expect(result.success).toBe(false)
    expect(result.error).toBe('You cannot impersonate yourself.')
    expect(store.isImpersonating).toBe(false)
    expect(refreshUserMock).not.toHaveBeenCalled()
  })

  it('stopImpersonation calls the API, refreshes auth, and clears the impersonator', async () => {
    const authServiceModule = (await import('@/services/authService')) as unknown as {
      __setUser: (u: unknown) => void
      __setImpersonator: (i: unknown) => void
    }

    // Pre-condition: we're already impersonating.
    authServiceModule.__setUser({ id: 99, email: 'target@example.com', level: 'PRO' })
    authServiceModule.__setImpersonator({ id: 1, email: 'admin@example.com', level: 'ADMIN' })

    const store = useAuthStore()
    // Hydrate the store directly from the mocked refs (mirrors what login did).
    await store.refreshUser()
    expect(store.isImpersonating).toBe(true)

    stopApiMock.mockResolvedValueOnce({ success: true })

    // After /me re-fetch the admin is back as the principal, no impersonator.
    authServiceModule.__setUser({
      id: 1,
      email: 'admin@example.com',
      level: 'ADMIN',
      isAdmin: true,
    })
    authServiceModule.__setImpersonator(null)

    const result = await store.stopImpersonation()

    expect(stopApiMock).toHaveBeenCalled()
    expect(result.success).toBe(true)
    expect(store.user?.email).toBe('admin@example.com')
    expect(store.user?.isAdmin).toBe(true)
    expect(store.impersonator).toBeNull()
    expect(store.isImpersonating).toBe(false)
  })

  // Issue #999: an admin's `activeChatId` (persisted in localStorage) must
  // not leak into the impersonated user's session. The store has to wipe
  // chats + history state on every principal swap so the ChatView mounts
  // with a clean slate instead of 404-ing on a foreign chat id.
  it('startImpersonation clears the persisted activeChatId and in-memory chat/history state', async () => {
    const authServiceModule = (await import('@/services/authService')) as unknown as {
      __setUser: (u: unknown) => void
      __setImpersonator: (i: unknown) => void
    }

    // Seed the admin's chat state exactly the way ChatView would have:
    // active chat selected, persisted in localStorage, messages loaded.
    const chatsStore = useChatsStore()
    chatsStore.chats = [
      {
        id: 42,
        title: 'Admin chat',
        createdAt: '2026-01-01T00:00:00.000Z',
        updatedAt: '2026-01-01T00:00:00.000Z',
      },
    ]
    chatsStore.setActiveChat(42)
    expect(localStorage.getItem(ACTIVE_CHAT_STORAGE_KEY)).toBe('42')

    const historyStore = useHistoryStore()
    historyStore.addMessage('user', [{ partId: 'p1', type: 'text', content: 'admin secret' }])
    expect(historyStore.messages.length).toBe(1)

    startApiMock.mockResolvedValueOnce({ success: true })
    authServiceModule.__setUser({ id: 99, email: 'target@example.com', level: 'PRO' })
    authServiceModule.__setImpersonator({ id: 1, email: 'admin@example.com', level: 'ADMIN' })

    const store = useAuthStore()
    const result = await store.startImpersonation(99)

    expect(result.success).toBe(true)
    // The persisted handle is what triggered the original 404 — verify it's
    // gone end-to-end, not just the in-memory copy.
    expect(localStorage.getItem(ACTIVE_CHAT_STORAGE_KEY)).toBeNull()
    expect(chatsStore.activeChatId).toBeNull()
    expect(chatsStore.chats).toEqual([])
    expect(historyStore.messages).toEqual([])
  })

  it('stopImpersonation clears the persisted activeChatId and in-memory chat/history state', async () => {
    const authServiceModule = (await import('@/services/authService')) as unknown as {
      __setUser: (u: unknown) => void
      __setImpersonator: (i: unknown) => void
    }

    // Pre-condition: we're already impersonating and the impersonated user
    // has their own chat open.
    authServiceModule.__setUser({ id: 99, email: 'target@example.com', level: 'PRO' })
    authServiceModule.__setImpersonator({ id: 1, email: 'admin@example.com', level: 'ADMIN' })
    const store = useAuthStore()
    await store.refreshUser()

    const chatsStore = useChatsStore()
    chatsStore.chats = [
      {
        id: 7,
        title: 'Impersonated chat',
        createdAt: '2026-01-01T00:00:00.000Z',
        updatedAt: '2026-01-01T00:00:00.000Z',
      },
    ]
    chatsStore.setActiveChat(7)
    expect(localStorage.getItem(ACTIVE_CHAT_STORAGE_KEY)).toBe('7')

    const historyStore = useHistoryStore()
    historyStore.addMessage('user', [{ partId: 'p1', type: 'text', content: 'target message' }])
    expect(historyStore.messages.length).toBe(1)

    stopApiMock.mockResolvedValueOnce({ success: true })
    authServiceModule.__setUser({
      id: 1,
      email: 'admin@example.com',
      level: 'ADMIN',
      isAdmin: true,
    })
    authServiceModule.__setImpersonator(null)

    const result = await store.stopImpersonation()

    expect(result.success).toBe(true)
    expect(localStorage.getItem(ACTIVE_CHAT_STORAGE_KEY)).toBeNull()
    expect(chatsStore.activeChatId).toBeNull()
    expect(chatsStore.chats).toEqual([])
    expect(historyStore.messages).toEqual([])
  })

  it('stopImpersonation returns without waiting for config reload or realtime resubscribe', async () => {
    const authServiceModule = (await import('@/services/authService')) as unknown as {
      __setUser: (u: unknown) => void
      __setImpersonator: (i: unknown) => void
    }

    authServiceModule.__setUser({ id: 99, email: 'target@example.com', level: 'PRO' })
    authServiceModule.__setImpersonator({ id: 1, email: 'admin@example.com', level: 'ADMIN' })
    const store = useAuthStore()
    await store.refreshUser()

    stopApiMock.mockResolvedValueOnce({ success: true })
    authServiceModule.__setUser({
      id: 1,
      email: 'admin@example.com',
      level: 'ADMIN',
      isAdmin: true,
    })
    authServiceModule.__setImpersonator(null)

    // Hang config reload. If stop awaited it, this test would time out.
    configReloadMock.mockReturnValueOnce(new Promise(() => {}))

    const result = await store.stopImpersonation()

    expect(result.success).toBe(true)
    expect(store.isImpersonating).toBe(false)
    expect(configReloadMock).toHaveBeenCalledTimes(1)
  })

  it('logout wipes both user and impersonator state', async () => {
    const authServiceModule = (await import('@/services/authService')) as unknown as {
      __setUser: (u: unknown) => void
      __setImpersonator: (i: unknown) => void
    }

    authServiceModule.__setUser({ id: 99, email: 'target@example.com', level: 'PRO' })
    authServiceModule.__setImpersonator({ id: 1, email: 'admin@example.com', level: 'ADMIN' })

    const store = useAuthStore()
    await store.refreshUser()
    expect(store.isImpersonating).toBe(true)
    // Signing in clears any teardown left over from an earlier session.
    expect(isSessionTerminating()).toBe(false)

    await store.logout()

    expect(store.user).toBeNull()
    expect(store.impersonator).toBeNull()
    expect(store.isImpersonating).toBe(false)
    // The realtime client must be torn down before the auth cookie is
    // cleared so it cannot keep retrying with stale credentials.
    expect(realtimeDisconnectMock).toHaveBeenCalledOnce()
    // Logout owns the next navigation from here on; the stores must not
    // redirect or keep calling protected endpoints (see sessionTeardown).
    expect(isSessionTerminating()).toBe(true)
  })

  it('logout tells the person when the server did not hear of it', async () => {
    const { authService } = await import('@/services/authService')
    vi.mocked(authService.logout).mockResolvedValueOnce('unconfirmed')
    const { notifications } = useNotification()
    notifications.value = []

    const store = useAuthStore()
    await store.logout()

    // Signed out here all the same.
    expect(store.user).toBeNull()
    expect(notifications.value).toHaveLength(1)
    expect(notifications.value[0].type).toBe('warning')
    expect(notifications.value[0].message).toContain('Acme Cloud could not be reached')
    notifications.value = []
  })

  it('logout says nothing when the server ended the session', async () => {
    const { authService } = await import('@/services/authService')
    vi.mocked(authService.logout).mockResolvedValueOnce('ended')
    const { notifications } = useNotification()
    notifications.value = []

    await useAuthStore().logout()

    expect(notifications.value).toHaveLength(0)
  })
})
