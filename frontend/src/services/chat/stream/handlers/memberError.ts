/**
 * How a signed-in turn fails: a dropped connection is not a failure, a gone
 * chat and a limit remove the empty answer and say why, a Stop is a neutral
 * notice, and every other error stores the backend's classified sentence on
 * the answer. Only that sentence is shown; transport strings never are.
 */
import type { LimitCheckResult } from '@/composables/useLimitCheck'
import { useChatRunsStore } from '@/stores/chatRuns'
import type { Message } from '@/stores/history'
import type { StreamUpdatePayload } from '@/types/chatStream'
import {
  chatErrorSuggestsOtherModel,
  shouldFinishWithoutErrorOnTransportDrop,
} from '@/utils/chatErrorDisplay'
import { isCancellationError, isRecoverableStreamError } from '@/utils/streamError'
import { hasAnswerContent } from '../../stoppedAnswer'
import { applyAssistantChatModelFooter, applyRouting } from '../messageUpdates'
import type { MemberTurn, StreamStatusHandler } from '../streamTurn'

const CHAT_GONE_TOAST_MS = 5000
/** A page that unloads is gone well within this time; one that stays shows the failure then. */
const UNLOAD_GRACE_MS = 3000

function limitTypeOf(data: StreamUpdatePayload): LimitCheckResult['limitType'] {
  return data.limit_type === 'hourly' ||
    data.limit_type === 'monthly' ||
    data.limit_type === 'lifetime'
    ? data.limit_type
    : 'lifetime'
}

function hasAnswerText(message: Message | undefined): boolean {
  return !!message?.parts.some(
    (part) => part.type === 'text' && part.content && part.content.trim() !== ''
  )
}

/** The turn is over for this view: Stop has nothing left to cancel, an edit returns to its stored text. */
function endTurn(turn: MemberTurn): void {
  turn.run.release()
  turn.outcome.restoreUnpersistedEdit()
}

/** A pure transport drop (#1265): the stored chat is reconciled, an incognito draft stays as it is. */
function finishedOnTransportDrop(turn: MemberTurn): boolean {
  const canReconcile = !turn.incognito && Boolean(turn.chatId)
  if (!shouldFinishWithoutErrorOnTransportDrop({ canReconcile, message: turn.message() }))
    return false

  turn.history.finishStreamingMessage(turn.messageId)
  if (canReconcile && turn.chatId) {
    void turn.history.recoverInterruptedTurn(turn.chatId)
  }
  turn.run.release()

  return true
}

/**
 * An incognito answer whose stream was cut (a reload, a dropped connection)
 * is not lost while its run goes on: no stored chat brings it back, the run
 * does. An answer without a run ends as a dropped connection always did.
 * A page that unloads leaves the answer working; the tab finds the run
 * again when it comes back.
 */
function keepIncognitoRunGoing(turn: MemberTurn, withoutRun: () => void): void {
  void useChatRunsStore()
    .findLostIncognitoRun(turn.messageId)
    .then((found) => {
      if (found) {
        turn.history.finishStreamingMessage(turn.messageId)
        return endTurn(turn)
      }
      // A reload cuts the stream just before the page goes: that page never fails the answer.
      setTimeout(withoutRun, UNLOAD_GRACE_MS)
    })
}

/** Status, model and topic stay visible on the failed answer without a reload. */
function applyFailureDetails(data: StreamUpdatePayload, turn: MemberTurn): void {
  const message = turn.message()
  if (!message) return
  if (message.taskPlan) {
    message.taskPlan.active = false
  }
  if (data.messageId) {
    message.backendMessageId = data.messageId
  }
  applyRouting(message, data)
  applyAssistantChatModelFooter(
    message,
    {
      provider: data.provider,
      model: data.model,
      model_id: data.model_id ?? null,
      aiModels: data.aiModels ?? null,
    },
    turn.fallbackModel
  )
}

function endAsChatGone(turn: MemberTurn): void {
  turn.history.removeMessage(turn.messageId)
  turn.outcome.showError(turn.t('chat.notFound'), CHAT_GONE_TOAST_MS)
  endTurn(turn)
}

/** The prompt stays, marked rate-limited, next to the limit modal. */
function endAsRateLimited(data: StreamUpdatePayload, turn: MemberTurn): void {
  turn.history.removeMessage(turn.messageId)
  const userLevel = data.user_level || turn.outcome.userLevel()
  const prompts = turn.history.messages.filter((message) => message.role === 'user')
  const prompt = prompts[prompts.length - 1]
  if (prompt) {
    turn.history.setMessageStatus(prompt.id, 'rate_limited', 'rate_limit', {
      limitType: limitTypeOf(data),
      actionType: data.action_type || 'MESSAGES',
      used: data.used || 0,
      limit: data.limit || 0,
      remaining: data.remaining || 0,
      resetAt: data.reset_at || null,
      userLevel,
    })
  }
  turn.outcome.showLimit({
    allowed: false,
    limitType: limitTypeOf(data),
    actionType: data.action_type || 'MESSAGES',
    used: data.used || 0,
    limit: data.limit || 0,
    remaining: data.remaining || 0,
    resetTime: data.reset_at || null,
    userLevel,
    phoneVerified: data.phone_verified || false,
  })
  endTurn(turn)
}

/** The monthly cost budget is spent: the modal offers a one-time top-up. */
function endAsBudgetExceeded(data: StreamUpdatePayload, turn: MemberTurn): void {
  turn.history.removeMessage(turn.messageId)
  turn.outcome.showLimit({
    allowed: false,
    limitType: 'monthly',
    actionType: data.action_type || 'MESSAGES',
    used: Number(data.used) || 0,
    limit: Number(data.limit) || 0,
    remaining: Number(data.remaining) || 0,
    resetTime: null,
    userLevel: data.user_level || turn.outcome.userLevel(),
    phoneVerified: data.phone_verified || false,
    topupAvailable: data.topup_available === true,
  })
  endTurn(turn)
}

/**
 * The server never took the message (503 + server_busy after the retries).
 * A fresh send loses both bubbles and gets its text back, with a Try again.
 * A stored prompt, or a send with files or a tool, keeps its row instead.
 */
function endAsBusy(turn: MemberTurn): void {
  const prompts = turn.history.messages.filter((message) => message.role === 'user')
  const prompt = prompts[prompts.length - 1]
  // A stored prompt (Again, a task retry) was already taken once: its row
  // stays, and resending it is never offered.
  if (!prompt || prompt.backendMessageId != null) {
    return endAsFailure({ status: 'error' }, turn.t('chatError.busyAnswer'), turn)
  }
  // Typed and pasted parts both carry their content; a paste-only send
  // must come back whole, not vanish with its bubble.
  const text = prompt.parts
    .filter(
      (part) =>
        (part.type === 'text' || part.type === 'pastedText') && typeof part.content === 'string'
    )
    .map((part) => part.content as string)
    .join('\n\n')
    .trim()
  turn.history.removeMessage(turn.messageId)
  // A send with files or a tool cannot be resent as plain text: its row
  // stays visible, with its files, and no one-click resend is offered.
  if ((prompt.files && prompt.files.length > 0) || prompt.tool) {
    turn.outcome.showError(turn.t('chatError.busyWithFiles'), 15000)
    return endTurn(turn)
  }
  turn.history.removeMessage(prompt.id)
  if (text) {
    turn.outcome.busyRefused(text)
  }
  endTurn(turn)
}

/** Like the Stop button: what was written stays, an answer that wrote nothing goes, and nothing is added. */
function endAsCancelled(turn: MemberTurn): void {
  const kept = hasAnswerContent(turn.message()?.parts ?? [])
  turn.history.finishStreamingMessage(turn.messageId)
  if (!kept) turn.history.removeMessage(turn.messageId)
  const chatId = turn.chats.streamingChatId()
  if (chatId) {
    turn.chats.clearLocalTurnFinished(chatId)
  }
  endTurn(turn)
}

/** The localized text is also the stored message body, so the live bubble matches the reload. */
function endAsFailure(data: StreamUpdatePayload, errorText: string, turn: MemberTurn): void {
  const message = turn.message()
  const answered = hasAnswerText(message)
  if (message) {
    const classified = typeof data.errorReason === 'string' && data.errorReason !== ''
    message.errorReason = classified ? (data.errorReason as string) : 'unknown'
    message.canRetryModel =
      data.canRetryModel !== false && chatErrorSuggestsOtherModel(message.errorReason)
    message.errorDebug = typeof data.errorDebug === 'string' ? data.errorDebug : null
    if (classified && typeof data.error === 'string' && data.error.trim() !== '') {
      message.errorMessage = data.error
    }
  }
  if (!answered) {
    turn.history.updateStreamingMessage(turn.messageId, errorText)
  }
  turn.history.finishStreamingMessage(turn.messageId)
  if (typeof data.messageId === 'number') {
    turn.outcome.recordVersion(data.messageId)
  } else {
    turn.outcome.restoreUnpersistedEdit()
  }
  turn.run.release()
}

/** Matches control flow on the raw string: unclassified events (chat gone, rate limit) carry no reason. */
export const memberErrorHandler: StreamStatusHandler<MemberTurn> = (data, turn) => {
  turn.smoother.flush()
  turn.smoother.cancel()
  const rawError = typeof data.error === 'string' ? data.error : ''
  const classified = typeof data.errorReason === 'string' && data.errorReason.trim() !== ''
  const errorText =
    classified && rawError.trim() !== '' ? rawError : turn.t('chatError.reason.unknown')
  console.error('Error:', errorText, data)
  turn.status.clear()

  // Refusals before the turn started carry a transport code, not a sentence.
  if (data.code === 'server_busy') return endAsBusy(turn)
  const dropped = data.code === 'reconnect_exhausted' || isRecoverableStreamError(data)
  if (turn.incognito && dropped) {
    return keepIncognitoRunGoing(turn, () => endAfterStart(data, rawError, errorText, turn))
  }
  endAfterStart(data, rawError, errorText, turn)
}

/** How a turn the server took ends when its stream reports an error. */
function endAfterStart(
  data: StreamUpdatePayload,
  rawError: string,
  errorText: string,
  turn: MemberTurn
): void {
  if (data.code === 'reconnect_exhausted') {
    turn.outcome.showError(turn.t('chatError.reconnectingFailed'), 12000)
    // An incognito answer that wrote nothing has no stored chat to come back from: it says so.
    if (!finishedOnTransportDrop(turn) && turn.incognito) endAsFailure(data, errorText, turn)
    return
  }
  if (data.code === 'auth_required') return endAsFailure(data, turn.t('chatError.busyAuth'), turn)
  if (data.code === 'rate_limited') return endAsFailure(data, turn.t('chatError.busyLimit'), turn)
  if (data.code === 'server_error') return endAsFailure(data, turn.t('chatError.busyServer'), turn)
  if (data.code === 'agent_paused')
    return endAsFailure(data, turn.t('assistants.pausedReply'), turn)

  if (isRecoverableStreamError(data) && finishedOnTransportDrop(turn)) return
  applyFailureDetails(data, turn)

  const raw = rawError.toLowerCase()
  if (raw.includes('chat not found') || raw.includes('access denied')) return endAsChatGone(turn)
  if (raw.includes('rate limit')) return endAsRateLimited(data, turn)
  if (
    data.code === 'COST_BUDGET_EXCEEDED' ||
    (data.limit_type === 'monthly' && data.topup_available === true)
  ) {
    return endAsBudgetExceeded(data, turn)
  }
  if (isCancellationError(data)) return endAsCancelled(turn)
  endAsFailure(data, errorText, turn)
}
