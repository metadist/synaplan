import { computed, onUnmounted, ref, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { isWebSpeechSupported } from '@/services/webSpeechService'
import { isNativeApp } from '@/services/api/nativeRuntime'
import { useConfigStore } from '@/stores/config'
import { useIncognitoStore } from '@/stores/incognito'
import { useNotification } from '@/composables/useNotification'
import { browserEngine, recorderEngine, type DictationContext } from './dictationEngines'

/** BCP-47 tags for the browser fallback, which hears exactly one language. */
const BROWSER_LANGUAGES: Record<string, string> = {
  en: 'en-US',
  de: 'de-DE',
  fr: 'fr-FR',
  es: 'es-ES',
  tr: 'tr-TR',
  it: 'it-IT',
  pt: 'pt-BR',
  nl: 'nl-NL',
  pl: 'pl-PL',
  ru: 'ru-RU',
  ja: 'ja-JP',
  zh: 'zh-CN',
  ko: 'ko-KR',
}
const browserLanguage = (locale: string) => BROWSER_LANGUAGES[locale] || locale || 'en-US'

interface DictationOptions {
  message: Ref<string>
  uploading: Ref<boolean>
  /** A guest cannot upload, so the server cannot transcribe for them. */
  guest: () => boolean
  /** Puts the cursor back into the field once the transcript is there. */
  focusField: () => void
  /** Runs when the person starts a dictation. */
  onStart: () => void
}

/**
 * The composer's microphone.
 *
 * The server transcribes whenever it can for a signed-in person (a guest
 * cannot upload). It detects the spoken language, so
 * German speech in an English interface comes back in German. The browser's
 * own recognition is only the fallback for a server without transcription:
 * it hears the interface language only and sends the audio to the browser
 * vendor, so `WEB_SPEECH_ENABLED=false` turns it off.
 *
 * MOBILE-APP SEAM: never the browser engine in the app. iOS WKWebView exposes
 * `webkitSpeechRecognition` without a working service behind it, and only the
 * recorder's `getUserMedia` brings up the real permission prompt.
 *
 * Nothing is sent by itself: the text waits in the field until the person
 * sends it, however long they pause.
 *
 * When the server refuses a recording because the person's transcription
 * allowance is used up, the rest of the session takes the browser engine
 * where there is one.
 */
/** Which engine the microphone uses, and whether there is one at all. */
function engineChoice(guest: () => boolean, serverSpent: Ref<boolean>) {
  const configStore = useConfigStore()
  const serverTranscribes = computed(
    () => configStore.speech.speechToTextAvailable && !guest() && !serverSpent.value
  )
  const useWebSpeech = computed(
    () =>
      !serverTranscribes.value &&
      isWebSpeechSupported() &&
      !isNativeApp() &&
      configStore.speech.webSpeechEnabled
  )
  const showMicrophoneButton = computed(() => serverTranscribes.value || useWebSpeech.value)
  return { useWebSpeech, showMicrophoneButton }
}

export function useDictation(options: DictationOptions) {
  const { t, locale } = useI18n()
  const isRecording = ref(false)
  const transcribing = ref(false)
  const serverSpent = ref(false)
  let unmounted = false
  const ctx: DictationContext = {
    message: options.message,
    uploading: options.uploading,
    isRecording,
    transcribing,
    focusField: options.focusField,
    gone: () => unmounted,
    t: (key, params) => (params ? t(key, params) : t(key)),
    notify: useNotification(),
    incognito: useIncognitoStore(),
    serverSpent,
  }
  const browser = browserEngine(ctx, () => browserLanguage(locale.value))
  const recorder = recorderEngine(ctx)

  const { useWebSpeech, showMicrophoneButton } = engineChoice(options.guest, serverSpent)
  // The strip belongs to the server path, where no text arrives before the
  // upload completes; the browser fallback writes words into the field itself.
  const showVoiceActivity = computed(
    () => !useWebSpeech.value && (isRecording.value || transcribing.value)
  )
  const voiceActivityLabel = computed(() =>
    t(transcribing.value ? 'chatInput.voiceStatus.transcribing' : 'chatInput.voiceStatus.recording')
  )

  /**
   * Before a send. The browser's live words stay in the field and recognition
   * ends, so a late result cannot write into the cleared composer. A server
   * recording is not dropped: it is transcribed into the field, and the send
   * waits for the person to see the words. True while that transcript is pending.
   */
  function settleBeforeSend(): boolean {
    if (isRecording.value && recorder.exists && !useWebSpeech.value) {
      recorder.stop()
      return true
    }
    browser.abort(isRecording.value)
    isRecording.value = false
    return false
  }

  async function toggleRecording() {
    if (isRecording.value) {
      browser.stop()
      // The recorder's callbacks clear `isRecording`: MediaRecorder stops
      // asynchronously, and clearing it here would blink the strip off for a
      // frame before `transcribing` is set.
      if (recorder.exists) recorder.stop()
      else isRecording.value = false
      return
    }
    // One recording at a time: the pending upload still owns the shared state.
    if (transcribing.value) return
    options.onStart()
    await (useWebSpeech.value ? browser.start() : recorder.start())
  }

  /**
   * MOBILE-APP SEAM: the iOS Shortcuts "Start dictation" action. A second call
   * while recording leaves the dictation running; a server without any
   * transcription path says so instead of opening a dead microphone.
   */
  async function startDictation(): Promise<boolean> {
    if (isRecording.value) return true
    if (!showMicrophoneButton.value) {
      ctx.notify.error(t('chatInput.dictationUnavailable'))
      return false
    }
    await toggleRecording()
    return isRecording.value
  }

  onUnmounted(() => {
    unmounted = true
    browser.abort(false)
    recorder.discard()
    isRecording.value = false
  })

  return {
    isRecording,
    transcribing,
    useWebSpeech,
    showMicrophoneButton,
    showVoiceActivity,
    voiceActivityLabel,
    toggleRecording,
    settleBeforeSend,
    startDictation,
  }
}
