import { onBeforeUnmount, watch } from 'vue'
import { useFollowedAnswer } from '@/composables/useFollowedAnswer'
import { useRepeatedLook } from '@/composables/useRepeatedLook'
import { fetchLiveChat, type LiveChatState } from '@/services/api/sharedChatApi'
import { recordThenShow, settledVersions } from '@/services/chat/laterVersions'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore, type Message } from '@/stores/history'
import { useSharedChatStore, type LaterVersion } from '@/stores/sharedChat'
import { chatGoneStatus } from '@/utils/chatAccessError'
import { conversationAccessOf } from '@/utils/sharedConversationLock'
import { personOf } from '@/utils/messagePeople'

/** Between two looks while the words of somebody's answer arrive. */
const READING_MS = 800
/** While an answer is due: a message waits, or a run waits for its person. */
const DUE_MS = 2000
/** People come and go without a message: their names are read this often. */
const PEOPLE_MS = 60_000
/** While nothing happens. The realtime channel makes the page look at once. */
const QUIET_MS = 5000

function pauseAfter(answer: LiveChatState['answer'], messages: Message[]): number {
  if (answer && !answer.mine && !answer.paused) return READING_MS
  return answer !== null || messages.some((message) => message.people?.waiting) ? DUE_MS : QUIET_MS
}

export interface SharedChatLiveOptions {
  /** This page streams an answer of the reader right now. */
  isStreaming: () => boolean
  /** Picks up the reader's own answer that a worker started. */
  resume: () => Promise<void>
  /** Records an answer that was asked for again as a version of the one before. */
  recordVersion: (version: LaterVersion, answerId: number, chatId: number) => Promise<void>
}

/**
 * Keeps a chat several people write in up to date while it is open: messages
 * of the others, an answer somebody else gets, word by word, the reader's own
 * answer once its turn comes, and a right that changed. It looks again and
 * again instead of holding a connection, so readers take no place away from
 * people who are being answered, and after sleep or a lost connection the
 * next look brings everything that was missed. An ordinary chat and a hidden
 * tab ask nothing.
 */
export function useSharedChatLive(options: SharedChatLiveOptions): void {
  const shared = useSharedChatStore()
  const history = useHistoryStore()
  const chats = useChatsStore()
  const followed = useFollowedAnswer()

  /** The reader's own answer this page already tried to pick up. */
  let pickedUp: string | null = null
  let peopleReadAt = Date.now()

  /** The page still shows the chat a request was sent for. */
  const isStill = (chatId: number): boolean => shared.active && shared.chatId === chatId

  const { lookNow, stop } = useRepeatedLook({
    wanted: () => shared.active,
    look,
    onReturn: () => void shared.loadMembers(),
  })

  async function look(): Promise<number> {
    const chatId = shared.chatId
    if (chatId === null) return QUIET_MS
    try {
      const state = await fetchLiveChat(chatId, followed.cursor())
      if (isStill(chatId)) await show(chatId, state)
      return pauseAfter(state.answer, history.messages)
    } catch (error) {
      if (chatGoneStatus(error) && isStill(chatId)) await closed(chatId)
      throw error
    }
  }

  async function show(chatId: number, state: LiveChatState): Promise<void> {
    const changed = conversationAccessOf(state.access) !== chats.conversationAccess
    if (changed) void chats.loadConversationAccess(chatId)
    if (changed || Date.now() - peopleReadAt >= PEOPLE_MS) {
      peopleReadAt = Date.now()
      void shared.loadMembers()
    }
    const following = shared.answer?.turn ?? null
    const ended = following !== null && state.answer?.turn !== following
    // The finished answer first, then its words leave: never a moment with neither.
    if (ended || state.mark !== shared.mark) await reload(chatId)
    if (!isStill(chatId)) return
    if (state.answer?.mine) await pickUp(chatId, state.answer.turn)
    followed.take(state.answer)
  }

  async function reload(chatId: number): Promise<void> {
    const before = shared.reads
    await history.loadMessages(chatId, 0, 50, true)
    if (shared.chatId !== chatId) return
    if (shared.reads === before) {
      throw new Error('The messages of the chat could not be read')
    }
    shared.loadUnknown(
      history.messages.map((message) => (message.people ? personOf(message.people) : null))
    )
    for (const settled of settledVersions(shared.versions, history.messages, shared.readerId)) {
      const { trackId, answerId } = settled
      if (answerId === null) {
        shared.versions.delete(trackId)
      } else {
        void recordThenShow({ shared, history }, { trackId, chatId }, () =>
          options.recordVersion(settled, answerId, chatId)
        )
      }
    }
  }

  /** A worker answers what the reader wrote while others were first. */
  async function pickUp(chatId: number, turn: string): Promise<void> {
    if (options.isStreaming() || pickedUp === turn) return
    pickedUp = turn
    if (history.activeRun === null) await reload(chatId)
    if (isStill(chatId)) await options.resume()
  }

  /** Nothing to follow here any more: one person writes in it now, or the reader may not read it. */
  async function closed(chatId: number): Promise<void> {
    followed.drop()
    await history.loadMessages(chatId, 0, 50, true)
    if (chats.activeChatId === chatId) await chats.loadConversationAccess(chatId)
  }

  watch([() => shared.active, () => shared.chatId], ([active]) => {
    followed.drop()
    pickedUp = null
    if (active) lookNow()
    else stop()
  })
  watch(() => shared.pokes, lookNow)
  onBeforeUnmount(followed.drop)
}
