/**
 * A cut-off answer picking up where it stopped: the new text and reasoning
 * append to the existing bubble, and a failure keeps the answer marked as
 * cut off so Continue stays offered.
 */
import type { Message } from '@/stores/history'
import type { UsageTotals } from '@/stores/usageTaximeter'
import { appendReasoning, applyDocsToMessage } from '../messageUpdates'
import type { ContinueTurn, StreamHandlers, StreamStatusHandler } from '../streamTurn'
import type { StreamUpdatePayload } from '@/types/chatStream'
import { isRecoverableStreamError } from '@/utils/streamError'
import { limitNoticeOf } from './limitNotice'

/**
 * The answer as the rest joins it: without the last word the server took off,
 * and ending in the white space the stored answer has there. The page may show
 * the answer without that space, so it is put back.
 */
function answerAtSeam(shown: string, seam: NonNullable<StreamUpdatePayload['seam']>): string {
  const end = shown.trimEnd()
  const kept =
    seam.dropped !== '' && end.endsWith(seam.dropped)
      ? end.slice(0, -seam.dropped.length).trimEnd()
      : end
  return kept + seam.space
}

const data: StreamStatusHandler<ContinueTurn> = (payload, turn) => {
  if (!payload.chunk) return
  if (payload.seam) {
    turn.text.content = answerAtSeam(turn.text.content, payload.seam) + payload.chunk
    turn.smoother.replace(turn.text.content)
    return
  }
  turn.text.content += payload.chunk
  turn.smoother.push(turn.text.content)
}

const reasoning: StreamStatusHandler<ContinueTurn> = (payload, turn) => {
  const message = turn.history.messages.find((candidate) => candidate.id === turn.message.id)
  if (message && payload.chunk) {
    appendReasoning(message, payload.chunk, 'last')
  }
}

/**
 * Store the usage the way the server does: the call of the earlier part joins
 * the extra rows, the continuation's call takes its place. A continuation that
 * reports no usage moves the earlier call all the same: the stored message
 * lists it as a row, and kept in both places it would count twice.
 */
function addContinuationUsage(message: Message, payload: StreamUpdatePayload): void {
  const added = (payload.usage_extra ?? null) as Message['usageExtra']
  // Nothing reported and nothing to move: the message stays as it is.
  if (!payload.usage && !message.usage && !added?.length) return
  const extra = [
    ...(message.usageExtra ?? []),
    ...(message.usage ? [message.usage] : []),
    ...(added ?? []),
  ]
  message.usage = (payload.usage ?? null) as Message['usage']
  message.usageExtra = extra.length > 0 ? extra : null
}

/**
 * `complete` carries the continuation's own usage. The stored message holds
 * every part of the answer, so the footer and the session list follow it once
 * it was read.
 */
async function reconcileContinuedAnswer(
  turn: ContinueTurn,
  backendMessageId: number
): Promise<void> {
  await turn.history.reconcileMessage(turn.message.id, backendMessageId)
  if (turn.usage.active) {
    turn.usage.seedFromHistory(turn.history.messages)
  }
}

/** A continued answer is a billed turn; the stored message is the source of truth (#1070). */
const complete: StreamStatusHandler<ContinueTurn> = (payload, turn) => {
  const message = turn.message
  turn.smoother.flush()
  turn.renderContent(turn.text.content)
  message.truncated = payload.truncated === true
  applyDocsToMessage(message, payload.docs)
  message.isStreaming = false
  turn.history.finishStreamingMessage(message.id)
  addContinuationUsage(message, payload)

  if (turn.usage.active) {
    turn.usage.applyComplete(
      (payload.usage ?? null) as Message['usage'],
      (payload.usage_totals ?? null) as UsageTotals | null,
      (payload.usage_extra ?? null) as Message['usageExtra']
    )
    turn.usage.refreshAfterSettlement()
  }
  if (message.backendMessageId) {
    void reconcileContinuedAnswer(turn, message.backendMessageId)
  }
}

/** A file the continued answer made found the project full; the answer carries the line. */
const projectFull: StreamStatusHandler<ContinueTurn> = (_payload, turn) => {
  turn.message.projectFull = true
}

/**
 * The answer keeps its text and its Continue button whatever stopped the rest.
 * A dropped connection is not a failure: the turn goes on, and the view reads
 * the stored chat again. A limit opens the dialog a new message would open.
 * A failure the server classified shows the server's sentence.
 */
const error: StreamStatusHandler<ContinueTurn> = (payload, turn) => {
  turn.smoother.flush()
  turn.smoother.cancel()
  turn.message.truncated = true
  turn.message.isStreaming = false
  turn.history.finishStreamingMessage(turn.message.id)
  if (isRecoverableStreamError(payload)) return

  const notice = limitNoticeOf(payload, payload.user_level || turn.userLevel())
  if (notice) return turn.showLimit(notice)

  const classified = typeof payload.errorReason === 'string' && payload.errorReason.trim() !== ''
  const sentence = typeof payload.error === 'string' ? payload.error.trim() : ''
  turn.showError(classified && sentence !== '' ? sentence : turn.t('chat.continueFailed'))
}

export const continuationHandlers: StreamHandlers<ContinueTurn> = {
  data,
  reasoning,
  complete,
  project_full: projectFull,
  error,
}
