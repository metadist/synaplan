import type { Message } from '@/stores/history'
import { IN_PROGRESS_TURN_ID } from '@/utils/inProgressTurn'
import { mergeSharedTranscript } from '@/utils/sharedTranscript'

/**
 * How the messages a page already shows and a freshly loaded transcript
 * become one list.
 */

/**
 * Whether a message is a live, client-owned stream.
 *
 * The synthetic in-progress bubble carries `isStreaming` too, but it is not
 * live state the client owns — it is re-rendered from the server on every
 * in-progress poll. Treating it as a stream to preserve would keep the stale
 * copy and drop the fresh one, freezing the task cards it exists to update.
 */
export function isLiveStream(message: Message): boolean {
  return true === message.isStreaming && message.id !== IN_PROGRESS_TURN_ID
}

/** Client-owned row (uuid). Server rows use `backend-<id>`; the synthetic in-progress bubble does not. */
function isLocalTurnId(id: string): boolean {
  return id !== IN_PROGRESS_TURN_ID && !id.startsWith('backend-')
}

/**
 * Turns this response must not overwrite.
 *
 * - Still streaming, or streaming when the request was sent (the answer can
 *   finish before a slow GET returns).
 * - Created while the request was in flight (local uuid), even if it already
 *   finished. Hydrated `backend-*` rows are not included, so a load-more that
 *   lands in the same window does not pin the whole list.
 */
export function protectedTurnIds(
  current: Message[],
  idsAtFetch: ReadonlySet<string>,
  liveIdsAtFetch: ReadonlySet<string>
): Set<string> {
  const protectedIds = new Set<string>()
  for (const message of current) {
    if (liveIdsAtFetch.has(message.id)) {
      protectedIds.add(message.id)
      continue
    }
    if (!idsAtFetch.has(message.id) && isLocalTurnId(message.id)) {
      protectedIds.add(message.id)
    }
  }
  return protectedIds
}

/** Concatenated text content of a message, used for duplicate detection. */
function messageTextContent(message: Message): string {
  return message.parts
    .filter((part) => part.type === 'text')
    .map((part) => (part.content ?? '').trim())
    .join('\n')
}

/**
 * Merge a freshly hydrated history snapshot with the live message list when a
 * load resolves while a streaming exchange is in flight (see `loadMessages`).
 * The snapshot replaces everything EXCEPT the in-flight tail: the streaming
 * message(s) plus the locally added user message(s) of that exchange directly
 * preceding them (added by `addMessage` with a local uuid and no backend id
 * yet).
 *
 * Trailing snapshot rows that duplicate the tail are dropped — the live copy
 * wins, because ChatView still references it by its local id (error status,
 * post-stream reconciliation) and it carries the newest streamed content:
 *  - same local id or same persisted backend id (turn row persisted mid-stream),
 *  - the synthetic in-progress bubble (the live stream already renders it),
 *  - a user row with the same NON-EMPTY text as a not-yet-acknowledged local
 *    user message (the send was persisted before the response was built).
 * Only the trailing overlap is scanned, so older history rows with
 * coincidentally identical text are never dropped. Empty text is excluded from
 * that last rule: a file-only send carries no text, and matching on "" would
 * make every attachment-only prompt look like a duplicate of every other one.
 */
export function mergeHydrationWithStreamingTail(
  snapshot: Message[],
  current: Message[],
  protectedIds?: ReadonlySet<string>
): Message[] {
  // A live stream anchors the tail. So does a turn that was live when this
  // request started and has since finished: the snapshot was read before the
  // answer was stored, and dropping it leaves the user prompt with no reply.
  let tailStart = current.findIndex(isLiveStream)
  if (tailStart === -1 && protectedIds && protectedIds.size > 0) {
    tailStart = current.findIndex((message) => protectedIds.has(message.id))
  }
  if (tailStart === -1) return snapshot
  while (
    tailStart > 0 &&
    current[tailStart - 1].role === 'user' &&
    current[tailStart - 1].backendMessageId === undefined
  ) {
    tailStart--
  }
  const tail = current.slice(tailStart)

  const tailIds = new Set(tail.map((message) => message.id))
  const tailBackendIds = new Set(
    tail.map((message) => message.backendMessageId).filter((id): id is number => id !== undefined)
  )
  const tailUserTexts = new Set(
    tail
      .filter((message) => message.role === 'user' && message.backendMessageId === undefined)
      .map(messageTextContent)
      .filter((text) => text !== '')
  )

  const duplicatesTail = (message: Message): boolean =>
    tailIds.has(message.id) ||
    message.id === IN_PROGRESS_TURN_ID ||
    (message.backendMessageId !== undefined && tailBackendIds.has(message.backendMessageId)) ||
    (message.role === 'user' && tailUserTexts.has(messageTextContent(message)))

  let snapshotEnd = snapshot.length
  while (snapshotEnd > 0 && duplicatesTail(snapshot[snapshotEnd - 1])) {
    snapshotEnd--
  }

  return [...snapshot.slice(0, snapshotEnd), ...tail]
}

/**
 * What the page shows after a load of the first page.
 *
 * A hydration may have started just before the user sent a message.
 * The live stream is newer than that response and must not be replaced
 * by its stale snapshot — but the snapshot still carries the chat's
 * prior history, so merge it in front of the in-flight exchange
 * instead of dropping it (and fall through to the pagination update,
 * which was reset before the fetch).
 *
 * Silent loads need the same protection: the very response that
 * triggers the merge also schedules the 2s in-progress poll above, and
 * that poll is silent — guarding only the foreground path let it
 * replace the streaming bubble two seconds later, so a multitask turn
 * visibly stopped streaming mid-answer. Drop recovery is unaffected:
 * ChatView calls finishStreamingMessage() before recoverInterruptedTurn(),
 * so its silent reloads never see an active stream to preserve.
 *
 * A load that was already in flight does. Impersonation cold-starts
 * the chat and waits for the model catalog before this GET, so the
 * send overlaps it. The answer is stored after the snapshot was
 * read; applying that snapshot once `isStreaming` has flipped off
 * deletes the reply and leaves the prompt alone.
 *
 * `writerId` is set when the open chat, one several people write in, is read
 * again: then others may have written below the reader's own turn, and the
 * server's order holds ({@link mergeSharedTranscript}). `isWholeChat` says that
 * the server has nothing older than what was loaded.
 */
export function mergedTranscript(
  loaded: Message[],
  current: Message[],
  protectedIds: ReadonlySet<string>,
  writerId?: number,
  isWholeChat = false
): Message[] {
  if (writerId !== undefined) {
    return mergeSharedTranscript(loaded, current, protectedIds, writerId, isWholeChat)
  }
  if (current.some(isLiveStream) || protectedIds.size > 0) {
    return mergeHydrationWithStreamingTail(loaded, current, protectedIds)
  }
  return loaded
}

/** Older rows in front. In a chat others write in, a page can reach into what is shown already. */
export function withOlderRows(older: Message[], current: Message[]): Message[] {
  const shown = new Set(current.map((row) => row.backendMessageId ?? row.id))
  return [...older.filter((row) => !shown.has(row.backendMessageId ?? row.id)), ...current]
}

/**
 * How many stored rows the list holds when a reload of the newest page left
 * rows from further up in place; null when the page is all there is.
 */
export function heldBeyond(
  loadedCount: number,
  shown: Message[],
  offset: number,
  loaded: Message[]
): number | null {
  const oldest = loaded[0]?.id
  if (offset !== 0 || oldest === undefined || shown[0]?.id === oldest) return null
  const above = Math.max(
    0,
    shown.findIndex((row) => row.id === oldest)
  )
  const kept = shown.slice(0, above).filter((row) => row.id.startsWith('backend-')).length
  return kept === 0 ? null : kept + loadedCount
}
