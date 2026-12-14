/**
 * A guest who signs in keeps the guest chat (§0 #210).
 *
 * Every way of signing in ends in the auth store's sync, which calls
 * `keepGuestChatAfterSignIn()`. The guest session id is read at once, before
 * anything else may reset the guest store, and held under its own key,
 * together with the account that signed in, until the server has answered for
 * good: a turn still answering (409), a network error or a server error leave
 * it for another try, the next app start included. Only that account ever
 * gets the chat: another account that signs in here drops the entry.
 */
import { claimGuestChat } from '@/services/api/guestChatHandoverApi'
import { ApiError } from '@/services/api/httpClient'
import { useNotification, type Notification } from '@/composables/useNotification'
import { i18n, isSupportedLanguage, loadNamespaces } from '@/i18n'
import { GUEST_STORAGE_KEY } from '@/stores/guest'

export const GUEST_CHAT_TO_KEEP_KEY = 'synaplan.guestChatToKeep'

/** A turn of the guest chat may still be answering: try for about two minutes. */
export const KEEP_RETRY_MS = 5000
export const KEEP_TRIES = 24

/** A notice that offers to open the chat stays long enough to be used. */
const NOTICE_WITH_ACTION_MS = 10000

interface ChatToKeep {
  sessionId: string
  userId: number
}

let running: { key: string; done: Promise<void> } | null = null
/** Raised whenever the waiting chat is dropped, so a handover in flight stops. */
let generation = 0

function read(key: string): string | null {
  try {
    return localStorage.getItem(key)
  } catch {
    return null
  }
}

function readWaiting(): ChatToKeep | null {
  const raw = read(GUEST_CHAT_TO_KEEP_KEY)
  if (!raw) return null
  try {
    const parsed: unknown = JSON.parse(raw)
    if (typeof parsed !== 'object' || parsed === null) return null
    const { sessionId, userId } = parsed as Record<string, unknown>
    return typeof sessionId === 'string' && typeof userId === 'number'
      ? { sessionId, userId }
      : null
  } catch {
    return null
  }
}

function storeWaiting(chat: ChatToKeep): void {
  try {
    localStorage.setItem(GUEST_CHAT_TO_KEEP_KEY, JSON.stringify(chat))
  } catch {
    // localStorage unavailable: the handover below still runs once.
  }
}

function clearWaiting(): void {
  try {
    localStorage.removeItem(GUEST_CHAT_TO_KEEP_KEY)
  } catch {
    // ignore
  }
}

/**
 * Drop a guest chat that is still waiting to be kept, as on sign-out, and
 * stop a handover that is still trying.
 */
export function forgetGuestChatToKeep(): void {
  generation++
  running = null
  clearWaiting()
}

function settled(error: unknown): boolean {
  return error instanceof ApiError && [400, 404].includes(error.status)
}

function wait(ms: number): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, ms))
}

/**
 * @param userId the account that is signed in now.
 * @param stillSignedIn whether that same account is still signed in; checked
 *   before every try, so a sign-out, another account or an impersonation
 *   stops the handover.
 */
export function keepGuestChatAfterSignIn(
  userId: number,
  stillSignedIn: () => boolean
): Promise<void> {
  const guestSession = read(GUEST_STORAGE_KEY)
  const chat = guestSession ? { sessionId: guestSession, userId } : readWaiting()
  if (!chat) {
    return Promise.resolve()
  }
  if (chat.userId !== userId) {
    // It waited for another account: it goes to nobody else.
    forgetGuestChatToKeep()
    return Promise.resolve()
  }
  const key = `${chat.userId}:${chat.sessionId}`
  if (running?.key === key) {
    return running.done
  }
  if (guestSession) {
    storeWaiting(chat)
  }
  const run = ++generation
  const done = handOver(chat.sessionId, run, stillSignedIn).finally(() => {
    if (running?.done === done) {
      running = null
    }
  })
  running = { key, done }
  return done
}

async function handOver(
  sessionId: string,
  run: number,
  stillSignedIn: () => boolean
): Promise<void> {
  const { useGuestStore } = await import('@/stores/guest')
  useGuestStore().$reset()

  for (let attempt = 1; attempt <= KEEP_TRIES; attempt++) {
    if (run !== generation || !stillSignedIn()) {
      return
    }
    try {
      const { chatId } = await claimGuestChat(sessionId)
      if (run !== generation) {
        return
      }
      clearWaiting()
      if (stillSignedIn()) {
        await showKeptChat(chatId, attempt === 1)
      }
      return
    } catch (error) {
      if (run !== generation) {
        return
      }
      if (settled(error)) {
        clearWaiting()
        return
      }
      if (!(error instanceof ApiError) || error.status !== 409) {
        return
      }
      if (attempt === 1) {
        await say('info', 'chat.guestChatPending')
      }
    }
    if (attempt < KEEP_TRIES) {
      await wait(KEEP_RETRY_MS)
    }
  }
}

/**
 * Right after sign-in the kept chat opens. After a wait the person may
 * already be working in another chat: then it only opens when that chat is
 * still empty, and the notice offers to open it otherwise.
 */
async function showKeptChat(chatId: number, rightAfterSignIn: boolean): Promise<void> {
  const { useChatsStore } = await import('@/stores/chats')
  const chats = useChatsStore()
  // The desktop menu pages on its own list: without this the kept chat is
  // missing there until the next reload.
  await Promise.all([chats.loadChats(), chats.loadRailChats(true)])
  const busyElsewhere =
    !rightAfterSignIn && chats.activeChatId !== chatId && (chats.activeChat?.messageCount ?? 0) > 0
  if (!busyElsewhere) {
    chats.setActiveChat(chatId)
    await say('success', 'chat.guestChatKept')
    return
  }
  await say('success', 'chat.guestChatKept', {
    label: 'chat.guestChatOpen',
    onClick: () => chats.setActiveChat(chatId),
  })
}

/**
 * The notice may fire while the sign-in page is still on screen, before the
 * chat texts are loaded.
 */
async function say(
  type: Notification['type'],
  messageKey: string,
  action?: { label: string; onClick: () => void }
): Promise<void> {
  const locale = String(i18n.global.locale.value)
  if (isSupportedLanguage(locale)) {
    await loadNamespaces(locale, ['chat']).catch(() => undefined)
  }
  useNotification().push({
    type,
    message: i18n.global.t(messageKey),
    action: action ? { label: i18n.global.t(action.label), onClick: action.onClick } : undefined,
    duration: action ? NOTICE_WITH_ACTION_MS : undefined,
  })
}
