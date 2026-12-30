import { busyGuard, busyRefused as refuseBusyTurn } from '@/composables/useBusyRetryOffer'
import { releaseStreamSession, type StreamSession } from '@/composables/useStreamSession'
import type {
  GuestTurn,
  MemberTurn,
  MemoryBadges,
  StreamModelFallback,
  StreamTurn,
  TurnOutcome,
} from '@/services/chat/stream/streamTurn'
import type { VoiceReplyStream } from '@/services/chat/stream/voiceReplyStream'
import type { useAuthStore } from '@/stores/auth'
import type { useChatsStore } from '@/stores/chats'
import type { useGuestStore } from '@/stores/guest'
import type { useHistoryStore } from '@/stores/history'
import type { useIncognitoStore } from '@/stores/incognito'
import type { useMessageDigestsStore } from '@/stores/messageDigests'
import type { useResearchStore } from '@/stores/research'
import type { useSharedChatStore } from '@/stores/sharedChat'
import type { useUsageTaximeterStore } from '@/stores/usageTaximeter'
import type { useFeedbackStore } from '@/stores/userFeedback'
import type { useMemoriesStore } from '@/stores/userMemories'
import type { StreamUpdatePayload } from '@/types/chatStream'
import type { UserMemory } from '@/services/api/userMemoriesApi'
import { incognitoHistory } from '@/utils/incognitoHistory'
import { recordThenShow } from '@/services/chat/recordThenShow'
import { userTextBefore } from '@/utils/chatTurns'
import { mayNameAi } from '@/utils/mention'
import { isOwnTurn } from '@/utils/messagePeople'
import { createSmoothStream, type SmoothStream } from '@/utils/smoothStream'
import { stripThinkingBlocks } from '@/utils/stripThinkingBlocks'

export type VersionLink = { kind: 'again' | 'edit'; previousId: number }

export interface StreamTurnOptions {
  includeReasoning?: boolean
  reasoningEffort?: string
  webSearch?: boolean
  modelId?: number
  fileIds?: number[]
  voiceReply?: boolean
  isAgain?: boolean
  /** Sent by a control that asks the AI: it is answered whoever else is in the chat. */
  asksAi?: boolean
  /** Record this answer as a version once the server has saved it. */
  linkVersion?: VersionLink
  ragGroupKey?: string
  quotedText?: string
  quotedMessageId?: number
  language?: string
  /** Assistant for this turn, captured before the optimistic user row exists. */
  agentId?: number | null
  /**
   * Re-attach to a turn already generating on the server instead of starting
   * a new one. `userMessage` is then irrelevant — nothing is sent, the client
   * only subscribes to the turn's buffered events. `trackId` is the turn's
   * existing id, so an explicit Stop can still cancel it server-side.
   */
  attach?: { runId: string; partialText: string; trackId?: number }
}

/** The answer bubble a turn streams into, and the painter that keeps it from shrinking. */
export interface StreamCanvas {
  messageId: string
  signal: AbortSignal
  smoother: SmoothStream
  fallbackModel: StreamModelFallback
  render: (text: string) => void
}

/** What a streamed turn needs from the chat view that shows it. */
export interface ChatStreamHooks {
  ingestTimeline(data: StreamUpdatePayload): void
  noteRunStarted(runId: unknown): void
  noteRunTerminal(data: StreamUpdatePayload): void
  renderContent(content: string, messageId: string): void
  ingestApprovalRequired(data: StreamUpdatePayload): void
  scrollToBottom(): void
  /** The upgrade sheet, or the plain signup modal without a purchase channel. */
  offerGuestSignup(): void
  suggestMemory(memory: UserMemory): void
  offerMemoryDelete: MemoryBadges['offerDelete']
  recordVersion(
    link: VersionLink | undefined,
    backendMessageId: number,
    chatId?: number
  ): Promise<void>
  reloadEditedTranscript(chatId: number | undefined): Promise<void>
  chatInput(): Parameters<typeof refuseBusyTurn>[2]
  startDictation(): void
  scheduleMemoryPoll: TurnOutcome['scheduleMemoryPoll']
  showError: TurnOutcome['showError']
  showLimit: TurnOutcome['showLimit']
  outgoingAgentId(explicit?: number | null): number | undefined
}

/** One streamed turn's view of the chat: the session, the view's hooks, the stores. */
export interface TurnContext {
  session: StreamSession
  hooks: ChatStreamHooks
  t: (key: string, params?: Record<string, unknown>) => string
  locale: () => string
  history: ReturnType<typeof useHistoryStore>
  chats: ReturnType<typeof useChatsStore>
  guest: ReturnType<typeof useGuestStore>
  auth: ReturnType<typeof useAuthStore>
  incognito: ReturnType<typeof useIncognitoStore>
  memories: ReturnType<typeof useMemoriesStore>
  feedbacks: ReturnType<typeof useFeedbackStore>
  digests: ReturnType<typeof useMessageDigestsStore>
  usage: ReturnType<typeof useUsageTaximeterStore>
  research: ReturnType<typeof useResearchStore>
  shared: ReturnType<typeof useSharedChatStore>
}

/**
 * Re-attaching paints the answer-so-far right away, and the bubble never
 * shrinks: the replay restarts from the first chunk, far shorter than the
 * text on screen, so the painted prefix holds until the replay grows past it.
 * Stop keeps every character that already arrived.
 */
export function streamCanvasFor(
  ctx: TurnContext,
  messageId: string,
  paintedPrefix: string,
  signal: AbortSignal,
  fallbackModel: StreamModelFallback
): StreamCanvas {
  const render = (text: string) =>
    ctx.hooks.renderContent(text.length >= paintedPrefix.length ? text : paintedPrefix, messageId)
  // Only the answer is painted ahead. The model's thinking returns with the
  // replay, which repaints the prefix from its first chunk on.
  const answerSoFar = stripThinkingBlocks(paintedPrefix)
  if (answerSoFar) ctx.hooks.renderContent(answerSoFar, messageId)
  const smoother = createSmoothStream({ onRender: render })
  signal.addEventListener('abort', () => {
    smoother.flush()
    smoother.cancel()
  })

  return { messageId, signal, smoother, fallbackModel, render }
}

function streamTurnFor(ctx: TurnContext, canvas: StreamCanvas): StreamTurn {
  const { session, hooks } = ctx
  return {
    messageId: canvas.messageId,
    text: { content: '', thinkOpen: false },
    smoother: canvas.smoother,
    fallbackModel: canvas.fallbackModel,
    status: session.indicator,
    history: ctx.history,
    run: {
      ingestTimeline: hooks.ingestTimeline,
      noteStarted: hooks.noteRunStarted,
      noteTerminal: hooks.noteRunTerminal,
      trackId: () => session.trackId,
      release: () => releaseStreamSession(session),
    },
    usage: ctx.usage,
    message: () => ctx.history.messages.find((m) => m.id === canvas.messageId),
    isAborted: () => session.abortController?.signal.aborted === true,
    render: canvas.render,
    renderContent: (content) => hooks.renderContent(content, canvas.messageId),
    ingestApprovalRequired: hooks.ingestApprovalRequired,
    scrollToBottom: hooks.scrollToBottom,
    t: ctx.t,
  }
}

export function guestTurnFor(ctx: TurnContext, canvas: StreamCanvas): GuestTurn {
  return {
    ...streamTurnFor(ctx, canvas),
    guest: {
      updateCount: (remaining, max, reached) => ctx.guest.updateCount(remaining, max, reached),
      showBanner: () => ctx.guest.showBanner(),
      offerSignup: ctx.hooks.offerGuestSignup,
    },
  }
}

export function memberTurnFor(
  ctx: TurnContext,
  canvas: StreamCanvas,
  turn: {
    trackId: number
    chatId: number | undefined
    incognito: boolean
    linkVersion: VersionLink | undefined
    voice: VoiceReplyStream
  }
): MemberTurn {
  const { session, hooks } = ctx
  const { chatId, linkVersion } = turn
  const busyCurrent = busyGuard(chatId, turn.incognito)
  return {
    ...streamTurnFor(ctx, canvas),
    chatId,
    incognito: turn.incognito,
    voice: turn.voice,
    memory: {
      memories: ctx.memories,
      feedbacks: ctx.feedbacks,
      digests: ctx.digests,
      suggest: hooks.suggestMemory,
      offerDelete: hooks.offerMemoryDelete,
    },
    chats: {
      applyChatTitle: (id, title) => ctx.chats.applyChatTitle(id, title),
      bumpChatActivity: (id) => ctx.chats.bumpChatActivity(id),
      clearLocalTurnFinished: (id) => ctx.chats.clearLocalTurnFinished(id),
      streamingChatId: () => session.chatId,
    },
    outcome: {
      recordVersion: (backendMessageId) => {
        void recordThenShow(ctx, { trackId: turn.trackId, chatId }, () =>
          hooks.recordVersion(linkVersion, backendMessageId, chatId)
        )
      },
      restoreUnpersistedEdit: () => {
        ctx.shared.askedAgain.delete(turn.trackId)
        if (linkVersion?.kind === 'edit') void hooks.reloadEditedTranscript(chatId)
      },
      answerLater: () => {
        if (linkVersion?.kind !== 'edit') {
          ctx.shared.lookNow()
          return
        }
        // The wording that was edited stands again, and the new one below it.
        ctx.shared.askedAgain.delete(turn.trackId)
        void hooks.reloadEditedTranscript(chatId)
      },
      saidToOthers: () => {
        void ctx.shared.loadMembers()
        // A new wording has gone into the message it changes; and a page that
        // did not know of the others yet has to learn that they are here.
        if (linkVersion?.kind === 'edit' || !ctx.shared.active) {
          ctx.shared.askedAgain.delete(turn.trackId)
          void hooks.reloadEditedTranscript(chatId)
        } else {
          ctx.shared.lookNow()
        }
      },
      busyRefused: (text) => refuseBusyTurn(text, ctx.t, hooks.chatInput(), busyCurrent),
      scheduleMemoryPoll: (messageId) => {
        // Nothing is remembered from a chat several people write in.
        if (!ctx.shared.active) hooks.scheduleMemoryPoll(messageId)
      },
      showError: (message, durationMs) => hooks.showError(message, durationMs),
      showLimit: (notice) => hooks.showLimit(notice),
      userLevel: () => ctx.auth.user?.level || 'NEW',
    },
    research: {
      adopt: (runId) => {
        const target = chatId ?? session.chatId
        if (target === undefined) return
        ctx.research.adopt(target, runId, userTextBefore(ctx.history.messages, canvas.messageId))
      },
    },
    registerIncognitoFile: (fileId) => ctx.incognito.registerFile(fileId),
  }
}

/**
 * Notes whose turn this is on the question and on the answer that is written,
 * in a chat several people write in. A question that was stored before, or is
 * asked again, keeps the turn it has.
 */
export function notePeople(
  ctx: TurnContext,
  canvas: StreamCanvas,
  trackId: number,
  asked: { text: string; options?: StreamTurnOptions }
): void {
  const { messages } = ctx.history
  const answer = messages.find((message) => message.id === canvas.messageId)
  if (!answer || !ctx.shared.active) return
  answer.people = ctx.shared.peopleOfNewTurn('assistant', trackId)
  const { asksAi, isAgain, attach, linkVersion, quotedMessageId } = asked.options ?? {}
  const stored = (id: number | undefined) => messages.find((row) => row.backendMessageId === id)
  const repliesToAi = quotedMessageId && stored(quotedMessageId)?.role !== 'user'
  const rewords = linkVersion && !stored(linkVersion.previousId)?.people?.amongPeople
  const calledOtherwise = asksAi || isAgain || attach || rewords || repliesToAi
  const { others } = ctx.shared
  const names = others.map((person) => person.name)
  if (answer.people && !calledOtherwise && !mayNameAi(asked.text, names)) {
    answer.people.unasked = others.length > 0
  }
  const own = messages.filter((row) => row !== answer && isOwnTurn(row, ctx.shared.readerId))
  const question = own.at(-1)
  if (question?.role === 'user' && question.backendMessageId === undefined) {
    question.people = ctx.shared.peopleOfNewTurn('user', trackId)
  }
}

/** Incognito turns belong to no chat: the backend gets the context from the history payload. */
export function memberStreamRequest(
  ctx: TurnContext,
  userMessage: string,
  options: StreamTurnOptions | undefined,
  turn: { trackId: number; chatId: number | undefined; incognito: boolean }
) {
  const { incognito } = turn
  return {
    userId: ctx.auth.user?.id || 1,
    message: userMessage,
    trackId: turn.trackId,
    chatId: turn.chatId,
    incognito,
    incognitoSession: incognito ? ctx.incognito.secret : null,
    history: incognito ? incognitoHistory(ctx.history.messages) : [],
    disableMemories: incognito && !ctx.incognito.useSavedContext,
    disableKnowledge: incognito && !ctx.incognito.useSavedContext,
    includeReasoning: options?.includeReasoning ?? false,
    reasoningEffort: options?.reasoningEffort,
    webSearch: options?.webSearch ?? false,
    language: options?.language ?? ctx.locale(),
    // Only an explicit model (Again): otherwise the backend classifies the turn.
    modelId: options?.modelId,
    fileIds: options?.fileIds || [],
    voiceReply: options?.voiceReply,
    isAgain: options?.isAgain,
    asksAi: options?.asksAi,
    againOf: options?.linkVersion?.kind === 'again' ? options.linkVersion.previousId : undefined,
    editOf: options?.linkVersion?.kind === 'edit' ? options.linkVersion.previousId : undefined,
    ragGroupKey: options?.ragGroupKey,
    quotedText: options?.quotedText,
    quotedMessageId: options?.quotedMessageId,
    agentId: ctx.hooks.outgoingAgentId(options?.agentId),
  }
}
