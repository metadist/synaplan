import { nextTick, watch, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'
import { useNotification } from '@/composables/useNotification'
import { openSourceMessage, type OpenMessageTarget } from '@/composables/useScrollToMessage'
import type { HistoryLoadSkip } from '@/composables/usePinnedAssistantThread'

export interface MessageFocusOptions {
  container: Ref<HTMLElement | null>
  historyLoad: HistoryLoadSkip
  /** The chat whose history the view has loaded, shared with its chat-id watcher. */
  loadedChat: { get: () => number | null; set: (chatId: number) => void }
  /** Runs once the focus loaded a chat's history itself. */
  onHistoryLoaded: () => void
  beforeScroll: () => void
  afterScroll: () => void
  isUnmounted: () => boolean
}

/**
 * Opening one message (`[Message:ID]` badges, `/?chat=&message=`): switch to
 * its chat, load older pages until it is there, and scroll it into view. One
 * focus runs at a time; a newer one cancels the older.
 */
export function useMessageFocus(options: MessageFocusOptions) {
  const { t } = useI18n()
  const { info: notifyInfo } = useNotification()
  const authStore = useAuthStore()
  const chatsStore = useChatsStore()
  const historyStore = useHistoryStore()

  let generation = 0
  let queue: Promise<void> = Promise.resolve()
  let suppressBottomScroll = false

  const idle = useHistoryIdle()
  const prepareChat = (chatId: number, isCancelled: () => boolean) =>
    prepareFocusChat(options, idle.wait, chatId, isCancelled)

  function findLoadedMessageElement(messageId: number): HTMLElement | null {
    const root = options.container.value
    if (!root) return null
    return root.querySelector<HTMLElement>(
      `[data-testid="message-container"][data-message-id="${messageId}"]`
    )
  }

  function enqueue(target: OpenMessageTarget): Promise<void> {
    const mine = ++generation
    const isCancelled = () => mine !== generation || options.isUnmounted()
    const run = queue.then(async () => {
      if (isCancelled() || !authStore.isAuthenticated) return
      suppressBottomScroll = true
      try {
        await openSourceMessage(target, {
          ensureChatReady: (chatId) => prepareChat(chatId, isCancelled),
          isMessageLoaded: (messageId) =>
            historyStore.messages.some((message) => message.backendMessageId === messageId),
          hasMoreMessages: () => historyStore.hasMoreMessages,
          loadOlderMessages: async () => {
            const chatId = chatsStore.activeChatId
            if (chatId === null) return
            await historyStore.loadMoreMessages(chatId)
          },
          loadedCount: () => historyStore.messages.length,
          findElement: findLoadedMessageElement,
          nextTick: () => nextTick(),
          beforeScroll: options.beforeScroll,
          afterScroll: options.afterScroll,
          notifyMissing: () => {
            notifyInfo(t('messageRefs.notFound'))
          },
          isCancelled,
        })
      } finally {
        if (mine === generation) suppressBottomScroll = false
      }
    })
    queue = run.then(
      () => undefined,
      () => undefined
    )
    return run
  }

  /** `[Message:ID]` badges dispatch `open-message-reference` with the target. */
  function onReferenceEvent(event: Event): void {
    const detail: unknown = (event as CustomEvent<unknown>).detail
    if (typeof detail !== 'object' || detail === null) return
    const { chatId, messageId } = detail as { chatId?: unknown; messageId?: unknown }
    // The message id ends up in a CSS selector: take positive integers only.
    if (!isPositiveId(chatId) || !isPositiveId(messageId)) return
    void enqueue({ chatId, messageId })
  }

  /** The focus count when a chat load starts, for `yieldsBottomScroll`. */
  function current(): number {
    return generation
  }

  /**
   * A chat load that began before a message focus was requested must not pull
   * the view back to the bottom once that focus has already scrolled.
   */
  function yieldsBottomScroll(focusAtStart: number): boolean {
    return suppressBottomScroll || generation !== focusAtStart
  }

  function dispose(): void {
    idle.releaseAll()
  }

  return { enqueue, onReferenceEvent, current, yieldsBottomScroll, dispose }
}

function isPositiveId(value: unknown): value is number {
  return typeof value === 'number' && Number.isSafeInteger(value) && value > 0
}

/** Waits for the history store to finish loading; `releaseAll` frees every waiter. */
function useHistoryIdle() {
  const historyStore = useHistoryStore()
  const stops = new Set<() => void>()

  function wait(): Promise<void> {
    if (!historyStore.isLoadingMessages) return Promise.resolve()
    return new Promise((resolve) => {
      let settled = false
      let stop: (() => void) | undefined
      const finish = () => {
        if (settled) return
        settled = true
        stop?.()
        stops.delete(finish)
        resolve()
      }
      stop = watch(
        () => historyStore.isLoadingMessages,
        (loading) => {
          if (!loading) finish()
        }
      )
      stops.add(finish)
      if (!historyStore.isLoadingMessages) finish()
    })
  }

  function releaseAll(): void {
    for (const stop of stops) stop()
    stops.clear()
  }

  return { wait, releaseAll }
}

/** Puts the focused message's chat on screen with its history loaded. */
async function prepareFocusChat(
  options: MessageFocusOptions,
  waitForMessagesIdle: () => Promise<void>,
  chatId: number,
  isCancelled: () => boolean
): Promise<'ready' | 'gone'> {
  const chatsStore = useChatsStore()
  const historyStore = useHistoryStore()
  const incognitoStore = useIncognitoStore()
  if (isCancelled()) return 'ready'

  if (incognitoStore.active) {
    await incognitoStore.endSession()
    await nextTick()
    if (historyStore.isLoadingMessages) await waitForMessagesIdle()
    await nextTick()
  }
  if (isCancelled()) return 'ready'

  if (chatsStore.activeChatId !== chatId) {
    options.historyLoad.skipNext()
    chatsStore.setActiveChat(chatId)
    await nextTick()
    if (historyStore.isLoadingMessages) await waitForMessagesIdle()
  }
  if (isCancelled()) return 'ready'
  if (chatsStore.activeChatId !== chatId) return 'gone'
  if (historyStore.isLoadingMessages) await waitForMessagesIdle()
  if (isCancelled()) return 'ready'
  if (chatsStore.activeChatId !== chatId) return 'gone'

  if (options.loadedChat.get() !== chatId) {
    await historyStore.loadMessages(chatId)
    if (isCancelled()) return 'ready'
    if (chatsStore.activeChatId !== chatId) return 'gone'
    options.loadedChat.set(chatId)
    options.onHistoryLoaded()
  }

  await nextTick()
  return chatsStore.activeChatId === chatId ? 'ready' : 'gone'
}
