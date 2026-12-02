import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { computed, nextTick, ref } from 'vue'
import ChatInput from '@/components/ChatInput.vue'

// In a live conversation the composer stays as it is. Only two buttons change
// their job: the microphone mutes the call and the live button ends it.

const MIC_BUTTON = '[data-testid="btn-chat-voice"]'
const LIVE_BUTTON = '[data-testid="btn-chat-live-voice"]'

const webSpeechSupported = false
let recorderOptions: { onStart?: () => void } = {}
let resolveTranscription: (value: unknown) => void = () => {}
const showError = vi.fn()
const showWarning = vi.fn()

const live = vi.hoisted(() => ({
  phase: null as unknown as { value: string },
  muted: null as unknown as { value: boolean },
  end: vi.fn(),
  toggleMute: vi.fn(),
  press: vi.fn(),
}))

vi.mock('@/composables/useLiveVoice', () => ({
  useLiveVoice: () => {
    live.phase = ref('idle')
    live.muted = ref(false)
    return {
      phase: live.phase,
      active: computed(() => live.phase.value !== 'idle'),
      options: ref(null),
      consentOpen: ref(false),
      muted: live.muted,
      micInterrupted: ref(false),
      redialing: ref(false),
      level: ref(0),
      outLevel: ref(0),
      secondsLeft: ref(null),
      budgetWarn: ref(false),
      budgetWrap: ref(false),
      company: ref(''),
      terminalAction: ref('close'),
      terminalMessageKey: ref('chatInput.liveVoice.terminal.ended'),
      terminalActionKey: ref('chatInput.liveVoice.terminal.actionClose'),
      press: live.press,
      allowConsent: vi.fn(),
      declineConsent: vi.fn(),
      end: live.end,
      toggleMute: live.toggleMute,
      dismiss: vi.fn(),
    }
  },
}))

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
    warning: showWarning,
    info: vi.fn(),
    push: vi.fn(),
    remove: vi.fn(),
    notifications: { value: [] },
  }),
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({
    voiceLive: { enabled: true },
    speech: {
      webSpeechEnabled: true,
      whisperEnabled: true,
      speechToTextAvailable: true,
    },
  }),
}))

vi.mock('@/services/webSpeechService', () => ({
  isWebSpeechSupported: () => webSpeechSupported,
  WebSpeechService: class {
    start = vi.fn().mockResolvedValue(undefined)
    stop = vi.fn()
    abort = vi.fn()
  },
}))

vi.mock('@/services/audioRecorder', () => ({
  AudioRecorder: class {
    constructor(options: typeof recorderOptions) {
      recorderOptions = options
    }
    checkSupport = vi.fn().mockResolvedValue({ supported: true, hasDevices: true })
    startRecording = vi.fn().mockImplementation(async () => {
      recorderOptions.onStart?.()
    })
    stopRecording = vi.fn()
  },
}))

vi.mock('@/services/api/chatApi', () => ({
  chatApi: {
    transcribeAudio: vi.fn().mockImplementation(
      () =>
        new Promise((resolve) => {
          resolveTranscription = resolve
        })
    ),
  },
}))

const mountInput = (): VueWrapper =>
  mount(ChatInput, {
    global: {
      mocks: { $t: (key: string) => key },
      stubs: {
        Icon: true,
        // Needs a real `focus`: the component focuses the textarea after a
        // transcript lands, and a bare stub turns that into an unhandled
        // rejection that has nothing to do with the behaviour under test.
        Textarea: { template: '<textarea />', methods: { focus() {} } },
        LiveMuteIcon: { template: '<i data-testid="icon-live-mute" />' },
        LiveVoicePanel: { template: '<div data-testid="panel-live-voice" />' },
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

describe('ChatInput in a live conversation', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    recorderOptions = {}
    void recorderOptions
    void resolveTranscription
    live.end.mockClear()
    live.toggleMute.mockClear()
  })

  const call = async (): Promise<VueWrapper> => {
    const wrapper = mountInput()
    live.phase.value = 'listening'
    await nextTick()
    return wrapper
  }

  it('keeps the composer and shows no panel while the call runs', async () => {
    const wrapper = await call()

    expect(wrapper.find('[data-testid="input-chat-message"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="panel-live-voice"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="input-chat-message"]').attributes('disabled')).toBeDefined()
    expect(wrapper.get('[data-testid="input-chat-message"]').attributes('placeholder')).toBe(
      'chatInput.liveVoice.composerHint'
    )
  })

  it('turns the live button into the button that ends the call', async () => {
    const wrapper = await call()
    const button = wrapper.get(LIVE_BUTTON)

    expect(button.attributes('aria-label')).toBe('chatInput.liveVoice.end')
    await button.trigger('click')

    expect(live.end).toHaveBeenCalledTimes(1)
    expect(live.press).not.toHaveBeenCalled()
  })

  it('turns the microphone into the mute switch, red while muted', async () => {
    const wrapper = await call()
    const button = wrapper.get(MIC_BUTTON)

    expect(wrapper.find('[data-testid="icon-live-mute"]').exists()).toBe(true)
    expect(button.attributes('aria-label')).toBe('chatInput.liveVoice.mute')
    expect(button.attributes('aria-pressed')).toBe('false')
    expect(button.classes()).toContain('icon-ghost')

    await button.trigger('click')
    expect(live.toggleMute).toHaveBeenCalledTimes(1)

    live.muted.value = true
    await nextTick()

    expect(button.attributes('aria-label')).toBe('chatInput.liveVoice.unmute')
    expect(button.attributes('aria-pressed')).toBe('true')
    expect(button.classes()).toContain('bg-red-500')
  })

  it('gives both buttons their usual job back after the call', async () => {
    const wrapper = await call()
    live.phase.value = 'idle'
    await nextTick()

    expect(wrapper.find('[data-testid="icon-live-mute"]').exists()).toBe(false)
    expect(wrapper.get(MIC_BUTTON).attributes('aria-label')).toBe('chatInput.voice')
    expect(wrapper.get(MIC_BUTTON).attributes('aria-pressed')).toBeUndefined()
    expect(wrapper.get(LIVE_BUTTON).attributes('aria-label')).toBe('chatInput.liveVoice.button')
    expect(wrapper.get('[data-testid="input-chat-message"]').attributes('disabled')).toBeUndefined()
  })

  it('says why the call ended in the panel above the composer', async () => {
    const wrapper = await call()
    live.phase.value = 'ended'
    await nextTick()

    expect(wrapper.find('[data-testid="panel-live-voice"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="input-chat-message"]').exists()).toBe(true)
  })
})
