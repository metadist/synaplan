import type { useHistoryStore, Message } from '@/stores/history'
import type { LaterVersion, useSharedChatStore } from '@/stores/sharedChat'
import { personOf } from '@/utils/messagePeople'

/** What became of the answers a person asked for again while others were first. */
export interface SettledVersion extends LaterVersion {
  trackId: number
  /** Null when the answer will not come. */
  answerId: number | null
}

export function settledVersions(
  versions: ReadonlyMap<number, LaterVersion>,
  messages: readonly Message[],
  readerId: number | null
): SettledVersion[] {
  const settled: SettledVersion[] = []
  for (const [trackId, version] of versions) {
    if (!version.waits) continue
    const rows = messages.filter(
      (row) => row.people?.trackId === trackId && personOf(row.people) === readerId
    )
    const answer = rows.find((row) => row.role === 'assistant' && !row.isStreaming)
    if (rows.some((row) => row.people?.unanswered || row.people?.stopped)) {
      settled.push({ ...version, trackId, answerId: null })
    } else if (answer?.backendMessageId !== undefined) {
      settled.push({ ...version, trackId, answerId: answer.backendMessageId })
    }
  }
  return settled
}

/**
 * Records the new answer, then reads the chat again. Until then the server
 * lists the question a second time, and the page keeps that copy hidden.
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
  const known = shared.versions.get(turn.trackId)
  if (known) shared.versions.set(turn.trackId, { ...known, waits: false })
  await record()
  if (!known) return
  if (turn.chatId !== undefined && shared.isOpen(turn.chatId)) {
    await history.loadMessages(turn.chatId, 0, 50, true)
  }
  shared.versions.delete(turn.trackId)
}
