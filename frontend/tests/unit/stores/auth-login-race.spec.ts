import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'

import { useAuthStore } from '@/stores/auth'
import { useChatModelPickStore } from '@/stores/chatModelPick'
import { signupBlockedI18nKey } from '@/utils/signupBlockedMessage'

const loginApiMock = vi.fn()
const handleOAuthCallback = vi.fn()

vi.mock('@/services/api/httpClient', () => ({
  getApiBaseUrl: () => 'http://localhost:8000',
  refreshAccessToken: vi.fn().mockResolvedValue({ success: true }),
  getConfigSync: () => ({ realtime: { enabled: false, wsUrl: '' } }),
  beginAuthMutation: vi.fn(),
  endAuthMutation: vi.fn(),
  getInFlightRefresh: vi.fn().mockReturnValue(null),
  isAuthMutationInProgress: vi.fn().mockReturnValue(false),
  awaitAuthMutation: vi.fn().mockResolvedValue(undefined),
}))

vi.mock('@/stores/realtime', () => ({
  useRealtimeStore: () => ({
    disconnect: vi.fn().mockResolvedValue(undefined),
  }),
}))

vi.mock('@/stores/mediaJobs', () => ({
  useMediaJobsStore: () => ({
    subscribe: vi.fn(),
    unsubscribe: vi.fn(),
  }),
}))

vi.mock('@/services/authService', async () => {
  const { ref } = await import('vue')
  const userRef = ref<{ id: number; email: string; level: string } | null>(null)

  return {
    authService: {
      getUser: () => userRef,
      getImpersonator: () => ref(null),
      getCurrentUser: vi.fn(),
      getSessionCheck: () => ({ value: 'signed-out' }),
      getInFlightRefresh: vi.fn().mockReturnValue(null),
      login: (...args: unknown[]) => loginApiMock(...args),
      handleOAuthCallback: () => handleOAuthCallback(),
      logout: vi.fn(),
      isAuthenticated: vi.fn().mockReturnValue(false),
    },
  }
})

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({
    reload: vi.fn().mockResolvedValue(undefined),
    billing: { enabled: false },
  }),
}))

const guestResetMock = vi.hoisted(() => vi.fn())
vi.mock('@/stores/guest', () => ({
  useGuestStore: () => ({ $reset: guestResetMock }),
}))

const keepGuestChatMock = vi.hoisted(() => vi.fn().mockResolvedValue(undefined))
vi.mock('@/services/guestChatHandover', () => ({
  keepGuestChatAfterSignIn: keepGuestChatMock,
  forgetGuestChatToKeep: vi.fn(),
}))

// resetUserScopedClientState() loads these lazily inside login(). The real
// chats store pulls in the generated API schemas, which is slow enough under
// a parallel run to blow the per-test timeout — and nothing here asserts on
// them. Stub them like the other user-scoped stores.
vi.mock('@/stores/chats', () => ({
  useChatsStore: () => ({ $reset: vi.fn() }),
}))

vi.mock('@/stores/history', () => ({
  useHistoryStore: () => ({ clear: vi.fn() }),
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

const resetCommands = vi.hoisted(() => vi.fn())
vi.mock('@/stores/commands', () => ({
  useCommandsStore: () => ({ reset: resetCommands }),
}))

vi.mock('@/services/iapPostAuthRedemption', () => ({
  redeemPendingIapPurchaseAfterAuth: vi.fn(),
}))

describe('useAuthStore — login cookie race', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    loginApiMock.mockReset()
    localStorage.clear()
  })

  it('holds the auth-mutation lock and waits for an in-flight refresh before login', async () => {
    const httpClient = await import('@/services/api/httpClient')
    let resolveRefresh: (value: { success: boolean }) => void = () => undefined
    const refreshPromise = new Promise<{ success: boolean }>((resolve) => {
      resolveRefresh = resolve
    })
    vi.mocked(httpClient.getInFlightRefresh).mockReturnValue(refreshPromise)
    vi.mocked(httpClient.beginAuthMutation).mockClear()
    vi.mocked(httpClient.endAuthMutation).mockClear()

    loginApiMock.mockImplementation(async () => {
      const { authService } = await import('@/services/authService')
      authService.getUser().value = { id: 2, email: 'rs@example.com', level: 'ADMIN' }
      return { success: true }
    })

    const store = useAuthStore()
    const loginPromise = store.login('rs@example.com', 'secret')

    await vi.waitFor(() => {
      expect(httpClient.beginAuthMutation).toHaveBeenCalledTimes(1)
    })
    expect(loginApiMock).not.toHaveBeenCalled()

    resolveRefresh({ success: false })
    const ok = await loginPromise

    expect(ok).toBe(true)
    expect(loginApiMock).toHaveBeenCalledTimes(1)
    expect(httpClient.endAuthMutation).toHaveBeenCalledTimes(1)
    expect(store.user?.email).toBe('rs@example.com')
  })

  it('hands the guest chat over before the guest store is reset', async () => {
    const httpClient = await import('@/services/api/httpClient')
    vi.mocked(httpClient.getInFlightRefresh).mockReturnValue(null)
    keepGuestChatMock.mockClear()
    guestResetMock.mockClear()

    loginApiMock.mockImplementation(async () => {
      const { authService } = await import('@/services/authService')
      authService.getUser().value = { id: 2, email: 'rs@example.com', level: 'ADMIN' }
      return { success: true }
    })

    expect(await useAuthStore().login('rs@example.com', 'secret')).toBe(true)

    expect(keepGuestChatMock).toHaveBeenCalledTimes(1)
    const [signedInAs, stillSignedIn] = keepGuestChatMock.mock.calls[0]
    expect(signedInAs).toBe(2)
    expect(stillSignedIn()).toBe(true)
    expect(keepGuestChatMock.mock.invocationCallOrder[0]).toBeLessThan(
      guestResetMock.mock.invocationCallOrder[0] ?? Infinity
    )
  })

  it('clears an explicit model pick when another account logs in', async () => {
    const httpClient = await import('@/services/api/httpClient')
    vi.mocked(httpClient.getInFlightRefresh).mockReturnValue(null)

    const pick = useChatModelPickStore()
    pick.current = { place: 12, modelId: 240 }
    localStorage.setItem(
      'synaplan_chat_model_picks',
      JSON.stringify({ userId: 2, byChat: { 12: 240 } })
    )

    loginApiMock.mockImplementation(async () => {
      const { authService } = await import('@/services/authService')
      authService.getUser().value = { id: 2, email: 'rs@example.com', level: 'ADMIN' }
      return { success: true }
    })

    const ok = await useAuthStore().login('rs@example.com', 'secret')

    expect(ok).toBe(true)
    expect(pick.current).toBeNull()
    expect(pick.remembered(12)).toBeNull()
  })

  it("forgets the previous account's saved prompts when another account logs in", async () => {
    const httpClient = await import('@/services/api/httpClient')
    vi.mocked(httpClient.getInFlightRefresh).mockReturnValue(null)
    resetCommands.mockClear()

    loginApiMock.mockImplementation(async () => {
      const { authService } = await import('@/services/authService')
      authService.getUser().value = { id: 3, email: 'second@example.com', level: 'NEW' }
      return { success: true }
    })

    expect(await useAuthStore().login('second@example.com', 'secret')).toBe(true)
    expect(resetCommands).toHaveBeenCalledTimes(1)
  })

  it('releases the lock when login is rejected', async () => {
    const httpClient = await import('@/services/api/httpClient')
    vi.mocked(httpClient.getInFlightRefresh).mockReturnValue(null)
    vi.mocked(httpClient.beginAuthMutation).mockClear()
    vi.mocked(httpClient.endAuthMutation).mockClear()

    loginApiMock.mockResolvedValue({ success: false, error: 'Invalid credentials' })

    const store = useAuthStore()
    const ok = await store.login('rs@example.com', 'wrong')

    expect(ok).toBe(false)
    expect(httpClient.beginAuthMutation).toHaveBeenCalledTimes(1)
    expect(httpClient.endAuthMutation).toHaveBeenCalledTimes(1)
  })
})

describe('useAuthStore — provider sign-in that fails on the way back', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  it.each([
    ['no account came back', () => handleOAuthCallback.mockResolvedValue({ success: false })],
    ['the answer broke off', () => handleOAuthCallback.mockRejectedValue(new Error('gone'))],
  ])('leaves a reason the sign-in page can translate: %s', async (_case, fail) => {
    fail()
    const store = useAuthStore()

    await expect(store.handleOAuthCallback()).resolves.toBe(false)

    expect(signupBlockedI18nKey(store.errorCode, store.error)).toBe(
      'auth.signupBlocked.loginFailed'
    )
  })
})
