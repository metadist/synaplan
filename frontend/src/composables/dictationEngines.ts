import { nextTick, type Ref } from 'vue'
import { AudioRecorder } from '@/services/audioRecorder'
import { WebSpeechService } from '@/services/webSpeechService'
import { chatApi } from '@/services/api/chatApi'
import { ApiError } from '@/services/api/httpClient'
import type { useNotification } from '@/composables/useNotification'
import type { useIncognitoStore } from '@/stores/incognito'
import { speechFailureMessageKey } from '@/utils/speechFailure'

/** What both dictation engines read and write. Built once by `useDictation`. */
export interface DictationContext {
  /** The composer text the dictation writes into. */
  message: Ref<string>
  /** Held while a recording uploads, so Send waits for the transcript. */
  uploading: Ref<boolean>
  isRecording: Ref<boolean>
  transcribing: Ref<boolean>
  focusField: () => void
  /** True once the composer unmounted: a late callback writes nothing and uploads nothing. */
  gone: () => boolean
  t: (key: string, params?: Record<string, unknown>) => string
  notify: Pick<ReturnType<typeof useNotification>, 'error' | 'warning' | 'success'>
  incognito: ReturnType<typeof useIncognitoStore>
  /** True once the server refused a recording because the allowance is used up. */
  serverSpent: Ref<boolean>
}

/**
 * The browser's own recognition (Web Speech API), the fallback for a server
 * that cannot transcribe. It hears one language, the interface language, and
 * writes the words into the field as it hears them.
 */
export function browserEngine(ctx: DictationContext, language: () => string) {
  let service: WebSpeechService | null = null
  // The text before dictation started, then the session so far.
  let base = ''
  let finals = ''
  let interim = ''
  const text = () => {
    const separator = base && (finals || interim) ? ' ' : ''
    return base + separator + finals + (finals && interim ? ' ' : '') + interim
  }
  const reset = () => {
    base = ''
    finals = ''
    interim = ''
  }

  async function start() {
    base = ctx.message.value
    finals = ''
    interim = ''
    const next = new WebSpeechService({
      language: language(),
      interimResults: true,
      continuous: true,
      onStart: () => {
        ctx.isRecording.value = true
        ctx.notify.success(ctx.t('chatInput.listeningStarted'))
      },
      onEnd: () => {
        if (ctx.gone()) return
        ctx.isRecording.value = false
        ctx.message.value = text()
        reset()
        ctx.focusField()
      },
      onResult: (snapshot) => {
        if (ctx.gone()) return
        // Assign the whole session, never append: Android Chrome re-emits the
        // same final segment across events (#898).
        finals = snapshot.final
        interim = snapshot.interim
        ctx.message.value = text()
      },
      onError: (error) => {
        if (ctx.gone()) return
        if (error.type !== 'no_speech') ctx.notify.error(error.userMessage)
        ctx.isRecording.value = false
      },
    })
    service = next
    try {
      await next.start()
      if (ctx.gone()) {
        next.abort()
        service = null
      }
    } catch (err: unknown) {
      const errMessage = err instanceof Error ? err.message : 'Unknown error'
      ctx.notify.error(ctx.t('chatInput.speechError', { error: errMessage }))
      ctx.isRecording.value = false
    }
  }

  return {
    start,
    /** Stop listening; the last words still arrive through onEnd. */
    stop() {
      service?.stop()
      service = null
    },
    /** Abort at once. `keepText` keeps what was heard so far in the field. */
    abort(keepText: boolean) {
      const heard = text()
      if (keepText && heard) ctx.message.value = heard
      service?.abort()
      service = null
      reset()
    },
  }
}

/**
 * Records for the server, which detects the spoken language. The transcript
 * arrives in one piece after stop.
 */
export function recorderEngine(ctx: DictationContext) {
  let recorder: AudioRecorder | null = null
  let discardNext = false

  async function start() {
    try {
      const next = new AudioRecorder({
        onStart: () => {
          if (ctx.gone()) return
          ctx.isRecording.value = true
          ctx.notify.success(ctx.t('chatInput.recordingStarted'))
        },
        onStop: () => {
          if (ctx.gone()) return
          ctx.isRecording.value = false
        },
        onDataAvailable: async (audioBlob: Blob) => {
          if (ctx.gone()) return
          if (discardNext) {
            discardNext = false
            return
          }
          await transcribeInto(ctx, audioBlob)
        },
        onError: (error) => {
          if (ctx.gone()) return
          ctx.notify.error(ctx.t(error.messageKey))
          ctx.isRecording.value = false
        },
      })
      recorder = next
      // Unmount can happen while permission is pending; stop again after each
      // await so a stream that opens later is not left running.
      const support = await next.checkSupport()
      if (ctx.gone()) {
        next.stopRecording()
        return
      }
      if (!support.supported || !support.hasDevices) {
        if (support.error) ctx.notify.error(ctx.t(support.error.messageKey))
        return
      }
      await next.startRecording()
      if (ctx.gone()) next.stopRecording()
    } catch (err: unknown) {
      const error = err as { messageKey?: string; message?: string }
      ctx.notify.error(
        error.messageKey
          ? ctx.t(error.messageKey)
          : ctx.t('chatInput.recordingError', { error: error.message || 'Unknown error' })
      )
      ctx.isRecording.value = false
    }
  }

  return {
    start,
    get exists() {
      return recorder !== null
    },
    /** Stop recording; the audio is then transcribed. */
    stop() {
      recorder?.stopRecording()
    },
    /** Stop the microphone and drop the recording, so nothing is uploaded. */
    discard() {
      if (!recorder) return
      discardNext = true
      recorder.stopRecording()
    },
  }
}

async function transcribeInto(ctx: DictationContext, audioBlob: Blob) {
  // Set before the first await: the recorder hands over the audio before its
  // onStop, so the strip goes straight from "recording" to "transcribing".
  ctx.transcribing.value = true
  ctx.uploading.value = true
  try {
    // Incognito recordings are ephemeral and tracked for the session-end cleanup.
    const result = await chatApi.transcribeAudio(audioBlob, undefined, {
      incognito: ctx.incognito.active,
    })
    if (ctx.incognito.active && result.file_id) {
      ctx.incognito.registerFile(result.file_id)
    }
    if (result.extraction_error === 'audio_transcription_failed') {
      // Empty text here means speech-to-text is missing or failed, not "no
      // speech" (#1908). The code names the recovery.
      ctx.notify.error(ctx.t(speechFailureMessageKey(result.speech_failure, 'dictation')))
    } else if (result.text) {
      ctx.message.value += (ctx.message.value ? ' ' : '') + result.text
      nextTick(ctx.focusField)
    } else {
      ctx.notify.warning(ctx.t('chatInput.noSpeechDetected'))
    }
  } catch (err) {
    if (err instanceof ApiError && err.status === 429) {
      // The allowance is used up: the next dictation takes the browser's
      // recognition where there is one, and no recording is sent in vain.
      ctx.serverSpent.value = true
      ctx.notify.error(ctx.t('chatInput.dictationLimitReached'))
    } else {
      ctx.notify.error(ctx.t('chatInput.dictationSttFailed'))
    }
  } finally {
    ctx.isRecording.value = false
    ctx.transcribing.value = false
    ctx.uploading.value = false
  }
}
