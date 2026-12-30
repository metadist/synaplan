import type { Message } from '@/stores/history'
import { IN_PROGRESS_TURN_ID } from '@/utils/inProgressTurn'
import { personOf } from '@/utils/messagePeople'

/** The clocks of the page and of the server may differ by this much. */
const SAME_MESSAGE_MS = 120_000

/** A row this page made itself; a row it loaded is called `backend-<id>`. */
function isLocal(message: Message): boolean {
  return message.id !== IN_PROGRESS_TURN_ID && !message.id.startsWith('backend-')
}

function isLive(message: Message): boolean {
  return message.isStreaming === true && isLocal(message)
}

/** The same message: the stored row of what this page added itself. */
function isStoredCopy(stored: Message, local: Message, writerId: number): boolean {
  if (stored.role !== local.role) return false
  if (local.backendMessageId !== undefined) {
    return stored.backendMessageId === local.backendMessageId
  }
  if (stored.people === undefined || personOf(stored.people) !== writerId) return false
  if (local.people !== undefined) {
    return local.people.trackId !== null && stored.people.trackId === local.people.trackId
  }
  // Written while the chat was still an ordinary one: the page kept no turn with it.
  return local.role === 'user' && writtenText(local) !== '' && sameWords(stored, local)
}

function writtenText(message: Message): string {
  return message.parts
    .map((part) => part.content?.trim() ?? '')
    .filter((text) => text !== '')
    .join('\n')
}

function sameWords(stored: Message, local: Message): boolean {
  const apart = Math.abs(stored.timestamp.getTime() - local.timestamp.getTime())
  return writtenText(stored) === writtenText(local) && apart < SAME_MESSAGE_MS
}

/**
 * Whether a row without a stored copy stays. What a person wrote does, and so
 * does what never goes to the server: an answer that failed, a command's
 * reply. The torn piece of an answer that is still written goes, its stream
 * brings it back whole.
 */
function staysUnstored(local: Message): boolean {
  if (local.backendMessageId !== undefined) return false
  return local.role === 'user' || Boolean(local.errorReason) || local.people === undefined
}

function hasContent(message: Message): boolean {
  return message.parts.some((part) => Boolean(part.content?.trim() || part.url || part.items))
}

/**
 * The stored row under the id the page knows it by, so nothing that refers to
 * the message loses it, with what only this page saw of the turn.
 */
function adopted(stored: Message, local: Message): Message {
  if (!hasContent(stored) && hasContent(local)) {
    return { ...local, backendMessageId: stored.backendMessageId, people: stored.people }
  }
  return {
    ...stored,
    id: local.id,
    processingSteps: local.processingSteps,
    processingModel: local.processingModel,
    documentChanges: local.documentChanges,
    readAloudFailed: local.readAloudFailed,
    isSuperseded: local.isSuperseded,
  }
}

/**
 * The rows from before the loaded page, which somebody who scrolled up has on
 * screen. None when the two do not touch: what lies between is not known then.
 * None either when the loaded page is the whole chat: a row above it then is a
 * message that was edited, and its new version is in the page.
 */
function olderRows(loaded: Message[], current: Message[]): Message[] {
  const at = current.findIndex((row) => loaded.some((one) => one.id === row.id))
  return at === -1 ? [] : current.slice(0, at).filter((row) => row.id.startsWith('backend-'))
}

/** Before the first row that is newer, so a message that failed stays where it was written. */
function insertByTime(rows: Message[], message: Message): void {
  const at = rows.findIndex((row) => row.timestamp.getTime() > message.timestamp.getTime() + 999)
  if (at === -1) rows.push(message)
  else rows.splice(at, 0, message)
}

/**
 * The transcript of a chat several people write in, after it was read again
 * while it is open. The stored rows and their order hold: others may have
 * written above, below and in between. Rows loaded further up stay above. Of
 * the page's own rows
 *
 * - the answer that is streaming stays as it is, at the end, where its row
 *   will be, or in place of the row it already has;
 * - a row that is stored by now takes over what was stored and keeps its id;
 * - a row the server never got, a message that failed for example, stays
 *   where it was written;
 * - a row the server no longer lists goes, unless the page added it while the
 *   request was under way.
 */
export function mergeSharedTranscript(
  loaded: Message[],
  current: Message[],
  protectedIds: ReadonlySet<string>,
  writerId: number,
  isWholeChat = false
): Message[] {
  const dimmed = new Set(current.filter((row) => row.isSuperseded).map((row) => row.id))
  const older = isWholeChat ? [] : olderRows(loaded, current)
  const rows = [...older, ...loaded].map((row) =>
    dimmed.has(row.id) ? { ...row, isSuperseded: true } : row
  )
  const live: Message[] = []
  for (const local of current.filter(isLocal)) {
    const at = rows.findIndex((row) => isStoredCopy(row, local, writerId))
    if (isLive(local)) {
      if (at === -1) live.push(local)
      else rows[at] = local
    } else if (at !== -1) {
      rows[at] = adopted(rows[at], local)
    } else if (staysUnstored(local) || protectedIds.has(local.id)) {
      insertByTime(rows, local)
    }
  }
  const own = live.length > 0 || rows.some(isLive)
  return [
    // The stream shows its own cards; the bubble made of the stored ones would repeat them.
    ...rows.filter((row) => !(own && row.id === IN_PROGRESS_TURN_ID)),
    ...live,
  ]
}
