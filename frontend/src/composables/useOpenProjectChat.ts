import { ref, watch } from 'vue'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'
import { useProjectChatsStore } from '@/stores/projectChats'
import { useSharedChatStore } from '@/stores/sharedChat'

/** At least one page of messages is read again. */
const MIN_MESSAGES = 50

/**
 * The chat beside a project follows who else reads it: read again, it becomes
 * one several people write in, or stops being one, without a reload. An
 * answer being written is not cut off: the chat follows when it is done.
 */
export function useOpenProjectChat() {
  const chats = useChatsStore()
  const history = useHistoryStore()
  const projectChats = useProjectChatsStore()
  const sharedChat = useSharedChatStore()
  /** The project whose open chat waits for the end of its answer. */
  const waiting = ref<string | null>(null)

  function follow(projectId: string): void {
    waiting.value = null
    const open = projectChats.chatsOf(projectId).find((chat) => chat.id === chats.activeChatId)
    if (!open) return
    const isShared = open.owner != null || open.shared === true
    if (isShared !== sharedChat.active) {
      if (history.hasLiveStream()) {
        waiting.value = projectId
        return
      }
      const count = Math.max(MIN_MESSAGES, history.messages.length)
      void history.loadMessages(open.id, 0, count, true)
    }
    if (sharedChat.active) void sharedChat.loadMembers()
  }

  watch(
    () => waiting.value !== null && !history.hasLiveStream(),
    (done) => {
      if (done && waiting.value !== null) follow(waiting.value)
    }
  )

  return { follow }
}
