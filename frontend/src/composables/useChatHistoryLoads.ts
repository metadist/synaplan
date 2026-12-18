/**
 * Which chat's history the view holds, and who loads the next one. The
 * chat-id watcher loads a chat's history on a switch unless a caller that
 * loads it itself (a send into a new chat, the pinned assistant, a message
 * link) asked it to skip that load.
 */
export function createChatHistoryLoads() {
  let skipNext = false
  let loadedChatId: number | null = null
  let watcherLoad: { chatId: number; done: Promise<void> } | null = null
  let bootSettled = false

  return {
    skip: {
      skipNext: () => {
        skipNext = true
      },
      release: () => {
        skipNext = false
      },
    },
    /** True once, when a skip was asked for; clears it. */
    takeSkip(): boolean {
      const skipped = skipNext
      skipNext = false
      return skipped
    },
    loadedChat: {
      get: (): number | null => loadedChatId,
      set: (chatId: number | null) => {
        loadedChatId = chatId
      },
    },
    /** The history load the chat-id watcher has in flight, if any. */
    watcherLoad: () => watcherLoad,
    async trackWatcherLoad(chatId: number, done: Promise<void>): Promise<void> {
      watcherLoad = { chatId, done }
      try {
        await done
      } finally {
        if (watcherLoad?.done === done) watcherLoad = null
      }
    },
    /** False until the page start has settled the first chat selection. */
    bootSettled: () => bootSettled,
    settleBoot: () => {
      bootSettled = true
    },
  }
}

export type ChatHistoryLoads = ReturnType<typeof createChatHistoryLoads>
