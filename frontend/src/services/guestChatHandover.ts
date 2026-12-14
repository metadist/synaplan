/**
 * A guest who signs in keeps the guest chat (§0 #210).
 *
 * Every way of signing in ends in the auth store's sync, which calls
 * `keepGuestChatAfterSignIn()`. The guest session id is read at once, before
 * anything else may reset the guest store, and held under its own key until
 * the server has answered for good: a turn still answering (409), a network
 * error or a server error leave it for another try, the next sign-in or app
 * start included.
 */
import { claimGuestChat } from '@/services/api/guestChatHandoverApi'
import { ApiError } from '@/services/api/httpClient'
import { useNotification } from '@/composables/useNotification'
import { i18n, isSupportedLanguage, loadNamespaces } from '@/i18n'
import { GUEST_STORAGE_KEY } from '@/stores/guest'

export const GUEST_CHAT_TO_KEEP_KEY = 'synaplan.guestChatToKeep'

/** A turn of the guest chat may still be answering: try for about two minutes. */
export const KEEP_RETRY_MS = 5000
export const KEEP_TRIES = 24

let running: Promise<void> | null = null

function read(key: string): string | null {
  try {
    return localStorage.getItem(key)
  } catch {
    return null
  }
}

function write(key: string, value: string): void {
  try {
    localStorage.setItem(key, value)
  } catch {
    // localStorage unavailable: the handover below still runs once.
  }
}

/** Drop a guest chat that is still waiting to be kept, as on sign-out. */
export function forgetGuestChatToKeep(): void {
  try {
    localStorage.removeItem(GUEST_CHAT_TO_KEEP_KEY)
  } catch {
    // ignore
  }
}

function settled(error: unknown): boolean {
  return error instanceof ApiError && [400, 404].includes(error.status)
}

function wait(ms: number): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, ms))
}

/**
 * @param stillSignedIn whether the same person is still signed in; checked
 *   before every try, so a sign-out or an impersonation stops the handover.
 */
export function keepGuestChatAfterSignIn(stillSignedIn: () => boolean): Promise<void> {
  const guestSession = read(GUEST_STORAGE_KEY)
  if (guestSession) {
    write(GUEST_CHAT_TO_KEEP_KEY, guestSession)
  }
  if (running) {
    return running
  }
  const sessionId = read(GUEST_CHAT_TO_KEEP_KEY) ?? guestSession
  if (!sessionId) {
    return Promise.resolve()
  }
  running = handOver(sessionId, stillSignedIn).finally(() => {
    running = null
  })
  return running
}

async function handOver(sessionId: string, stillSignedIn: () => boolean): Promise<void> {
  const { useGuestStore } = await import('@/stores/guest')
  useGuestStore().$reset()

  for (let attempt = 1; attempt <= KEEP_TRIES; attempt++) {
    if (!stillSignedIn()) {
      return
    }
    try {
      const { chatId } = await claimGuestChat(sessionId)
      forgetGuestChatToKeep()
      await openKeptChat(chatId)
      return
    } catch (error) {
      if (settled(error)) {
        forgetGuestChatToKeep()
        return
      }
      if (!(error instanceof ApiError) || error.status !== 409) {
        return
      }
    }
    if (attempt < KEEP_TRIES) {
      await wait(KEEP_RETRY_MS)
    }
  }
}

async function openKeptChat(chatId: number): Promise<void> {
  const { useChatsStore } = await import('@/stores/chats')
  const chats = useChatsStore()
  await chats.loadChats()
  chats.setActiveChat(chatId)
  // The toast may fire while the sign-in page is still on screen, before the
  // chat texts are loaded.
  const locale = String(i18n.global.locale.value)
  if (isSupportedLanguage(locale)) {
    await loadNamespaces(locale, ['chat']).catch(() => undefined)
  }
  useNotification().success(i18n.global.t('chat.guestChatKept'))
}
