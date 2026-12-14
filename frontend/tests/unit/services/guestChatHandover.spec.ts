import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

/**
 * A guest who signs in keeps the guest chat (§0 #210). The guest session id
 * is read before anything resets the guest store, and kept until the server
 * has answered for good.
 */

const GUEST_KEY = 'synaplan_guest_session'

const mocks = vi.hoisted(() => ({
  claim: vi.fn(),
  guestReset: vi.fn(),
  loadChats: vi.fn(),
  loadRailChats: vi.fn(),
  setActiveChat: vi.fn(),
  push: vi.fn(),
  loadNamespaces: vi.fn(),
  chats: {
    activeChatId: null as number | null,
    activeChat: null as { messageCount: number } | null,
  },
}))

vi.mock('@/services/api/guestChatHandoverApi', () => ({
  claimGuestChat: (sessionId: string) => mocks.claim(sessionId),
}))

vi.mock('@/stores/guest', () => ({
  GUEST_STORAGE_KEY: 'synaplan_guest_session',
  useGuestStore: () => ({
    $reset: () => {
      mocks.guestReset()
      localStorage.removeItem('synaplan_guest_session')
    },
  }),
}))

vi.mock('@/stores/chats', () => ({
  useChatsStore: () => ({
    loadChats: mocks.loadChats,
    loadRailChats: mocks.loadRailChats,
    setActiveChat: mocks.setActiveChat,
    get activeChatId() {
      return mocks.chats.activeChatId
    },
    get activeChat() {
      return mocks.chats.activeChat
    },
  }),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ push: mocks.push }),
}))

vi.mock('@/i18n', () => ({
  i18n: { global: { t: (key: string) => key, locale: { value: 'en' } } },
  isSupportedLanguage: () => true,
  loadNamespaces: () => mocks.loadNamespaces(),
}))

import { ApiError } from '@/services/api/httpClient'
import {
  GUEST_CHAT_TO_KEEP_KEY,
  KEEP_RETRY_MS,
  KEEP_TRIES,
  forgetGuestChatToKeep,
  keepGuestChatAfterSignIn,
} from '@/services/guestChatHandover'

const SESSION = '3f1c2a4e-8b7d-4e21-9f3a-1c2b3d4e5f60'
const ME = 7
const SOMEONE_ELSE = 8
const signedIn = () => true
const waitingFor = (userId: number) => JSON.stringify({ sessionId: SESSION, userId })
const notices = () => mocks.push.mock.calls.map(([notice]) => notice.message)

describe('keepGuestChatAfterSignIn', () => {
  beforeEach(() => {
    forgetGuestChatToKeep()
    localStorage.clear()
    vi.clearAllMocks()
    mocks.chats.activeChatId = null
    mocks.chats.activeChat = null
    mocks.loadChats.mockResolvedValue(undefined)
    mocks.loadRailChats.mockResolvedValue(undefined)
    mocks.loadNamespaces.mockResolvedValue(undefined)
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('does nothing for a browser that never was a guest', async () => {
    await keepGuestChatAfterSignIn(ME, signedIn)

    expect(mocks.claim).not.toHaveBeenCalled()
    expect(mocks.guestReset).not.toHaveBeenCalled()
  })

  it('moves the guest chat into the account, opens it and says so', async () => {
    localStorage.setItem(GUEST_KEY, SESSION)
    mocks.claim.mockResolvedValue({ success: true, chatId: 4711 })

    await keepGuestChatAfterSignIn(ME, signedIn)

    expect(mocks.claim).toHaveBeenCalledWith(SESSION)
    expect(mocks.guestReset).toHaveBeenCalled()
    expect(mocks.loadChats).toHaveBeenCalled()
    expect(mocks.setActiveChat).toHaveBeenCalledWith(4711)
    expect(mocks.loadNamespaces).toHaveBeenCalled()
    expect(notices()).toEqual(['chat.guestChatKept'])
    expect(localStorage.getItem(GUEST_CHAT_TO_KEEP_KEY)).toBeNull()
  })

  it('reads the session before a caller resets the guest store right after', async () => {
    localStorage.setItem(GUEST_KEY, SESSION)
    mocks.claim.mockResolvedValue({ success: true, chatId: 4711 })

    const done = keepGuestChatAfterSignIn(ME, signedIn)
    localStorage.removeItem(GUEST_KEY)
    await done

    expect(mocks.claim).toHaveBeenCalledWith(SESSION)
  })

  it('lets go of a session the server has no chat for', async () => {
    localStorage.setItem(GUEST_KEY, SESSION)
    mocks.claim.mockRejectedValue(new ApiError(404, 'Guest chat not found'))

    await keepGuestChatAfterSignIn(ME, signedIn)

    expect(localStorage.getItem(GUEST_CHAT_TO_KEEP_KEY)).toBeNull()
    expect(mocks.push).not.toHaveBeenCalled()
  })

  it('tries again while the guest chat is still answering', async () => {
    vi.useFakeTimers()
    localStorage.setItem(GUEST_KEY, SESSION)
    mocks.claim
      .mockRejectedValueOnce(new ApiError(409, 'still answering'))
      .mockResolvedValueOnce({ success: true, chatId: 4711 })

    const done = keepGuestChatAfterSignIn(ME, signedIn)
    await vi.advanceTimersByTimeAsync(KEEP_RETRY_MS)
    await done

    expect(mocks.claim).toHaveBeenCalledTimes(2)
    expect(mocks.setActiveChat).toHaveBeenCalledWith(4711)
    expect(notices()).toEqual(['chat.guestChatPending', 'chat.guestChatKept'])
  })

  it('does not pull the person out of a chat they started while waiting', async () => {
    vi.useFakeTimers()
    localStorage.setItem(GUEST_KEY, SESSION)
    mocks.claim
      .mockRejectedValueOnce(new ApiError(409, 'still answering'))
      .mockResolvedValueOnce({ success: true, chatId: 4711 })
    mocks.chats.activeChatId = 12
    mocks.chats.activeChat = { messageCount: 2 }

    const done = keepGuestChatAfterSignIn(ME, signedIn)
    await vi.advanceTimersByTimeAsync(KEEP_RETRY_MS)
    await done

    expect(mocks.setActiveChat).not.toHaveBeenCalled()
    expect(mocks.loadRailChats).toHaveBeenCalledWith(true)
    const kept = mocks.push.mock.calls.at(-1)?.[0]
    expect(kept.message).toBe('chat.guestChatKept')
    expect(kept.action.label).toBe('chat.guestChatOpen')
    kept.action.onClick()
    expect(mocks.setActiveChat).toHaveBeenCalledWith(4711)
  })

  it('says once that the chat is still answering', async () => {
    vi.useFakeTimers()
    localStorage.setItem(GUEST_KEY, SESSION)
    mocks.claim.mockRejectedValue(new ApiError(409, 'still answering'))

    const done = keepGuestChatAfterSignIn(ME, signedIn)
    await vi.advanceTimersByTimeAsync(KEEP_RETRY_MS * 3)
    forgetGuestChatToKeep()
    await vi.advanceTimersByTimeAsync(KEEP_RETRY_MS)
    await done

    expect(notices()).toEqual(['chat.guestChatPending'])
  })

  it('keeps the session for the next start when the chat stays busy', async () => {
    vi.useFakeTimers()
    localStorage.setItem(GUEST_KEY, SESSION)
    mocks.claim.mockRejectedValue(new ApiError(409, 'still answering'))

    const done = keepGuestChatAfterSignIn(ME, signedIn)
    await vi.advanceTimersByTimeAsync(KEEP_RETRY_MS * KEEP_TRIES)
    await done

    expect(mocks.claim).toHaveBeenCalledTimes(KEEP_TRIES)
    expect(localStorage.getItem(GUEST_CHAT_TO_KEEP_KEY)).toBe(waitingFor(ME))
  })

  it('keeps the session after a network error and hands it over on the next start', async () => {
    localStorage.setItem(GUEST_KEY, SESSION)
    mocks.claim.mockRejectedValueOnce(new TypeError('Failed to fetch'))

    await keepGuestChatAfterSignIn(ME, signedIn)
    expect(localStorage.getItem(GUEST_CHAT_TO_KEEP_KEY)).toBe(waitingFor(ME))

    mocks.claim.mockResolvedValueOnce({ success: true, chatId: 4711 })
    await keepGuestChatAfterSignIn(ME, signedIn)

    expect(mocks.claim).toHaveBeenLastCalledWith(SESSION)
    expect(mocks.setActiveChat).toHaveBeenCalledWith(4711)
  })

  it('stops once the person signed out', async () => {
    localStorage.setItem(GUEST_KEY, SESSION)

    await keepGuestChatAfterSignIn(ME, () => false)

    expect(mocks.claim).not.toHaveBeenCalled()
  })

  it('gives a chat that waits for one account to no other account', async () => {
    localStorage.setItem(GUEST_CHAT_TO_KEEP_KEY, waitingFor(ME))

    await keepGuestChatAfterSignIn(SOMEONE_ELSE, signedIn)

    expect(mocks.claim).not.toHaveBeenCalled()
    expect(localStorage.getItem(GUEST_CHAT_TO_KEEP_KEY)).toBeNull()
  })

  it('stops trying when another account signs in during the wait', async () => {
    vi.useFakeTimers()
    localStorage.setItem(GUEST_KEY, SESSION)
    mocks.claim.mockRejectedValue(new ApiError(409, 'still answering'))

    const done = keepGuestChatAfterSignIn(ME, signedIn)
    await vi.advanceTimersByTimeAsync(0)
    forgetGuestChatToKeep()
    await keepGuestChatAfterSignIn(SOMEONE_ELSE, signedIn)
    await vi.advanceTimersByTimeAsync(KEEP_RETRY_MS * 2)
    await done

    expect(mocks.claim).toHaveBeenCalledTimes(1)
  })

  it('gives a waiting guest chat to nobody after a sign-out', async () => {
    localStorage.setItem(GUEST_CHAT_TO_KEEP_KEY, waitingFor(ME))

    forgetGuestChatToKeep()
    await keepGuestChatAfterSignIn(ME, signedIn)

    expect(mocks.claim).not.toHaveBeenCalled()
  })

  it('asks the server once when two syncs land together', async () => {
    localStorage.setItem(GUEST_KEY, SESSION)
    mocks.claim.mockResolvedValue({ success: true, chatId: 4711 })

    await Promise.all([
      keepGuestChatAfterSignIn(ME, signedIn),
      keepGuestChatAfterSignIn(ME, signedIn),
    ])

    expect(mocks.claim).toHaveBeenCalledTimes(1)
  })
})
