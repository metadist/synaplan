import type { Ref } from 'vue'
import { httpClient } from '@/services/api/httpClient'
import { useHistoryStore } from '@/stores/history'
import { useProjectChatsStore } from '@/stores/projectChats'
import { isDefaultChatTitle, type Chat } from '@/stores/chats'
import { hasComposerDraft } from '@/composables/useComposerDrafts'
import { chatGoneStatus } from '@/utils/chatAccessError'

/**
 * Empty chats are reused and tidied away without asking the person. The list
 * in this tab can be hours old: the person may have written into one of them
 * on another device since. So the list only suggests a chat, and the server
 * decides whether it is empty.
 */
export interface EmptyChatDeps {
  chats: Ref<Chat[]>
  activeChatId: Ref<number | null>
  invalidateInFlightChatsLoad: () => void
  removeDeletedChat: (chatId: number) => Promise<void>
  updateActiveChatSelection: (chatId: number | null) => void
  createChat: () => Promise<Chat | null>
  loadChats: () => Promise<void>
  loadRailChats: (reset?: boolean) => Promise<void>
}

const CHAT_NOT_EMPTY = 409

/** A chat the person pinned or shared is empty on purpose; the server keeps it too. */
function isKeptOnPurpose(chat: Chat): boolean {
  const shared = chat.shareSummary
  return (
    chat.pinned === true ||
    chat.isShared === true ||
    (!!shared && (shared.everyone || shared.people > 0 || shared.groups.length > 0))
  )
}

/** Still as it was made: no message, no name of its own, not pinned, not shared. */
function looksEmpty(chat: Chat): boolean {
  // Widget sessions are never considered empty for reuse
  if (chat.widgetSession) return false
  if (chat.messageCount && chat.messageCount > 0) return false
  if (chat.firstMessagePreview) return false
  if (isKeptOnPurpose(chat)) return false
  return isDefaultChatTitle(chat.title)
}

/** By name and status, as in {@link chatGoneStatus}. */
function wasRefused(error: unknown): boolean {
  const candidate = error as { name?: unknown; status?: unknown } | null
  return candidate?.name === 'ApiError' && candidate.status === CHAT_NOT_EMPTY
}

/** The sidebar has a list of its own: a chat that was kept has to be in both. */
async function reloadLists(deps: EmptyChatDeps): Promise<void> {
  await Promise.all([deps.loadChats(), deps.loadRailChats(true)])
}

/** @returns true when the server kept the chat because it is not empty */
async function tidyAwayChat(chatId: number, deps: EmptyChatDeps): Promise<boolean> {
  try {
    await httpClient(`/api/v1/chats/${chatId}?onlyIfEmpty=true`, { method: 'DELETE' })
  } catch (err: unknown) {
    if (wasRefused(err)) return true
    if (chatGoneStatus(err) === null) {
      console.warn('Failed to clean up empty chat:', err)
      return false
    }
  }
  await deps.removeDeletedChat(chatId)
  return false
}

/**
 * Delete chats that look empty. One with an unsent draft in this browser is
 * not asked for: the text would go with it. One that turns out to hold
 * something stays, without a message, and the lists are loaded again so it
 * shows up with its real title. The reload waits for all deletions, because
 * each of them discards a list that is still loading, and nobody waits for
 * the reload.
 */
async function tidyAwayEmptyChats(chatIds: number[], deps: EmptyChatDeps): Promise<void> {
  const spare = chatIds.filter((chatId) => !hasComposerDraft(chatId))
  if (spare.length === 0) return
  deps.invalidateInFlightChatsLoad()
  const kept = await Promise.all(spare.map((chatId) => tidyAwayChat(chatId, deps)))
  if (kept.includes(true)) void reloadLists(deps)
}

/**
 * The chat the person left goes while it is still as it was made. One they
 * named, pinned or shared stays, and so does one with an unsent draft.
 */
export async function tidyAwayIfLeftEmpty(chatId: number, deps: EmptyChatDeps): Promise<void> {
  const chat = deps.chats.value.find((item) => item.id === chatId)
  if (chat && looksEmpty(chat)) await tidyAwayEmptyChats([chatId], deps)
}

/**
 * Whether the person can start writing in this chat. A check that fails for
 * another reason (offline) does not stand in the way of a new chat.
 */
async function isEmptyOnServer(chatId: number): Promise<boolean> {
  try {
    const data = await httpClient<{ messages?: unknown[]; activeRun?: unknown }>(
      `/api/v1/chats/${chatId}/messages?limit=1`
    )
    return (data?.messages ?? []).length === 0 && !data?.activeRun
  } catch (err: unknown) {
    return chatGoneStatus(err) === null
  }
}

const opening = new WeakMap<EmptyChatDeps, { from: number | null; chat: Promise<Chat | null> }>()

/**
 * Reuse one empty chat and tidy the others away, or create a chat. A second
 * click while the server is still asked shares the first one's chat.
 */
export function openEmptyChat(deps: EmptyChatDeps): Promise<Chat | null> {
  const from = deps.activeChatId.value
  const running = opening.get(deps)
  if (running && running.from === from) return running.chat

  const chat = reuseOrCreate(deps).finally(() => {
    if (opening.get(deps)?.chat === chat) opening.delete(deps)
  })
  opening.set(deps, { from, chat })
  return chat
}

async function reuseOrCreate(deps: EmptyChatDeps): Promise<Chat | null> {
  const history = useHistoryStore()
  const projectChats = useProjectChatsStore()
  const refused = new Set<number>()

  for (;;) {
    const selected = deps.activeChatId.value
    const empty = deps.chats.value.filter(
      (chat) =>
        looksEmpty(chat) &&
        !refused.has(chat.id) &&
        // Never reuse a project chat.
        !projectChats.projectIdOfChat.has(chat.id) &&
        // #732: a cancelled stream leaves messages on screen while the list
        // still says empty; reuse would change nothing the person can see.
        !(chat.id === selected && history.messages.length > 0)
    )
    const reused = empty.find((chat) => chat.id === selected) ?? empty[0]
    if (!reused) return await deps.createChat()

    if (await isEmptyOnServer(reused.id)) {
      const others = empty.filter((chat) => chat.id !== reused.id).map((chat) => chat.id)
      void tidyAwayEmptyChats(others, deps)
      // A chat picked while the server was asked stays selected.
      if (deps.activeChatId.value === selected) deps.updateActiveChatSelection(reused.id)
      return reused
    }
    refused.add(reused.id)
    await reloadLists(deps)
  }
}
