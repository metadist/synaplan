import { nextTick, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'
import { useUsageTaximeterStore } from '@/stores/usageTaximeter'
import { requestComposerFocus } from '@/composables/useComposerTyping'
import {
  parseOpenMessageQuery,
  parsePositiveQueryId,
  type OpenMessageTarget,
} from '@/composables/useScrollToMessage'
import type { ChatHistoryLoads } from '@/composables/useChatHistoryLoads'

export interface ChatSwitchOptions {
  loads: ChatHistoryLoads
  isStreaming: () => boolean
  run: { detach: () => void; forget: () => void; resume: () => void }
  clearQuote: () => void
  focus: {
    current: () => number
    yieldsBottomScroll: (atStart: number) => boolean
    enqueue: (target: OpenMessageTarget) => Promise<void>
  }
  scrollToBottom: (instant?: boolean) => void
}

type SwitchContext = ChatSwitchOptions & {
  chats: ReturnType<typeof useChatsStore>
  history: ReturnType<typeof useHistoryStore>
  incognito: ReturnType<typeof useIncognitoStore>
  taximeter: ReturnType<typeof useUsageTaximeterStore>
}

/** Land at the newest message unless a message link holds the view. */
async function settleView(ctx: SwitchContext, focusAtStart: number): Promise<void> {
  await nextTick()
  if (!ctx.focus.yieldsBottomScroll(focusAtStart)) ctx.scrollToBottom(true)
  requestComposerFocus()
}

/**
 * Turning incognito on swaps the transcript for an in-memory one; turning
 * it off brings the stored chat back.
 */
async function onIncognitoChange(ctx: SwitchContext, active: boolean): Promise<void> {
  const focusAtStart = ctx.focus.current()
  // Detach a running turn, as a chat switch does.
  if (ctx.isStreaming()) ctx.run.detach()
  ctx.clearQuote()
  ctx.history.clear()
  ctx.loads.loadedChat.set(null)
  if (!active && ctx.chats.activeChatId) {
    await ctx.history.loadMessages(ctx.chats.activeChatId)
    if (ctx.chats.activeChatId !== null) ctx.loads.loadedChat.set(ctx.chats.activeChatId)
  }
  await settleView(ctx, focusAtStart)
}

/**
 * An empty chat the person left for one with messages is deleted quietly. This
 * tab may not know yet what was written into it elsewhere: the server checks.
 */
async function dropLeftEmptyChat(
  ctx: SwitchContext,
  oldId: number,
  newId: number | null
): Promise<void> {
  const isEmpty = (chat?: { messageCount?: number }) =>
    !!chat && (chat.messageCount === 0 || chat.messageCount === undefined)
  const oldChat = ctx.chats.chats.find((chat) => chat.id === oldId)
  const newChat = ctx.chats.chats.find((chat) => chat.id === newId)
  // Two empty chats in a row are rapid New chat clicks: keep both.
  if (isEmpty(oldChat) && ctx.history.messages.length === 0 && !isEmpty(newChat)) {
    // The composer stores what was typed for the chat being left in this
    // same tick, and a chat with a draft is not tidied away.
    await nextTick()
    await ctx.chats.tidyAwayLeftChat(oldId)
  }
}

async function onChatChange(
  ctx: SwitchContext,
  newId: number | null,
  oldId: number | null
): Promise<void> {
  const focusAtStart = ctx.focus.current()
  const switched = oldId !== newId
  // The first selection while the page starts is the list arriving, not a
  // pick: an incognito session started meanwhile keeps its transcript.
  const bootUnderIncognito = oldId == null && !ctx.loads.bootSettled() && ctx.incognito.active
  // Picking a chat while incognito ends the session.
  if (switched && ctx.incognito.active && !bootUnderIncognito) void ctx.incognito.endSession()
  // A switch detaches a running turn (issue #1223); the backend finishes it.
  if (switched && ctx.isStreaming()) ctx.run.detach()
  if (oldId && switched) await dropLeftEmptyChat(ctx, oldId, newId)
  if (!newId) return

  // loadMessages replaces the history, so it is not cleared first: a failed
  // load must not leave an empty chat.
  if (switched) ctx.loads.loadedChat.set(null)
  // Taken first: a skip asked for is used up even under incognito.
  const tookSkip = ctx.loads.takeSkip()
  const skipped = tookSkip || bootUnderIncognito
  if (!skipped) {
    await ctx.loads.trackWatcherLoad(newId, ctx.history.loadMessages(newId))
    if (ctx.chats.activeChatId === newId) ctx.loads.loadedChat.set(newId)
  }
  // A different chat is a different run. Whoever skipped the load resumes
  // and seeds the taximeter after loading it.
  ctx.run.forget()
  if (!skipped) {
    ctx.run.resume()
    if (ctx.taximeter.active) ctx.taximeter.seedFromHistory(ctx.history.messages)
  }
  await settleView(ctx, focusAtStart)
}

/** Switching chats: loading the picked chat's history, and incognito on and off. */
export function useChatSwitch(options: ChatSwitchOptions): void {
  const ctx: SwitchContext = {
    ...options,
    chats: useChatsStore(),
    history: useHistoryStore(),
    incognito: useIncognitoStore(),
    taximeter: useUsageTaximeterStore(),
  }

  watch(
    () => ctx.incognito.active,
    (active) => onIncognitoChange(ctx, active)
  )
  watch(
    () => ctx.chats.activeChatId,
    (newId, oldId) => onChatChange(ctx, newId, oldId)
  )
}

/**
 * A `?chat=` / `?message=` link opened while the chat page is open: the page
 * stays mounted when only the query changes (Smart Search, a project's New
 * chat).
 */
export function useChatQueryLinks(options: {
  /** True once the page start has decided on the pinned assistant. */
  isBootstrapped: () => boolean
  focus: (target: OpenMessageTarget) => Promise<void>
}): void {
  const route = useRoute()
  const router = useRouter()
  const chats = useChatsStore()

  watch(
    () => [route.query.chat, route.query.message] as const,
    () => {
      if (!options.isBootstrapped()) return
      const target = parseOpenMessageQuery(route.query)
      const chatId = target?.chatId ?? parsePositiveQueryId(route.query.chat)
      if (chatId === null) return
      void router.replace({
        query: { ...route.query, chat: undefined, ...(target ? { message: undefined } : {}) },
      })
      if (target) void options.focus(target)
      else chats.setActiveChat(chatId)
    }
  )
}
