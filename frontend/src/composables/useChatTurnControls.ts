import { chatApi } from '@/services/api'
import { createContinueStreamHandler } from '@/services/chat/stream/streamUpdateHandler'
import { createSmoothStream } from '@/utils/smoothStream'
import {
  endTurnLocally,
  stopStreamingTurn,
  type StopContext,
} from '@/components/chat/chatStreamStop'
import type { RunAttach } from '@/composables/useActiveRunAttachment'
import type { LimitCheckResult } from '@/composables/useLimitCheck'
import { releaseStreamSession, type StreamSession } from '@/composables/useStreamSession'
import { useAuthStore } from '@/stores/auth'
import { useChatsStore } from '@/stores/chats'
import { useGuestStore } from '@/stores/guest'
import { useHistoryStore, type Message } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'
import { useUsageTaximeterStore } from '@/stores/usageTaximeter'
import type { StreamUpdatePayload } from '@/types/chatStream'
import { isOwnTurn } from '@/utils/messagePeople'
import { isRecoverableStreamError } from '@/utils/streamError'

export interface ChatTurnControlsOptions {
  session: StreamSession
  /** False in a shared chat the reader may not write to. */
  canRewrite: () => boolean
  isGuest: () => boolean
  /** An explicit Stop really ends the server-side run. */
  noteStopped: (trackId?: number) => void
  /** The server opened a resumable run for a continued answer. */
  noteRunStarted: (runId: unknown) => void
  /** A continued answer ended on the wire. */
  noteRunEnded: (data: StreamUpdatePayload) => void
  /** A continuation starts: the list stays where the reader is. */
  followContinuedAnswer: () => void
  render: (content: string, messageId: string) => void
  showError: (text: string) => void
  showLimit: (notice: LimitCheckResult) => void
  translate: (key: string, params?: Record<string, unknown>) => string
  language: () => string
  agentId: () => number | undefined
}

interface Ctx extends ChatTurnControlsOptions {
  history: ReturnType<typeof useHistoryStore>
  chats: ReturnType<typeof useChatsStore>
  guest: ReturnType<typeof useGuestStore>
  incognito: ReturnType<typeof useIncognitoStore>
  usage: ReturnType<typeof useUsageTaximeterStore>
  auth: ReturnType<typeof useAuthStore>
}

function stopContext(ctx: Ctx): StopContext {
  return {
    history: ctx.history,
    chats: ctx.chats,
    isGuest: ctx.isGuest(),
    guestSessionId: ctx.guest.sessionId,
    incognito: ctx.incognito.active,
  }
}

const FENCE = '```'

/** The answer so far, as the bubble shows it: the rest is painted after it. */
export function continuationText(message: Message): string {
  let text = ''
  for (const p of message.parts) {
    if (p.type === 'thinking' && p.content) {
      text += `<think>${p.content}</think>\n`
    } else if (p.type === 'text' && p.content) {
      text += p.content
    } else if ((p.type === 'code' || p.type === 'json') && p.content) {
      // A block is shown as a part of its own. Left out here, it left the
      // bubble as soon as the rest was painted.
      text += `\n\n${FENCE}${p.language ?? ''}\n${p.content}\n${FENCE}\n\n`
    }
  }
  return text
}

// Per-card Stop: cancel one running media step without ending the whole turn.
// Mark the card cancelled at once (the person's intent is the source of truth)
// and tell the backend so the provider poll aborts and stops billing.
async function cancelTask(ctx: Ctx, nodeId: string): Promise<void> {
  if (!ctx.canRewrite()) return
  // Node ids repeat across turns ("n1", "n2", …), so the streaming message is
  // the unambiguous current plan; fall back to any active plan only when none
  // is streaming.
  const own = ctx.history.messages.filter((m) => isOwnTurn(m, ctx.auth.user?.id ?? null))
  const message =
    own.find((m) => m.isStreaming && m.taskPlan?.active) ?? own.find((m) => m.taskPlan?.active)
  const card = message?.taskPlan?.cards.find((c) => c.nodeId === nodeId)
  if (card) card.state = 'cancelled'

  // Prefer the plan-scoped turn id: the session's trackId can already be
  // cleared by a racing complete/error handler (issue #1141).
  const trackId = message?.taskPlan?.trackId ?? ctx.session.trackId
  if (trackId !== undefined) {
    try {
      await chatApi.cancelTask(trackId, nodeId, ctx.session.chatId ?? ctx.chats.activeChatId)
    } catch {
      // Best-effort: the card already shows the cancellation.
    }
  }

  // The last running step ends the turn locally, so the input unblocks without
  // waiting for a `complete` the provider poll may delay (issue #1141).
  const remaining = message?.taskPlan?.cards.filter(
    (c) => c.state === 'pending' || c.state === 'running'
  )
  if (!remaining || remaining.length === 0) endTurnLocally(ctx.session, stopContext(ctx))
}

type ContinuationUpdate = (data: StreamUpdatePayload) => void

/**
 * Paint the rest of a cut-off answer into its bubble. `open` starts the
 * stream: a new continuation, or the replay of one that is already running.
 */
function followContinuation(
  ctx: Ctx,
  message: Message,
  turn: { chatId: number; trackId: number },
  open: (onUpdate: ContinuationUpdate) => () => void
): void {
  const { chatId, trackId } = turn
  message.truncated = false
  message.isStreaming = true
  // The realtime event of this turn must not reload the chat it is shown in.
  ctx.chats.markLocalTurnFinished(chatId)

  // The smoother starts from the answer on screen. Started from nothing, it
  // painted the whole answer again from its first characters.
  const shown = continuationText(message)
  const smoother = createSmoothStream({
    onRender: (text) => ctx.render(text, message.id),
    initialShown: shown,
  })
  const paint = createContinueStreamHandler({
    message,
    text: { content: shown, thinkOpen: false },
    smoother,
    history: ctx.history,
    usage: ctx.usage,
    renderContent: (content) => ctx.render(content, message.id),
    showError: (text) => ctx.showError(text),
    showLimit: (notice) => ctx.showLimit(notice),
    userLevel: () => ctx.auth.user?.level || 'NEW',
    t: ctx.translate,
  })
  // The session belongs to this turn until it ends: Stop needs its track id
  // to tell the backend, which would otherwise keep writing and billing.
  const onUpdate: ContinuationUpdate = (data) => {
    paint(data)
    if (data.status === 'run_started') ctx.noteRunStarted(data.runId)
    if (data.status !== 'complete' && data.status !== 'error') return
    ctx.noteRunEnded(data)
    if (data.status === 'error') ctx.chats.clearLocalTurnFinished(chatId)
    if (ctx.session.trackId === trackId) releaseStreamSession(ctx.session)
    // A dropped connection leaves the turn running: the stored chat says how far it got.
    if (isRecoverableStreamError(data)) void ctx.history.recoverInterruptedTurn(chatId)
  }
  const stopStreaming = open(onUpdate)

  ctx.session.trackId = trackId
  ctx.session.chatId = chatId
  ctx.session.continuesMessageId = message.backendMessageId
  ctx.session.stopStreaming = () => {
    smoother.flush()
    smoother.cancel()
    stopStreaming()
  }
}

/**
 * "Continue" under a cut-off answer: stream the rest into the same bubble.
 * A reader of a shared chat may not write into it, and a turn that is still
 * running keeps the session: a second stream would take over its Stop.
 */
function continueResponse(ctx: Ctx, message: Message): void {
  const continues = message.backendMessageId
  if (!ctx.canRewrite() || !continues) return
  if (ctx.history.messages.some((m) => m.isStreaming && isOwnTurn(m, ctx.auth.user?.id ?? null))) {
    return
  }
  const chatId = ctx.chats.activeChatId
  const userId = ctx.auth.user?.id
  if (!chatId || !userId) return

  ctx.followContinuedAnswer()
  const trackId = Date.now()
  followContinuation(ctx, message, { chatId, trackId }, (onUpdate) =>
    chatApi.streamMessage({
      userId,
      message: '',
      chatId,
      trackId,
      language: ctx.language(),
      continueMessageId: continues,
      agentId: ctx.agentId(),
      onUpdate,
    })
  )
}

/**
 * A continuation that still runs after a reload, or that another tab started:
 * its replay goes into the bubble of the answer it continues. Painted as a
 * turn of its own, the rest stood in a second bubble until the run ended.
 * False when the answer is not on the page; the caller then streams as before.
 */
function resumeContinuation(ctx: Ctx, run: RunAttach): boolean {
  const chatId = ctx.chats.activeChatId
  const message = ctx.history.messages.find(
    (m) => m.backendMessageId != null && m.backendMessageId === run.continuesMessageId
  )
  if (!chatId || !message) return false

  // The joined answer is stored just before the run ends. A replay on top of
  // it would write the rest a second time.
  const rest = run.partialText.trim()
  if (rest !== '' && continuationText(message).trimEnd().endsWith(rest)) {
    ctx.noteRunEnded({ status: 'complete' })
    return true
  }
  // The turn's real track id: an invented one would leave Stop unable to flag it.
  const trackId = run.trackId ?? Date.now()
  followContinuation(ctx, message, { chatId, trackId }, (onUpdate) =>
    chatApi.attachStream({ runId: run.runId, onUpdate })
  )
  return true
}

/**
 * What the person can do to a running turn from the chat page: Stop it,
 * stop one media step, or continue an answer that was cut off.
 */
export function useChatTurnControls(options: ChatTurnControlsOptions) {
  const ctx: Ctx = {
    ...options,
    history: useHistoryStore(),
    chats: useChatsStore(),
    guest: useGuestStore(),
    incognito: useIncognitoStore(),
    usage: useUsageTaximeterStore(),
    auth: useAuthStore(),
  }

  // Explicit Stop (issue #1225): the backend is told to stop and the partial
  // answer is saved as cancelled. Leaving the chat detaches without this.
  async function stop(): Promise<void> {
    if (!ctx.canRewrite()) return
    // Abort first so no further chunk is processed.
    ctx.session.abortController?.abort()
    ctx.noteStopped(ctx.session.trackId)
    await stopStreamingTurn(ctx.session, stopContext(ctx))
  }

  return {
    stop,
    cancelTask: (nodeId: string) => cancelTask(ctx, nodeId),
    continueResponse: (message: Message) => continueResponse(ctx, message),
    resumeContinuation: (run: RunAttach) => resumeContinuation(ctx, run),
    /** End the turn here without the "cancelled by user" notice. */
    finishLocally: () => endTurnLocally(ctx.session, stopContext(ctx)),
  }
}
