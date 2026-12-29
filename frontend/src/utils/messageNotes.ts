import { questionBefore, type PeopledMessage } from '@/utils/messagePeople'
import { isVoiceReplyFailedReason, type VoiceReplyFailedReason } from '@/utils/voiceReply'

/**
 * The short sentences a message shows under itself: a spoken answer that
 * could not be made, a reading that stopped, a project that had no room for
 * the file of this message, and an answer the output limit cut off.
 */
export interface MessageNotes {
  /**
   * Voice reply was requested but no audio was stored (#2282).
   * Reason code maps to a localized sentence on the message.
   */
  voiceReplyFailed?: VoiceReplyFailedReason
  /**
   * Live sentence-by-sentence reading stopped. Not stored on the server:
   * the full spoken file can still arrive and play.
   */
  readAloudFailed?: boolean
  /**
   * The file of this message found the chat's project full, so it stays an
   * attachment of the chat. The server marks one message per chat.
   */
  projectFull?: boolean
  /** The answer stopped at the output limit of the model and can be continued. */
  truncated?: boolean
}

/** The notes as a stored row carries them. */
export interface ApiMessageNotes {
  voiceReplyFailed?: string | null
  projectFull?: boolean | null
  truncated?: boolean | null
}

/** The notes of a persisted row. A failed voice reply belongs to the answer only. */
export function noteFields(role: string, row: ApiMessageNotes): MessageNotes {
  const failed = role === 'assistant' && isVoiceReplyFailedReason(row.voiceReplyFailed)
  return {
    voiceReplyFailed: failed ? (row.voiceReplyFailed as VoiceReplyFailedReason) : undefined,
    projectFull: row.projectFull === true ? true : undefined,
    truncated: role === 'assistant' && row.truncated === true ? true : undefined,
  }
}

/**
 * Carry the notes of the persisted message onto the local one; a note the
 * stream set stays. `truncated` stays with the stream: the row may have been
 * read before a continuation that has finished since.
 */
export function adoptNotes(local: MessageNotes, persisted: MessageNotes): void {
  if (persisted.voiceReplyFailed) local.voiceReplyFailed = persisted.voiceReplyFailed
  if (persisted.projectFull) local.projectFull = true
}

/**
 * The turn of this answer found the project full: mark the message of the
 * person the answer replies to, the one that carries the file.
 */
export function markProjectFull(
  messages: Array<MessageNotes & PeopledMessage & { id: string; role: string }>,
  answerId: string
): void {
  const question = questionBefore(
    messages,
    messages.findIndex((message) => message.id === answerId)
  )
  if (question) question.projectFull = true
}
