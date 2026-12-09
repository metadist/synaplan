import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { computed, nextTick, ref } from 'vue'
import ChatInput from '@/components/ChatInput.vue'

// In a live conversation the composer stays as it is and stays usable: what
// is typed or attached goes into the call. Two buttons change their job: the
// microphone mutes the call and the live button ends it.

const MIC_BUTTON = '[data-testid="btn-chat-voice"]'
const LIVE_BUTTON = '[data-testid="btn-chat-live-voice"]'
const SEND_BUTTON = '[data-testid="btn-chat-send"]'
const INPUT = '[data-testid="input-chat-message"]'

const webSpeechSupported = false
let recorderOptions: { onStart?: () => void } = {}
let resolveTranscription: (value: unknown) => void = () => {}
const showError = vi.fn()
const showWarning = vi.fn()

const live = vi.hoisted(() => ({
  phase: null as unknown as { value: string },
  muted: null as unknown as { value: boolean },
  typing: null as unknown as { value: boolean },
  sendTyped: vi.fn(),
  end: vi.fn(),
  toggleMute: vi.fn(),
  press: vi.fn(),
}))

vi.mock('@/composables/useLiveVoice', () => ({
  useLiveVoice: () => {
    live.phase = ref('idle')
    live.muted = ref(false)
    live.typing = ref(false)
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
      typing: live.typing,
      sendTyped: live.sendTyped,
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
        Textarea: {
          props: ['modelValue'],
          emits: ['update:modelValue'],
          template:
            '<textarea :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
          methods: { focus() {} },
        },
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
    // A draft one test left in the composer must not open the next one with text.
    localStorage.clear()
    sessionStorage.clear()
    recorderOptions = {}
    void recorderOptions
    void resolveTranscription
    live.end.mockClear()
    live.toggleMute.mockClear()
    live.sendTyped.mockReset().mockResolvedValue(true)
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
    expect(wrapper.get(INPUT).attributes('disabled')).toBeUndefined()
    expect(wrapper.find(SEND_BUTTON).exists()).toBe(false)
    expect(wrapper.get('[data-testid="input-chat-message"]').attributes('placeholder')).toBe(
      'chatInput.liveVoice.composerHint'
    )
  })

  it('gives the action slot to Send once something is typed and keeps a quiet end button', async () => {
    const wrapper = await call()
    expect(wrapper.get(LIVE_BUTTON).classes()).toContain('btn-danger')

    await wrapper.get(INPUT).setValue('What is in my notes?')

    const end = wrapper.get(LIVE_BUTTON)
    expect(wrapper.findAll(LIVE_BUTTON)).toHaveLength(1)
    expect(end.attributes('aria-label')).toBe('chatInput.liveVoice.end')
    expect(end.classes()).toContain('live-end--quiet')
    expect(end.classes()).not.toContain('btn-danger')
    // Send is the last control; the end button stands before the microphone.
    const order = wrapper
      .findAll('[data-testid="section-chat-primary-actions"] button')
      .map((button) => button.attributes('data-testid'))
    expect(order.slice(-3)).toEqual(['btn-chat-live-voice', 'btn-chat-voice', 'btn-chat-send'])
    await wrapper.get(SEND_BUTTON).trigger('click')
    await flushPromises()

    expect(live.sendTyped).toHaveBeenCalledWith(
      'What is in my notes?',
      [],
      {},
      { text: 'What is in my notes?', tool: null, quote: null }
    )
    expect(wrapper.emitted('send')).toBeUndefined()
    expect((wrapper.get(INPUT).element as HTMLTextAreaElement).value).toBe('')
    expect(live.end).not.toHaveBeenCalled()
    // The field is empty again: the slot is the end button once more.
    expect(wrapper.find(SEND_BUTTON).exists()).toBe(false)
    expect(wrapper.get(LIVE_BUTTON).classes()).toContain('btn-danger')
  })

  it('ends the call from the quiet button while a draft is open', async () => {
    const wrapper = await call()
    await wrapper.get(INPUT).setValue('Draft')
    await wrapper.get(LIVE_BUTTON).trigger('click')

    expect(live.end).toHaveBeenCalledTimes(1)
    expect(live.sendTyped).not.toHaveBeenCalled()
  })

  it('still sends while the open transcript bubble of the call streams', async () => {
    const wrapper = await call()
    await wrapper.setProps({ isStreaming: true })
    await wrapper.get(INPUT).setValue('And the second file?')

    expect(wrapper.get(SEND_BUTTON).attributes('aria-label')).toBe('chatInput.send')
    await wrapper.get(SEND_BUTTON).trigger('click')
    await flushPromises()

    expect(live.sendTyped.mock.calls[0]?.[0]).toBe('And the second file?')
    expect(wrapper.emitted('stop')).toBeUndefined()
  })

  it('sends the quoted passage with the message and hides the model choice', async () => {
    const wrapper = await call()
    await wrapper.setProps({ quote: { text: 'the passage', messageId: 41 } })
    await wrapper.get(INPUT).setValue('What does this mean?')
    await wrapper.get(SEND_BUTTON).trigger('click')
    await flushPromises()

    expect(live.sendTyped).toHaveBeenCalledWith(
      'What does this mean?',
      [],
      { quote: { text: 'the passage', messageId: 41 } },
      { text: 'What does this mean?', tool: null, quote: { text: 'the passage', messageId: 41 } }
    )
    expect(wrapper.emitted('clearQuote')).toHaveLength(1)
    expect(wrapper.findComponent({ name: 'ModelDropdown' }).exists()).toBe(false)
  })

  it('keeps the text when the call did not take the message', async () => {
    live.sendTyped.mockResolvedValue(false)
    const wrapper = await call()
    await wrapper.get(INPUT).setValue('Hello')
    await wrapper.get(SEND_BUTTON).trigger('click')
    await flushPromises()

    expect((wrapper.get(INPUT).element as HTMLTextAreaElement).value).toBe('Hello')
  })

  it('does not take a second message while the first one is being answered', async () => {
    const wrapper = await call()
    live.typing.value = true
    await wrapper.get(INPUT).setValue('And another thing')

    expect(wrapper.get(SEND_BUTTON).attributes('disabled')).toBeDefined()
    await wrapper.get(SEND_BUTTON).trigger('click')
    await flushPromises()
    expect(live.sendTyped).not.toHaveBeenCalled()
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
