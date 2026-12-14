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
  setActiveChat: vi.fn(),
  success: vi.fn(),
  loadNamespaces: vi.fn(),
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
  useChatsStore: () => ({ loadChats: mocks.loadChats, setActiveChat: mocks.setActiveChat }),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: mocks.success }),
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
const signedIn = () => true

describe('keepGuestChatAfterSignIn', () => {
  beforeEach(() => {
    localStorage.clear()
    vi.clearAllMocks()
    mocks.loadChats.mockResolvedValue(undefined)
    mocks.loadNamespaces.mockResolvedValue(undefined)
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('does nothing for a browser that never was a guest', async () => {
    await keepGuestChatAfterSignIn(signedIn)

    expect(mocks.claim).not.toHaveBeenCalled()
    expect(mocks.guestReset).not.toHaveBeenCalled()
  })

  it('moves the guest chat into the account, opens it and says so', async () => {
    localStorage.setItem(GUEST_KEY, SESSION)
    mocks.claim.mockResolvedValue({ success: true, chatId: 4711 })

    await keepGuestChatAfterSignIn(signedIn)

    expect(mocks.claim).toHaveBeenCalledWith(SESSION)
    expect(mocks.guestReset).toHaveBeenCalled()
    expect(mocks.loadChats).toHaveBeenCalled()
    expect(mocks.setActiveChat).toHaveBeenCalledWith(4711)
    expect(mocks.loadNamespaces).toHaveBeenCalled()
    expect(mocks.success).toHaveBeenCalledWith('chat.guestChatKept')
    expect(localStorage.getItem(GUEST_CHAT_TO_KEEP_KEY)).toBeNull()
  })

  it('reads the session before a caller resets the guest store right after', async () => {
    localStorage.setItem(GUEST_KEY, SESSION)
    mocks.claim.mockResolvedValue({ success: true, chatId: 4711 })

    const done = keepGuestChatAfterSignIn(signedIn)
    localStorage.removeItem(GUEST_KEY)
    await done

    expect(mocks.claim).toHaveBeenCalledWith(SESSION)
  })

  it('lets go of a session the server has no chat for', async () => {
    localStorage.setItem(GUEST_KEY, SESSION)
    mocks.claim.mockRejectedValue(new ApiError(404, 'Guest chat not found'))

    await keepGuestChatAfterSignIn(signedIn)

    expect(localStorage.getItem(GUEST_CHAT_TO_KEEP_KEY)).toBeNull()
    expect(mocks.success).not.toHaveBeenCalled()
  })

  it('tries again while the guest chat is still answering', async () => {
    vi.useFakeTimers()
    localStorage.setItem(GUEST_KEY, SESSION)
    mocks.claim
      .mockRejectedValueOnce(new ApiError(409, 'still answering'))
      .mockResolvedValueOnce({ success: true, chatId: 4711 })

    const done = keepGuestChatAfterSignIn(signedIn)
    await vi.advanceTimersByTimeAsync(KEEP_RETRY_MS)
    await done

    expect(mocks.claim).toHaveBeenCalledTimes(2)
    expect(mocks.setActiveChat).toHaveBeenCalledWith(4711)
  })

  it('keeps the session for the next start when the chat stays busy', async () => {
    vi.useFakeTimers()
    localStorage.setItem(GUEST_KEY, SESSION)
    mocks.claim.mockRejectedValue(new ApiError(409, 'still answering'))

    const done = keepGuestChatAfterSignIn(signedIn)
    await vi.advanceTimersByTimeAsync(KEEP_RETRY_MS * KEEP_TRIES)
    await done

    expect(mocks.claim).toHaveBeenCalledTimes(KEEP_TRIES)
    expect(localStorage.getItem(GUEST_CHAT_TO_KEEP_KEY)).toBe(SESSION)
  })

  it('keeps the session after a network error and hands it over on the next start', async () => {
    localStorage.setItem(GUEST_KEY, SESSION)
    mocks.claim.mockRejectedValueOnce(new TypeError('Failed to fetch'))

    await keepGuestChatAfterSignIn(signedIn)
    expect(localStorage.getItem(GUEST_CHAT_TO_KEEP_KEY)).toBe(SESSION)

    mocks.claim.mockResolvedValueOnce({ success: true, chatId: 4711 })
    await keepGuestChatAfterSignIn(signedIn)

    expect(mocks.claim).toHaveBeenLastCalledWith(SESSION)
    expect(mocks.setActiveChat).toHaveBeenCalledWith(4711)
  })

  it('stops once the person signed out', async () => {
    localStorage.setItem(GUEST_KEY, SESSION)

    await keepGuestChatAfterSignIn(() => false)

    expect(mocks.claim).not.toHaveBeenCalled()
  })

  it('gives a waiting guest chat to nobody after a sign-out', async () => {
    localStorage.setItem(GUEST_CHAT_TO_KEEP_KEY, SESSION)

    forgetGuestChatToKeep()
    await keepGuestChatAfterSignIn(signedIn)

    expect(mocks.claim).not.toHaveBeenCalled()
  })

  it('asks the server once when two syncs land together', async () => {
    localStorage.setItem(GUEST_KEY, SESSION)
    mocks.claim.mockResolvedValue({ success: true, chatId: 4711 })

    await Promise.all([keepGuestChatAfterSignIn(signedIn), keepGuestChatAfterSignIn(signedIn)])

    expect(mocks.claim).toHaveBeenCalledTimes(1)
  })
})
