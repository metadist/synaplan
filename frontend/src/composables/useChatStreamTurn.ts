import type { Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { chatApi } from '@/services/api'
import {
  createGuestStreamHandler,
  createMemberStreamHandler,
} from '@/services/chat/stream/streamUpdateHandler'
import { VoiceReplyStream } from '@/services/chat/stream/voiceReplyStream'
import { useAiConfigStore } from '@/stores/aiConfig'
import { useAuthStore } from '@/stores/auth'
import { useChatRunsStore } from '@/stores/chatRuns'
import { useChatsStore } from '@/stores/chats'
import { useGuestStore } from '@/stores/guest'
import { useHistoryStore } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'
import { useMessageDigestsStore } from '@/stores/messageDigests'
import { useModelsStore } from '@/stores/models'
import { useResearchStore } from '@/stores/research'
import { useSharedChatStore } from '@/stores/sharedChat'
import { useUsageTaximeterStore } from '@/stores/usageTaximeter'
import { useFeedbackStore } from '@/stores/userFeedback'
import { useMemoriesStore } from '@/stores/userMemories'
import { createTimelineState, type TimelineState } from '@/utils/processingTimeline'
import { applyReadAloudFailed } from '@/utils/voiceReply'
import {
  releaseStreamSession,
  startVoiceReply,
  type StreamSession,
} from '@/composables/useStreamSession'
import {
  guestTurnFor,
  memberStreamRequest,
  memberTurnFor,
  notePeople,
  streamCanvasFor,
  type ChatStreamHooks,
  type StreamCanvas,
  type StreamTurnOptions,
  type TurnContext,
} from '@/components/chat/chatStreamTurns'

/** What starting a turn reads from the chat view besides the hooks. */
export interface ChatStreamView {
  processingTimeline: Ref<TimelineState>
  isGuest(): boolean
  /** The chat whose run cards a new turn supersedes. */
  runChatId(): number | null
  /** Stream a canned answer instead of calling the backend (development only). */
  useMockData: boolean
}

async function streamMockAnswer(ctx: TurnContext, messageId: string): Promise<void> {
  const mockResponse =
    'This is a mock response for development. The actual streaming is handled by the backend API.'
  for (let i = 0; i < mockResponse.length; i += 3) {
    if (ctx.session.abortController?.signal.aborted) break
    ctx.history.updateStreamingMessage(messageId, mockResponse.slice(0, i + 3))
    await new Promise((resolve) => setTimeout(resolve, 30))
  }
  ctx.history.finishStreamingMessage(messageId)
}

async function startGuestTurn(
  ctx: TurnContext,
  userMessage: string,
  options: StreamTurnOptions | undefined,
  canvas: StreamCanvas
): Promise<void> {
  const { guest, session } = ctx
  const guestChatId = await guest.ensureChat()
  if (!guestChatId || !guest.sessionId) {
    console.error('Guest chat or session not available')
    ctx.history.finishStreamingMessage(canvas.messageId)
    return
  }

  const attach = options?.attach
  // A re-attach adopts the running turn's id; only a NEW turn mints one.
  const trackId = attach?.trackId ?? Date.now()
  session.trackId = trackId
  session.indicator.set('started')

  // One handler for both transports: a turn picked up after a reload renders through identical logic.
  const onUpdate = createGuestStreamHandler(guestTurnFor(ctx, canvas))
  session.stopStreaming = attach
    ? chatApi.attachStream({ runId: attach.runId, guestSessionId: guest.sessionId, onUpdate })
    : chatApi.streamGuestMessage({
        guestSessionId: guest.sessionId,
        message: userMessage,
        chatId: guestChatId,
        webSearch: options?.webSearch,
        trackId,
        quotedText: options?.quotedText,
        quotedMessageId: options?.quotedMessageId,
        onUpdate,
      })
}

function startMemberTurn(
  ctx: TurnContext,
  userMessage: string,
  options: StreamTurnOptions | undefined,
  canvas: StreamCanvas,
  chatId: number | undefined
): void {
  const { session } = ctx
  const incognito = ctx.incognito.active
  const attach = options?.attach
  // A re-attach adopts the running turn's id; only a NEW turn mints one.
  const trackId = attach?.trackId ?? Date.now()
  session.trackId = trackId
  session.chatId = chatId ?? undefined

  notePeople(ctx, canvas, trackId, { text: userMessage, options })
  if (options?.linkVersion && ctx.shared.active) {
    ctx.shared.askedAgain.add(trackId)
  }

  if (session.audio) {
    session.audio.stop()
    session.audio = null
  }
  if (options?.voiceReply) {
    startVoiceReply(session, {
      onBargeIn: ctx.hooks.startDictation,
      onFailure: () => {
        const message = ctx.history.messages.find((m) => m.id === canvas.messageId)
        if (message) applyReadAloudFailed(message)
      },
    })
  }
  // The UI locale picks the voice until the classifier names the reply language (#2283).
  const voice = new VoiceReplyStream(
    () => session.audio,
    () => {
      session.audio = null
      session.isAudioStreaming.value = false
    },
    ctx.locale() || 'en'
  )

  // One handler for both transports: a turn picked up after a reload renders through identical logic.
  const onUpdate = createMemberStreamHandler(
    memberTurnFor(ctx, canvas, {
      trackId,
      chatId,
      incognito,
      linkVersion: options?.linkVersion,
      voice,
    })
  )
  const stopStreaming = attach
    ? chatApi.attachStream({ runId: attach.runId, onUpdate })
    : chatApi.streamMessage({
        ...memberStreamRequest(ctx, userMessage, options, { trackId, chatId, incognito }),
        onUpdate,
      })
  session.stopStreaming = stopStreaming
  canvas.signal.addEventListener('abort', () => {
    stopStreaming()
    session.stopStreaming = null
  })
}

/**
 * Start (or re-attach to) one answer: a placeholder bubble, then the guest,
 * member or mock transport writes into it. Returns while the stream is still
 * open; its terminal event or Stop ends it.
 */
export function useChatStreamTurn(
  session: StreamSession,
  hooks: ChatStreamHooks,
  view: ChatStreamView
) {
  const { t, locale } = useI18n()
  const ctx: TurnContext = {
    session,
    hooks,
    t: (key, params) => (params ? t(key, params) : t(key)),
    locale: () => locale.value,
    history: useHistoryStore(),
    chats: useChatsStore(),
    guest: useGuestStore(),
    auth: useAuthStore(),
    incognito: useIncognitoStore(),
    memories: useMemoriesStore(),
    feedbacks: useFeedbackStore(),
    digests: useMessageDigestsStore(),
    usage: useUsageTaximeterStore(),
    research: useResearchStore(),
    shared: useSharedChatStore(),
  }
  const aiConfig = useAiConfigStore()
  const models = useModelsStore()
  const chatRuns = useChatRunsStore()

  async function streamAIResponse(userMessage: string, options?: StreamTurnOptions) {
    const abortController = new AbortController()
    session.abortController = abortController
    view.processingTimeline.value = createTimelineState()

    const currentModel =
      aiConfig.models.CHAT?.find((model) => model.id === options?.modelId) ??
      aiConfig.getCurrentModel('CHAT')
    const provider = currentModel?.service || models.selectedProvider
    const modelLabel = currentModel?.name || models.selectedModel

    // No owned chat: stop before the placeholder. Leaving it here spins forever,
    // because the request below returns without finishing the bubble.
    if (!view.isGuest() && !ctx.incognito.active && ctx.chats.activeChatId == null) {
      console.error('No active chat selected')
      return
    }

    if (!options?.attach) chatRuns.messageSent(view.runChatId(), ctx.incognito.active)
    const messageId = ctx.history.addStreamingMessage('assistant', provider, modelLabel)
    const canvas = streamCanvasFor(
      ctx,
      messageId,
      options?.attach?.partialText ?? '',
      abortController.signal,
      { provider, model: modelLabel, model_id: currentModel?.id ?? null }
    )

    let editedChatIdForRestore: number | undefined
    try {
      if (view.useMockData) {
        await streamMockAnswer(ctx, messageId)
      } else if (view.isGuest()) {
        await startGuestTurn(ctx, userMessage, options, canvas)
      } else {
        editedChatIdForRestore = ctx.incognito.active
          ? undefined
          : (ctx.chats.activeChatId ?? undefined)
        startMemberTurn(ctx, userMessage, options, canvas, editedChatIdForRestore)
      }
    } catch (error) {
      console.error('❌ Streaming error:', error)
      canvas.smoother.cancel()
      ctx.history.updateStreamingMessage(messageId, t('chatError.reason.unknown'))
      ctx.history.finishStreamingMessage(messageId)
      if (session.chatId) {
        ctx.chats.clearLocalTurnFinished(session.chatId)
      }
      releaseStreamSession(session)
      if (options?.linkVersion?.kind === 'edit') {
        void hooks.reloadEditedTranscript(editedChatIdForRestore)
      }
    }
    // No cleanup here: the stream is still running. Its terminal event or Stop ends it.
  }

  return { streamAIResponse }
}
