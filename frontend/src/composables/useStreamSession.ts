import { ref, type Ref } from 'vue'
import { AudioStreamer } from '@/utils/AudioStreamer'
import { startBargeInMonitor } from '@/services/voice/bargeIn'
import type {
  ProcessingIndicator,
  StreamingProcessingMetadata,
} from '@/services/chat/stream/streamTurn'

/**
 * The turn a chat view is streaming right now: what Stop aborts and closes,
 * the ids the backend needs to cancel and save it, the spoken reply, and the
 * status line under the answer. One per chat view.
 */
export interface StreamSession {
  /** Aborted by Stop and by leaving: the painter stops, the transport closes. */
  abortController: AbortController | null
  /** Closes the live connection of the turn. */
  stopStreaming: (() => void) | null
  /** The turn's id on the server, for Stop and for saving a stopped answer. */
  trackId: number | undefined
  /** The chat the turn was started in; the person may have switched since. */
  chatId: number | undefined
  /**
   * The stored answer a "Continue response" turn appends to. A Stop keeps
   * the text in that answer and saves no reply of its own.
   */
  continuesMessageId: number | undefined
  audio: AudioStreamer | null
  stopBargeIn: (() => void) | null
  /** Stop was pressed and is still telling the server: a second Stop asks nothing new. */
  readonly stopping: Ref<boolean>
  readonly isAudioStreaming: Ref<boolean>
  readonly processingStatus: Ref<string>
  readonly processingMetadata: Ref<StreamingProcessingMetadata>
  readonly indicator: ProcessingIndicator
}

export function useStreamSession(): StreamSession {
  const processingStatus = ref('')
  const processingMetadata = ref<StreamingProcessingMetadata>({})
  return {
    abortController: null,
    stopStreaming: null,
    trackId: undefined,
    chatId: undefined,
    continuesMessageId: undefined,
    audio: null,
    stopBargeIn: null,
    stopping: ref(false),
    isAudioStreaming: ref(false),
    processingStatus,
    processingMetadata,
    indicator: {
      set: (status, metadata = {}) => {
        processingStatus.value = status
        processingMetadata.value = metadata
      },
      clear: () => {
        processingStatus.value = ''
        processingMetadata.value = {}
      },
      current: () => processingStatus.value,
      metadata: () => processingMetadata.value,
    },
  }
}

/** The turn is over for this view: Stop has nothing left to cancel. */
export function releaseStreamSession(session: StreamSession): void {
  session.abortController = null
  session.stopStreaming = null
  session.trackId = undefined
  session.chatId = undefined
  session.continuesMessageId = undefined
}

/** Silence the spoken reply, if one is playing. */
export function stopSessionAudio(session: StreamSession): void {
  if (session.audio) {
    session.audio.stop()
    session.audio = null
  }
  session.isAudioStreaming.value = false
}

/**
 * A spoken answer: barge-in listens while it plays and hands the turn back to
 * the person's voice; a read-aloud failure is shown on the answer.
 */
export function startVoiceReply(
  session: StreamSession,
  hooks: { onBargeIn: () => void; onFailure: () => void }
): void {
  const audio = new AudioStreamer()
  session.audio = audio
  session.isAudioStreaming.value = true
  audio.setOnPlaybackStart(() => {
    session.stopBargeIn?.()
    session.stopBargeIn = startBargeInMonitor(() => {
      session.stopBargeIn?.()
      session.stopBargeIn = null
      session.audio?.stop()
      hooks.onBargeIn()
    })
  })
  audio.setOnFinished(() => {
    session.stopBargeIn?.()
    session.stopBargeIn = null
    session.isAudioStreaming.value = false
    session.audio = null
  })
  audio.setOnFailure(() => {
    hooks.onFailure()
    session.isAudioStreaming.value = false
    session.audio = null
  })
}
