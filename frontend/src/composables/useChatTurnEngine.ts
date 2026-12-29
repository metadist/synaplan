import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

import type { ComposerHandle } from '@/components/chat/composerHandle'
import { useActiveRunAttachment } from '@/composables/useActiveRunAttachment'
import type { useChatApprovals } from '@/composables/useChatApprovals'
import type { ChatGates } from '@/composables/useChatGates'
import type { ChatHistoryLoads } from '@/composables/useChatHistoryLoads'
import type { useChatMemories } from '@/composables/useChatMemories'
import { useChatSend } from '@/composables/useChatSend'
import { useChatStreamTurn } from '@/composables/useChatStreamTurn'
import { useChatTurnControls } from '@/composables/useChatTurnControls'
import { useNotification } from '@/composables/useNotification'
import type { usePinnedAssistantThread } from '@/composables/usePinnedAssistantThread'
import { useProcessingTimeline } from '@/composables/useProcessingTimeline'
import { stopSessionAudio, useStreamSession } from '@/composables/useStreamSession'
import { useTurnRewrites, useVersionLinks } from '@/composables/useTurnRewrites'
import { paintStreamedAnswer } from '@/services/chat/stream/streamedAnswer'
import { useAuthStore } from '@/stores/auth'
import { useHistoryStore } from '@/stores/history'
import { isOwnTurn } from '@/utils/messagePeople'

/** What the turns of a chat read from the chat around them. */
export interface ChatTurnEngineOptions {
  isGuest: () => boolean
  /** The chat whose runs the turns follow. */
  runChatId: () => number | null
  /** Owner-only writes: asking again, editing, continuing. */
  canRewrite: () => boolean
  /** No provider can answer: sending is refused. */
  blocked: () => boolean
  chatInput: () => ComposerHandle | null
  scrollToBottom: (instant?: boolean) => void
  followNewTurn: () => void
  /** A continued answer is read on from where it was cut off. */
  followContinuedAnswer: () => void
  gates: ChatGates
  memories: Pick<ReturnType<typeof useChatMemories>, 'suggest' | 'askDelete' | 'schedulePoll'>
  approvals: Pick<ReturnType<typeof useChatApprovals>, 'ingestRequired'>
  pinned: Pick<
    ReturnType<typeof usePinnedAssistantThread>,
    'captureOutgoingAgentId' | 'outgoingAgentId'
  >
  loads: ChatHistoryLoads
  onSent: () => void
}

// Use mock data in development or when API is not available
const useMockData = import.meta.env.VITE_USE_MOCK_DATA === 'true' || false

type Pieces = {
  session: ReturnType<typeof useStreamSession>
  ingest: ReturnType<typeof useProcessingTimeline>['ingest']
  timeline: ReturnType<typeof useProcessingTimeline>['timeline']
  run: ReturnType<typeof useActiveRunAttachment>
  versionLinks: ReturnType<typeof useVersionLinks>
  render: (content: string, msgId: string) => void
  showError: (message: string, durationMs?: number) => void
}

/** The stream of one turn: every event it raises reaches the chat around it. */
function startTurnStream(o: ChatTurnEngineOptions, p: Pieces) {
  return useChatStreamTurn(
    p.session,
    {
      ingestTimeline: p.ingest,
      noteRunStarted: p.run.noteStarted,
      noteRunTerminal: p.run.noteTerminal,
      renderContent: p.render,
      ingestApprovalRequired: o.approvals.ingestRequired,
      scrollToBottom: o.scrollToBottom,
      offerGuestSignup: o.gates.offerGuestSignup,
      suggestMemory: o.memories.suggest,
      offerMemoryDelete: o.memories.askDelete,
      recordVersion: p.versionLinks.recordVersionLink,
      reloadEditedTranscript: p.versionLinks.reloadEditedTranscript,
      chatInput: o.chatInput,
      startDictation: () => void o.chatInput()?.startDictation(),
      scheduleMemoryPoll: o.memories.schedulePoll,
      showError: p.showError,
      showLimit: o.gates.showLimitOrPaywall,
      outgoingAgentId: o.pinned.outgoingAgentId,
    },
    {
      processingTimeline: p.timeline,
      isGuest: o.isGuest,
      runChatId: o.runChatId,
      useMockData,
    }
  )
}

/**
 * The turns of a chat: sending, the stream and its spoken reply, the
 * server-side run it follows, asking again, stopping and continuing.
 */
export function useChatTurnEngine(o: ChatTurnEngineOptions) {
  const { t, locale } = useI18n()
  const { error: showErrorToast } = useNotification()
  const history = useHistoryStore()
  const auth = useAuthStore()
  const translate = (key: string, params?: Record<string, unknown>): string =>
    params ? t(key, params) : t(key)
  const showError = (message: string, durationMs?: number) => showErrorToast(message, durationMs)

  // The turn this chat streams: what Stop cancels, the spoken reply, the status line.
  const session = useStreamSession()
  const isStreaming = computed(
    () =>
      history.messages.some((m) => m.isStreaming && isOwnTurn(m, auth.user?.id ?? null)) ||
      session.isAudioStreaming.value
  )
  /** Called from the smoother's frame and from the flush on 'complete'. */
  const render = (content: string, msgId: string): void => {
    const message = history.messages.find((m) => m.id === msgId)
    if (message) paintStreamedAnswer(message, content, session.indicator, translate)
  }

  // The server-side run this chat follows: re-attach after a reload, the
  // sidebar's "still answering" mark, detach on leaving.
  const run = useActiveRunAttachment({
    isGuest: o.isGuest,
    isStreaming: () => isStreaming.value,
    streamChatId: () => session.chatId,
    runChatId: o.runChatId,
    finishLocally: () => controls.finishLocally(),
    // The rest of a continued answer goes into that answer's bubble.
    attach: async (attached) => {
      if (!controls.resumeContinuation(attached)) await stream('', { attach: attached })
    },
  })
  // Asking a turn again, editing its question, picking a version.
  const versionLinks = useVersionLinks()
  const rewrites = useTurnRewrites({
    canRewrite: o.canRewrite,
    isGuest: o.isGuest,
    standingChoice: () => o.chatInput()?.standingChoice() ?? {},
    stream: (text, options) => stream(text, options),
    stopAudio: () => stopSessionAudio(session),
  })
  // The running turn's pipeline steps, for the bubble's timeline.
  const { timeline, ingest } = useProcessingTimeline()
  const { streamAIResponse: stream } = startTurnStream(o, {
    session,
    ingest,
    timeline,
    run,
    versionLinks,
    render,
    showError,
  })

  const { send } = useChatSend({
    blocked: o.blocked,
    isGuest: o.isGuest,
    captureAgentId: o.pinned.captureOutgoingAgentId,
    holdHistoryLoad: (held) => (held ? o.loads.skip.skipNext() : o.loads.skip.release()),
    noteHistoryLoaded: o.loads.loadedChat.set,
    followNewTurn: o.followNewTurn,
    noteSent: o.onSent,
    stream: (text, options) => stream(text, options),
  })
  const controls = useChatTurnControls({
    session,
    canRewrite: o.canRewrite,
    isGuest: o.isGuest,
    noteStopped: (trackId) => run.noteStopped(trackId),
    noteRunStarted: (runId) => run.noteStarted(runId),
    noteRunEnded: (data) => run.noteTerminal(data),
    followContinuedAnswer: o.followContinuedAnswer,
    render,
    showError: (text) => showErrorToast(text),
    showLimit: o.gates.showLimitOrPaywall,
    translate,
    language: () => locale.value,
    agentId: () => o.pinned.outgoingAgentId(),
  })

  return {
    session,
    isStreaming,
    run,
    rewrites,
    timeline,
    send,
    controls,
  }
}
