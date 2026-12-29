import type { useHistoryStore } from '@/stores/history'
import type { useSharedChatStore } from '@/stores/sharedChat'

/**
 * Records a new answer as a version of the one before, then reads a chat
 * several people write in again. Until then the server lists the question a
 * second time, and the page keeps that copy hidden. The answer to a message
 * that had to wait is recorded by the server.
 */
export async function recordThenShow(
  stores: {
    shared: ReturnType<typeof useSharedChatStore>
    history: ReturnType<typeof useHistoryStore>
  },
  turn: { trackId: number; chatId: number | undefined },
  record: () => Promise<void>
): Promise<void> {
  const { shared, history } = stores
  await record()
  if (!shared.askedAgain.has(turn.trackId)) return
  if (turn.chatId !== undefined && shared.isOpen(turn.chatId)) {
    await history.loadMessages(turn.chatId, 0, 50, true)
  }
  shared.askedAgain.delete(turn.trackId)
}
