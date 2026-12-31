import { ref } from 'vue'
import { useAiConfigStore } from '@/stores/aiConfig'
import { useAuthStore } from '@/stores/auth'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'
import { useProjectChatsStore } from '@/stores/projectChats'
import { useProjectsStore } from '@/stores/projects'
import { loadBadgesInBackground, subscribeChatRealtime } from '@/composables/useChatBoot'
import { parsePositiveQueryId } from '@/composables/useScrollToMessage'
import { prefetchSseToken } from '@/services/api/chatApi'
import type { ChatHistoryLoads } from '@/composables/useChatHistoryLoads'
import type { ProjectChatItem } from '@/services/api/projectsApi'

/**
 * The chat a project page opens: the one its link names when that chat is in
 * the project, else the chat the person wrote in last. None when the project
 * has no chat yet.
 */
export function projectChatToOpen(chats: ProjectChatItem[], asked: unknown): number | null {
  const wished = parsePositiveQueryId(asked)
  if (wished !== null && chats.some((chat) => chat.id === wished)) return wished
  let latest: ProjectChatItem | null = null
  for (const chat of chats) {
    if (latest === null || Date.parse(chat.updatedAt) > Date.parse(latest.updatedAt)) latest = chat
  }
  return latest?.id ?? null
}

export interface ProjectChatBootOptions {
  projectId: () => string
  /** The chat the page's address asks for, if any. */
  askedChat: () => unknown
  loads: ChatHistoryLoads
  /** The pinned assistant has nothing to decide on a project page. */
  markBootstrapped: () => void
  isUnmounted: () => boolean
  /** Right before the chat area is there, with the chat it will show. */
  beforeShown?: (chatId: number) => void
}

/**
 * Opening the chat of a project page: the realtime channels, the chat list
 * and the models, then the project's chat with its history. The chat area is
 * shown once `ready`: until then the history still holds the chat of the
 * page the person came from.
 */
export function useProjectChatBoot(options: ProjectChatBootOptions) {
  const auth = useAuthStore()
  const chats = useChatsStore()
  const history = useHistoryStore()
  const projectChats = useProjectChatsStore()
  const projects = useProjectsStore()
  const ready = ref(false)
  const failed = ref(false)
  /** The chat this start made itself, because the project had none to open. */
  let firstChat: number | null = null

  /** @param passOver chats of the project that are not opened; asked once the list is there */
  async function start(passOver: (chatId: number) => boolean = () => false): Promise<void> {
    ready.value = false
    failed.value = false
    firstChat = null
    const projectId = options.projectId()
    subscribeChatRealtime(auth)
    loadBadgesInBackground()
    try {
      const aiConfig = useAiConfigStore()
      await Promise.all([
        projectChats.refresh(projectId),
        chats.loadChats(),
        aiConfig.loadModels(),
        aiConfig.loadDefaults(),
      ])
      if (options.isUnmounted()) return
      const open = projectChats.chatsOf(projectId).filter((chat) => !passOver(chat.id))
      const existing = projectChatToOpen(open, options.askedChat())
      const chatId = existing ?? (await projectChats.create(projectId)).id
      if (options.isUnmounted()) return
      // What the history holds belongs to another chat: a failed load must
      // not show it under this one.
      history.clear()
      chats.setActiveChat(chatId)
      await history.loadMessages(chatId)
      if (options.isUnmounted()) return
      options.loads.loadedChat.set(chatId)
      options.loads.settleBoot()
      options.markBootstrapped()
      if (existing === null) firstChat = chatId
      options.beforeShown?.(chatId)
      ready.value = true
      prefetchSseToken()
    } catch {
      // Somebody who was taken out of the project gets the page's word for it, not this one.
      const there = await projects.stillThere(projectId)
      if (there && !options.isUnmounted()) failed.value = true
    }
  }

  return { ready, failed, start, firstChat: () => firstChat }
}
