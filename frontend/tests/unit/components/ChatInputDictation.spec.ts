import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ChatInput from '@/components/ChatInput.vue'
import { ApiError } from '@/services/api/httpClient'

// MOBILE-APP SEAM: `startDictation()` is exposed for the iOS "Start dictation"
// App Shortcut, so it is reached from outside the component and never through
// the microphone button these specs otherwise exercise. It has to stay safe on
// a server without speech-to-text and on a second tap while already recording.

let speechToTextAvailable = true
let browserSpeech = false
let recorderOptions: {
  onStart?: () => void
  onDataAvailable?: (blob: Blob) => void
  onStop?: () => void
} = {}
let speechOptions: {
  onStart?: () => void
  onResult?: (snapshot: { final: string; interim: string }) => void
  onEnd?: () => void
} = {}
const startRecognition = vi.fn(async () => {
  speechOptions.onStart?.()
})
const startRecording = vi.fn(async () => {
  recorderOptions.onStart?.()
})
const showError = vi.fn()

vi.mock('vue-router', () => ({
  useRoute: () => ({ query: {}, fullPath: '/chat' }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}))

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string) => key, locale: { value: 'en' } }),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({
    error: showError,
    success: vi.fn(),
    warning: vi.fn(),
    info: vi.fn(),
    push: vi.fn(),
    remove: vi.fn(),
    notifications: { value: [] },
  }),
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({
    speech: {
      webSpeechEnabled: true,
      whisperEnabled: speechToTextAvailable,
      speechToTextAvailable,
    },
  }),
}))

vi.mock('@/services/webSpeechService', () => ({
  isWebSpeechSupported: () => browserSpeech,
  WebSpeechService: class {
    start: () => Promise<void>
    stop = vi.fn()
    abort = vi.fn()
    constructor(options: typeof speechOptions) {
      speechOptions = options
      this.start = startRecognition
    }
  },
}))

vi.mock('@/services/audioRecorder', () => ({
  AudioRecorder: class {
    startRecording: () => Promise<void>
    constructor(options: typeof recorderOptions) {
      recorderOptions = options
      // Assigned here rather than as a class field: the mock factory runs
      // while the outer `const` is still in its temporal dead zone.
      this.startRecording = startRecording
    }
    checkSupport = vi.fn().mockResolvedValue({ supported: true, hasDevices: true })
    stopRecording = vi.fn()
  },
}))

const transcribeAudio = vi.fn()

vi.mock('@/services/api/chatApi', () => ({
  chatApi: {
    uploadChatFile: vi.fn(),
    transcribeAudio: (...args: unknown[]) => transcribeAudio(...args),
  },
}))

interface DictationInput {
  startDictation: () => Promise<boolean>
  message: string
}

const mountInput = (props: { isGuestMode?: boolean } = {}): VueWrapper =>
  mount(ChatInput, {
    props,
    global: {
      mocks: { $t: (key: string) => key },
      stubs: {
        Icon: true,
        Textarea: { template: '<textarea />', methods: { focus() {} } },
        CommandPalette: true,
        FileMentionPalette: true,
        ToolsDropdown: true,
        ToolBadge: true,
        ModelDropdown: true,
        KnowledgeFolderPicker: true,
        FileSelectionModal: true,
        PastedTextCard: true,
        PastedTextModal: true,
        QuoteChip: true,
      },
    },
  })

const dictationOf = (wrapper: VueWrapper): DictationInput => wrapper.vm as unknown as DictationInput

describe('ChatInput.startDictation', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    speechToTextAvailable = true
    browserSpeech = false
    recorderOptions = {}
    speechOptions = {}
    startRecording.mockClear()
    startRecognition.mockClear()
    showError.mockClear()
    transcribeAudio.mockReset()
    transcribeAudio.mockResolvedValue({ text: '', file_id: 1 })
  })

  it('starts recording when the server can transcribe', async () => {
    const wrapper = mountInput()

    await expect(dictationOf(wrapper).startDictation()).resolves.toBe(true)
    expect(startRecording).toHaveBeenCalledTimes(1)
    expect(showError).not.toHaveBeenCalled()
  })

  it('leaves a running recording alone instead of stopping it', async () => {
    // The shortcut can be fired again while the microphone is already live.
    // Forwarding that to `toggleRecording()` would end the dictation the user
    // just asked for, so the second call has to be a no-op.
    const wrapper = mountInput()
    await dictationOf(wrapper).startDictation()

    await expect(dictationOf(wrapper).startDictation()).resolves.toBe(true)
    expect(startRecording).toHaveBeenCalledTimes(1)
  })

  it('records for the server even where the browser has its own recognition', async () => {
    // The browser engine hears only the interface language; the server
    // detects the spoken one. German speech in an English UI must come back German.
    browserSpeech = true
    const wrapper = mountInput()

    await expect(dictationOf(wrapper).startDictation()).resolves.toBe(true)
    expect(startRecording).toHaveBeenCalledTimes(1)
    expect(startRecognition).not.toHaveBeenCalled()
  })

  it('falls back to the browser only when the server cannot transcribe', async () => {
    speechToTextAvailable = false
    browserSpeech = true
    const wrapper = mountInput()

    await expect(dictationOf(wrapper).startDictation()).resolves.toBe(true)
    expect(startRecognition).toHaveBeenCalledTimes(1)
    expect(startRecording).not.toHaveBeenCalled()
  })

  it('gives a guest the browser engine, because a guest cannot upload a recording', async () => {
    browserSpeech = true
    const wrapper = mountInput({ isGuestMode: true })

    await expect(dictationOf(wrapper).startDictation()).resolves.toBe(true)
    expect(startRecognition).toHaveBeenCalledTimes(1)
    expect(startRecording).not.toHaveBeenCalled()
  })

  it('offers a guest no microphone where the browser has no engine', async () => {
    const wrapper = mountInput({ isGuestMode: true })

    await expect(dictationOf(wrapper).startDictation()).resolves.toBe(false)
    expect(showError).toHaveBeenCalledWith('chatInput.dictationUnavailable')
    expect(startRecording).not.toHaveBeenCalled()
  })

  it('never sends by itself after a pause, and keeps the words in the field', async () => {
    vi.useFakeTimers()
    try {
      speechToTextAvailable = false
      browserSpeech = true
      const wrapper = mountInput()
      await dictationOf(wrapper).startDictation()

      speechOptions.onResult?.({ final: 'Erster Satz.', interim: '' })
      await vi.advanceTimersByTimeAsync(10_000)
      speechOptions.onResult?.({ final: 'Erster Satz. Zweiter Satz.', interim: '' })
      speechOptions.onEnd?.()
      await vi.advanceTimersByTimeAsync(10_000)

      expect(wrapper.emitted('send')).toBeUndefined()
      expect(dictationOf(wrapper).message).toBe('Erster Satz. Zweiter Satz.')
    } finally {
      vi.useRealTimers()
    }
  })

  it('says the allowance is used up and takes the browser engine for the next dictation', async () => {
    browserSpeech = true
    transcribeAudio.mockRejectedValueOnce(
      new ApiError(429, 'Rate limit exceeded for TRANSCRIPTION')
    )
    const wrapper = mountInput()
    await dictationOf(wrapper).startDictation()

    recorderOptions.onDataAvailable?.(new Blob(['audio']))
    recorderOptions.onStop?.()
    await flushPromises()

    expect(showError).toHaveBeenCalledWith('chatInput.dictationLimitReached')
    expect(showError).not.toHaveBeenCalledWith('chatInput.dictationSttFailed')
    await expect(dictationOf(wrapper).startDictation()).resolves.toBe(true)
    expect(startRecognition).toHaveBeenCalledTimes(1)
    expect(startRecording).toHaveBeenCalledTimes(1)
  })

  it('explains itself instead of opening a dead microphone without a transcription path', async () => {
    speechToTextAvailable = false
    const wrapper = mountInput()

    await expect(dictationOf(wrapper).startDictation()).resolves.toBe(false)
    expect(showError).toHaveBeenCalledWith('chatInput.dictationUnavailable')
    expect(startRecording).not.toHaveBeenCalled()
  })
})
