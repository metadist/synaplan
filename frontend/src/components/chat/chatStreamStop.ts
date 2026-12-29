import { z } from 'zod'
import { chatApi } from '@/services/api'
import { httpClient } from '@/services/api/httpClient'
import { hasAnswerContent } from '@/services/chat/stoppedAnswer'
import {
  releaseStreamSession,
  stopSessionAudio,
  type StreamSession,
} from '@/composables/useStreamSession'
import type { useChatsStore } from '@/stores/chats'
import type { Message, useHistoryStore } from '@/stores/history'

const SaveCancelledMessageResponseSchema = z
  .object({
    /** Null when nothing was written, or when the stopped turn stores it itself a moment later. */
    messageId: z.number().nullish(),
    topic: z.string().optional(),
    provider: z.string().optional(),
    model: z.string().optional(),
  })
  .passthrough()

/** What stopping a turn reads and changes outside the stream session. */
export interface StopContext {
  history: ReturnType<typeof useHistoryStore>
  chats: ReturnType<typeof useChatsStore>
  isGuest: boolean
  guestSessionId: string | null
  incognito: boolean
}

/**
 * Explicit Stop (issue #1225): the person WANTS to cancel the turn. The
 * backend is told to stop (/stop-stream flags the turn via CancellationStore)
 * and the partial answer is saved as cancelled (/save-cancelled). Navigating
 * away is different: it detaches WITHOUT cancelling. The caller aborts the
 * session's signal first, so no further chunk is painted.
 */
export async function stopStreamingTurn(session: StreamSession, ctx: StopContext): Promise<void> {
  // A second click while the first Stop still talks to the server would cancel
  // and save the same turn twice.
  if (session.stopping.value) return
  session.stopping.value = true
  try {
    await stopAndSettle(session, ctx)
  } finally {
    session.stopping.value = false
  }
}

async function stopAndSettle(session: StreamSession, ctx: StopContext): Promise<void> {
  // Close the EventSource connection IMMEDIATELY
  if (session.stopStreaming) {
    session.stopStreaming()
    session.stopStreaming = null
  }

  // Resolve the turn id reliably (issues #1141/#1142): the session's track id
  // can be cleared by a racing complete/error handler. When that happened on
  // navigate-away/reload the backend was never told to stop AND the partial
  // answer was never saved, so the whole response — including media already
  // generated — was lost. Fall back to the plan-scoped id captured when the
  // turn started. A continuation has its own track id: the plan of the
  // answer it continues belongs to the earlier turn.
  const streamingMessageForTrack = ctx.history.messages.find((m) => m.isStreaming)
  const trackId =
    session.continuesMessageId !== undefined
      ? session.trackId
      : (streamingMessageForTrack?.taskPlan?.trackId ?? session.trackId)

  await notifyBackendOfStop(trackId, session.chatId ?? ctx.chats.activeChatId, ctx)

  stopSessionAudio(session)
  session.indicator.clear()

  const streamingMessage = ctx.history.messages.find((m) => m.isStreaming)
  if (streamingMessage && session.continuesMessageId !== undefined) {
    keepStoppedContinuation(streamingMessage, session.chatId, ctx)
    releaseStreamSession(session)
    return
  }
  if (streamingMessage) {
    settleStoppedAnswer(streamingMessage, trackId, session.chatId, ctx)
  }

  // #732: cancelled turns leave local history non-empty while chat list
  // metadata can still look empty — bump activity so "New chat" won't reuse
  // this thread via isChatEmpty().
  const bumpChatId = session.chatId ?? ctx.chats.activeChatId
  if (streamingMessage && bumpChatId) {
    ctx.chats.clearLocalTurnFinished(bumpChatId)
    ctx.chats.bumpChatActivity(bumpChatId, {
      incrementMessageCount: true,
      firstMessagePreview:
        (streamingMessage.parts?.find((p) => p.type === 'text')?.content ?? '').slice(0, 120) ||
        undefined,
    })
  }

  releaseStreamSession(session)
}

/**
 * Since detach-on-navigation (#1225) the backend ignores a bare disconnect,
 * so every explicit Stop flags the turn through a cancel endpoint. Guests
 * have no auth session: the auth-guarded /stop-stream would answer 401 and
 * force a "session expired" redirect (issue #1037), so they use the public
 * guest endpoint, authorized by the server-issued guest session id.
 */
async function notifyBackendOfStop(
  trackId: number | undefined,
  chatId: number | null | undefined,
  ctx: StopContext
): Promise<void> {
  if (ctx.isGuest) {
    if (trackId && ctx.guestSessionId) {
      try {
        await chatApi.stopGuestStream(ctx.guestSessionId, trackId)
      } catch (error) {
        console.error('❌ Failed to notify backend (guest):', error)
      }
    } else {
      console.warn('⚠️ No trackId or guest session - skipping backend notification')
    }
  } else if (trackId) {
    try {
      await chatApi.stopStream(trackId, chatId)
    } catch (error) {
      console.error('❌ Failed to notify backend:', error)
    }
  } else {
    console.warn('⚠️ No trackId - skipping backend notification')
  }
}

/**
 * A stopped "Continue response": the backend keeps what the continuation
 * wrote in the stored answer, so nothing is saved here. The answer is still
 * cut off, so Continue is offered again.
 */
function keepStoppedContinuation(
  message: Message,
  chatId: number | undefined,
  ctx: StopContext
): void {
  message.truncated = true
  if (chatId) ctx.chats.clearLocalTurnFinished(chatId)
  ctx.history.finishStreamingMessage(message.id)
}

/**
 * Stop adds nothing: what was written stays, an answer that wrote nothing
 * goes. The kept answer is saved in the chat the turn started in, not the
 * one open now. Guests and incognito turns save nothing on the server.
 */
function settleStoppedAnswer(
  message: Message,
  trackId: number | undefined,
  chatId: number | undefined,
  ctx: StopContext
): void {
  // A voice reply that was still loading has nothing left to load.
  message.parts = message.parts.filter((p) => p.type !== 'tts_loading')
  const finalContent = message.parts
    .filter((p) => p.type === 'text')
    .map((p) => p.content || '')
    .join('\n\n')

  ctx.history.finishStreamingMessage(message.id)
  if (!hasAnswerContent(message.parts)) ctx.history.removeMessage(message.id)

  if (ctx.isGuest || ctx.incognito) return
  if (!trackId || !chatId) {
    console.warn('⚠️ Cannot save cancelled message - missing trackId or chatId', {
      trackIdToSave: trackId,
      chatIdToSave: chatId,
    })
    return
  }
  saveCancelledAnswer(ctx.history, { trackId, chatId, content: finalContent, message }).catch(
    (error) => console.error('❌ Failed to save cancelled message to backend:', error)
  )
}

/** Save the stopped answer, then give it its id and model so its footer shows. */
async function saveCancelledAnswer(
  history: StopContext['history'],
  turn: { trackId: number; chatId: number; content: string; message: Message }
): Promise<void> {
  const { message } = turn
  try {
    const data = await httpClient('/api/v1/messages/save-cancelled', {
      method: 'POST',
      body: JSON.stringify({
        trackId: turn.trackId,
        chatId: turn.chatId,
        content: turn.content,
        provider: message.provider,
        model: message.modelLabel,
        topic: message.topic,
      }),
      schema: SaveCancelledMessageResponseSchema,
    })

    const saved = history.messages.find((m) => m.id === message.id)
    if (!saved || !data.messageId) return
    saved.backendMessageId = data.messageId
    if (data.topic) saved.topic = data.topic
    if (data.provider) saved.provider = data.provider
    if (data.model) saved.modelLabel = data.model
    if (data.provider && data.model) {
      // A cancelled message has no model id.
      saved.aiModels = { chat: { provider: data.provider, model: data.model, model_id: null } }
    }
  } catch (error) {
    console.error('❌ Error saving cancelled message:', error)
  }
}

/**
 * Tear down the active stream and unblock the composer without the global
 * Stop's "cancelled by user" text. Used when a per-card Stop cancels the only
 * running step (issue #1141) and when the view detaches from a running turn.
 */
export function endTurnLocally(session: StreamSession, ctx: StopContext): void {
  session.abortController?.abort()
  if (session.stopStreaming) {
    session.stopStreaming()
    session.stopStreaming = null
  }
  stopSessionAudio(session)
  session.indicator.clear()

  const streamingMessage = ctx.history.messages.find((m) => m.isStreaming)
  if (streamingMessage) {
    if (streamingMessage.taskPlan) {
      streamingMessage.taskPlan.active = false
    }
    ctx.history.finishStreamingMessage(streamingMessage.id)
  }
  if (session.chatId) {
    ctx.chats.clearLocalTurnFinished(session.chatId)
  }

  releaseStreamSession(session)
}
