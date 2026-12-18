import { nextTick } from 'vue'

import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'

/** The chat-id watcher's history load, which a caller may skip once. */
export interface SkippableHistoryLoad {
  skipNext: () => void
  release: () => void
}

/**
 * Opens the thread a question from Smart Search goes to. Resolves false
 * when there is none or it could not be opened.
 */
export function useSearchAskThread(historyLoad: SkippableHistoryLoad) {
  const chatsStore = useChatsStore()
  const historyStore = useHistoryStore()
  const incognitoStore = useIncognitoStore()

  return async (): Promise<boolean> => {
    // An incognito session stays incognito: the question joins the current
    // in-memory conversation instead of a new, stored chat.
    if (incognitoStore.active) {
      return true
    }

    const previousChatId = chatsStore.activeChatId
    // The chat-id watcher reloads history and would replace an optimistic
    // user message. Skip that reload, load the empty thread ourselves, then send.
    historyLoad.skipNext()
    try {
      const chat = await chatsStore.findOrCreateEmptyChat()
      await nextTick()
      if (!chat || chat.id === previousChatId) {
        historyLoad.release()
      }
      if (!chat) {
        return false
      }
      await historyStore.loadMessages(chat.id)
      return true
    } catch {
      // A failed open must not leave the skip set: the next chat switch would
      // show no history. Resolving false hands the question back to the composer.
      historyLoad.release()
      return false
    }
  }
}
