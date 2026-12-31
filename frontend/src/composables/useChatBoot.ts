import { nextTick, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAiConfigStore } from '@/stores/aiConfig'
import { useApprovalsStore } from '@/stores/approvals'
import { useAuthStore } from '@/stores/auth'
import { useChatsStore } from '@/stores/chats'
import { useGuestStore } from '@/stores/guest'
import { useHistoryStore, type Message } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'
import { useMediaJobsStore } from '@/stores/mediaJobs'
import { useUsageTaximeterStore } from '@/stores/usageTaximeter'
import { useFeedbackStore } from '@/stores/userFeedback'
import { useMemoriesStore } from '@/stores/userMemories'
import { isApprovalsEnabled } from '@/composables/useApprovalsFeature'
import {
  parseOpenMessageQuery,
  parsePositiveQueryId,
  type OpenMessageTarget,
} from '@/composables/useScrollToMessage'
import { newChatOpening } from '@/composables/useNewChatOpening'
import { requestComposerFocus } from '@/composables/useComposerTyping'
import { prefetchSseToken } from '@/services/api/chatApi'
import { mapApiMessageRow } from '@/utils/messageMapper'

export interface ChatBootOptions {
  /** True once the view has gone: every later step stops. */
  isUnmounted: () => boolean
  /** Reattach a turn that was still generating when the page loaded. */
  resumeRun: () => void
  scrollToBottom: (instant?: boolean) => void
  openFeatureGate: (key: string) => void
  remindAboutUpgrade: () => void
  /** Restore an incognito chat a reload of its tab left behind. */
  restoreIncognitoTab: () => Promise<unknown>
  focusMessage: (target: OpenMessageTarget) => Promise<void>
  /** The history load the chat-id watcher has in flight, if any. */
  watcherLoad: () => { chatId: number; done: Promise<void> } | null
  loadedChat: { get: () => number | null; set: (chatId: number) => void }
  pinnedAssistant: {
    openFreshThreadIfNeeded: () => Promise<void>
    markBootstrapped: () => void
  }
  /** The first chat selection is settled. */
  onSettled: () => void
}

interface BootContext {
  options: ChatBootOptions
  route: ReturnType<typeof useRoute>
  router: ReturnType<typeof useRouter>
  auth: ReturnType<typeof useAuthStore>
  chats: ReturnType<typeof useChatsStore>
  history: ReturnType<typeof useHistoryStore>
  incognito: ReturnType<typeof useIncognitoStore>
}

/** The realtime channels a chat needs: finished renders, approvals. */
export function subscribeChatRealtime(auth: ReturnType<typeof useAuthStore>): void {
  // Push resolves a finished render at once; the banner poll stays the fallback.
  const mediaJobs = useMediaJobsStore()
  void mediaJobs.subscribe(auth.user?.id)
  if (isApprovalsEnabled()) {
    const approvals = useApprovalsStore()
    void approvals.subscribe(auth.user?.id)
    if (auth.isAuthenticated) void approvals.load('pending')
  }
  // The Jobs tray shows renders already running in other chats.
  if (auth.isAuthenticated) void mediaJobs.loadActive()
}

async function startAsGuest(ctx: BootContext): Promise<void> {
  const { options, route, router, history } = ctx
  const guest = useGuestStore()
  await guest.initSession()
  if (options.isUnmounted()) return
  if (guest.chatId) {
    const rows = await guest.loadMessages()
    if (options.isUnmounted()) return
    if (rows.length > 0) {
      history.clear()
      // The same row mapper as a signed-in reload (issue #1070), so task
      // plans and generated media survive a guest's reload too.
      const loaded: Message[] = rows.map((row) => mapApiMessageRow(row))
      history.messages.push(...loaded)
      await nextTick()
      if (options.isUnmounted()) return
      options.scrollToBottom(true)
    }
    options.resumeRun()
  }
  if (options.isUnmounted()) return
  const restricted = route.query.restricted
  if (typeof restricted === 'string' && restricted) {
    options.openFeatureGate(restricted)
    void router.replace({ query: {} })
  }
  requestComposerFocus()
  options.remindAboutUpgrade()
  options.pinnedAssistant.markBootstrapped()
}

/**
 * Memories and feedbacks load in the background: the Memories button waits
 * for them, and the feedbacks draw the message badges.
 */
export function loadBadgesInBackground(): void {
  useMemoriesStore()
    .fetchMemories()
    .catch((err) => console.warn('⚠️ Failed to load memories in background:', err))
  useFeedbackStore()
    .fetchFeedbacks({ silent: true })
    .catch((err) => console.warn('⚠️ Failed to load feedbacks in background:', err))
}

/**
 * `/?chat=<id>` opens that chat, `&message=<id>` also scrolls to that
 * message. Both leave the address so a reload does not jump again.
 */
async function openDeepLink(
  ctx: BootContext,
  newChatAsked: boolean
): Promise<{ target: OpenMessageTarget | null; opened: boolean }> {
  const { options, route, router, chats } = ctx
  const target = parseOpenMessageQuery(route.query)
  const chatId = target?.chatId ?? parsePositiveQueryId(route.query.chat)
  if (chatId === null) return { target: null, opened: false }
  void router.replace({
    query: { ...route.query, chat: undefined, ...(target ? { message: undefined } : {}) },
  })
  // New chat was pressed while the lists loaded: that is what the person wants to see.
  if (newChatAsked) return { target: null, opened: true }
  if (target) await options.focusMessage(target)
  else chats.setActiveChat(chatId)
  return { target, opened: true }
}

/** The last chat opens with its history, or a new chat when there is none. */
async function openStartChat(ctx: BootContext): Promise<void> {
  const { options, chats, history, incognito } = ctx
  const chatId = chats.activeChatId
  const watcherLoad = options.watcherLoad()
  if (!chatId) {
    await chats.createChat('New Chat')
  } else if (watcherLoad?.chatId === chatId) {
    // The selection changed while the list loaded; the watcher loads it.
    await watcherLoad.done
  } else if (options.loadedChat.get() !== chatId && !incognito.active) {
    // An incognito session started during the boot keeps its transcript.
    await history.loadMessages(chatId)
    if (options.isUnmounted()) return
    if (chats.activeChatId !== null) options.loadedChat.set(chats.activeChatId)
    options.resumeRun()
  }
}

/** Whether New chat is pressed from now until `stop`, or while the chat is still opening. */
function noteNewChat(): { asked: () => boolean; stop: () => void } {
  let asked = newChatOpening.value
  const stop = watch(newChatOpening, (opening) => (asked ||= opening), { flush: 'sync' })
  return { asked: () => asked || newChatOpening.value, stop }
}

async function startSignedIn(ctx: BootContext): Promise<void> {
  const { options, chats, history } = ctx
  // The chat list needs nothing from the model catalog: both go out together.
  const aiConfig = useAiConfigStore()
  const newChat = noteNewChat()
  const chatsLoaded = chats.loadChats()
  const modelsLoaded = Promise.all([aiConfig.loadModels(), aiConfig.loadDefaults()])
  loadBadgesInBackground()
  await Promise.all([chatsLoaded, modelsLoaded]).finally(newChat.stop)
  // The user may have left already; route.query would be another page then.
  if (options.isUnmounted()) return
  await options.restoreIncognitoTab()
  if (options.isUnmounted()) return

  const link = await openDeepLink(ctx, newChat.asked())
  if (options.isUnmounted()) return
  // A message deep link loaded its chat's history already.
  if (!link.target) await openStartChat(ctx)
  if (options.isUnmounted()) return

  // A pinned assistant must not reopen an unrelated last chat; a `?chat=`
  // link keeps its chat. Send stays off until this settles.
  try {
    if (!link.opened) await options.pinnedAssistant.openFreshThreadIfNeeded()
  } finally {
    if (!options.isUnmounted()) {
      options.pinnedAssistant.markBootstrapped()
      options.onSettled()
    }
  }
  if (options.isUnmounted()) return

  const taximeter = useUsageTaximeterStore()
  if (taximeter.active) {
    void taximeter.loadSummary()
    taximeter.seedFromHistory(history.messages)
  }
  await nextTick()
  if (options.isUnmounted()) return
  if (!link.target) options.scrollToBottom(true)
  requestComposerFocus()
  // A warm SSE token: the first message of a session never waits for it.
  prefetchSseToken()
  options.remindAboutUpgrade()
}

/**
 * Opening the chat page: the realtime channels, then either the guest's
 * session or the signed-in user's chat list, a `?chat=` / `?message=` deep
 * link, the last chat or a new one, and the pinned assistant's thread.
 */
export function useChatBoot(options: ChatBootOptions) {
  const ctx: BootContext = {
    options,
    route: useRoute(),
    router: useRouter(),
    auth: useAuthStore(),
    chats: useChatsStore(),
    history: useHistoryStore(),
    incognito: useIncognitoStore(),
  }

  async function start(): Promise<void> {
    subscribeChatRealtime(ctx.auth)
    if (ctx.auth.isAuthenticated) await startSignedIn(ctx)
    else await startAsGuest(ctx)
  }

  return { start }
}
