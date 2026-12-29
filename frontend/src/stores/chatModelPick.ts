import { defineStore } from 'pinia'
import { ref } from 'vue'
import { useAuthStore } from '@/stores/auth'

const STORAGE_KEY = 'synaplan_chat_model_picks'

/** What a pick is for: a chat, the chat that is about to start, or the incognito session. */
export type PickPlace = number | 'new' | 'incognito'

interface StoredPicks {
  /** Whose picks these are: another account in this browser never reads them. */
  userId: number
  /** Model id by chat id. */
  byChat: Record<string, number>
}

function read(userId: number): Record<string, number> {
  try {
    const stored = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? 'null') as StoredPicks | null
    return stored?.userId === userId && stored.byChat ? stored.byChat : {}
  } catch {
    return {}
  }
}

/**
 * The chat model a person picked in the composer.
 *
 * Without a pick the next message uses the default chat model of the active
 * model mix. A pick can be remembered for its chat in this browser, so it is
 * still there after a reload. Every successful mix apply and every change of
 * the signed-in account clear all of them: a mix is never bypassed by a
 * leftover selection. Which chats remember is up to `useComposerModelPick`.
 */
export const useChatModelPickStore = defineStore('chatModelPick', () => {
  const auth = useAuthStore()
  /**
   * The pick of the place on screen; without a model it is the default.
   * `recalled`: it comes from this browser's memory, not from this page.
   */
  const current = ref<{
    place: PickPlace
    modelId: number | null
    recalled?: boolean
  } | null>(null)

  function remembered(chatId: number): number | null {
    const userId = auth.user?.id
    const modelId = userId ? read(userId)[chatId] : undefined
    return typeof modelId === 'number' ? modelId : null
  }

  /** Keep this pick for the chat; null goes back to the default and forgets it. */
  function remember(chatId: number, modelId: number | null): void {
    const userId = auth.user?.id
    if (!userId) return
    // Read again on every write: another tab may have added a chat meanwhile.
    const byChat = { ...read(userId) }
    if (modelId === null) delete byChat[chatId]
    else byChat[chatId] = modelId
    try {
      localStorage.setItem(STORAGE_KEY, JSON.stringify({ userId, byChat } satisfies StoredPicks))
    } catch {
      // Without storage the pick still holds until the person leaves the chat.
    }
  }

  /** Drop the pick on screen and every remembered one. */
  const clear = () => {
    current.value = null
    try {
      localStorage.removeItem(STORAGE_KEY)
    } catch {
      // Storage unavailable: nothing was remembered either.
    }
  }

  return {
    current,
    remembered,
    remember,
    clear,
  }
})
