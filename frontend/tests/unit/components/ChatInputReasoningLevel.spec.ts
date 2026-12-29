import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ChatInput from '@/components/ChatInput.vue'
import { useAiConfigStore } from '@/stores/aiConfig'
import { useChatsStore } from '@/stores/chats'
import type { ComposerHandle } from '@/components/chat/composerHandle'
import type { AIModel } from '@/types/ai-models'

vi.mock('vue-router', () => ({
  useRoute: () => ({ query: {}, fullPath: '/chat' }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}))

vi.mock('vue-i18n', () => ({
  useI18n: () => ({
    t: (key: string) => key,
    locale: { value: 'en' },
  }),
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({
    speech: {
      webSpeechEnabled: false,
      whisperEnabled: false,
      speechToTextAvailable: false,
    },
  }),
}))

vi.mock('@/services/api/chatApi', () => ({
  chatApi: {
    uploadChatFile: vi.fn(),
    transcribeAudio: vi.fn(),
  },
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({
    success: vi.fn(),
    error: vi.fn(),
    warning: vi.fn(),
    info: vi.fn(),
  }),
}))

vi.mock('@/services/filesService', () => ({
  getFileGroups: vi.fn().mockResolvedValue([]),
  deleteFile: vi.fn(),
}))

const TextareaStub = {
  props: ['modelValue'],
  emits: ['update:modelValue'],
  template:
    '<textarea data-testid="input-chat-message" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
  methods: {
    focus() {},
  },
}

const chatModel = (overrides: Partial<AIModel> = {}): AIModel => ({
  id: 55,
  service: 'OpenAI',
  name: 'GPT-5.4',
  tag: 'CHAT',
  providerId: 'gpt-5.4',
  quality: 9,
  rating: 1,
  priceIn: 1,
  priceOut: 1,
  description: null,
  isSystemModel: false,
  features: ['reasoning'],
  reasoningLevels: ['none', 'low', 'medium', 'high', 'xhigh'],
  reasoningEffortDefault: 'medium',
  ...overrides,
})

const mountInput = () =>
  mount(ChatInput, {
    global: {
      mocks: { $t: (key: string) => key },
      stubs: {
        Icon: true,
        Textarea: TextareaStub,
        CommandPalette: true,
        FileMentionPalette: true,
        ToolsDropdown: true,
        ToolBadge: true,
        KnowledgeFolderPicker: true,
        FileSelectionModal: true,
        PastedTextModal: true,
        QuoteChip: true,
        DesktopJobCard: true,
      },
    },
  })

describe('ChatInput reasoning level', () => {
  beforeEach(() => {
    localStorage.clear()
    setActivePinia(createPinia())
  })

  it('shows the model default on the chip and sends that level', async () => {
    const store = useAiConfigStore()
    store.models.CHAT = [chatModel()]
    store.defaults.CHAT = 55

    const wrapper = mountInput()
    await flushPromises()

    expect(wrapper.find('[data-testid="dropdown-plus-panel"]').exists()).toBe(false)
    expect(
      wrapper.get('[data-testid="reasoning-level-current"] [data-level]').attributes('data-level')
    ).toBe('medium')

    await wrapper.get('[data-testid="btn-model-toggle"]').trigger('click')
    await wrapper.get('[data-testid="btn-reasoning-toggle"]').trigger('click')
    await wrapper.get('[data-testid="btn-reasoning-xhigh"]').trigger('click')
    await wrapper.get('[data-testid="input-chat-message"]').setValue('Explain this')
    await wrapper.get('[data-testid="btn-chat-send"]').trigger('click')

    const sent = wrapper.emitted('send')?.[0] as [
      string,
      { includeReasoning?: boolean; reasoningEffort?: string },
    ]
    expect(sent[1]).toMatchObject({ includeReasoning: true, reasoningEffort: 'xhigh' })
  })

  it('keeps model, level and folder for the next question and hands them out for an edit', async () => {
    const store = useAiConfigStore()
    store.models.CHAT = [chatModel(), chatModel({ id: 77, name: 'GPT-5.4 pro' })]
    store.defaults.CHAT = 55
    const wrapper = mountInput()
    await flushPromises()

    await wrapper.get('[data-testid="btn-model-toggle"]').trigger('click')
    await wrapper.get('[data-testid="btn-model-77"]').trigger('click')
    await wrapper.get('[data-testid="btn-chat-plus"]').trigger('click')
    await wrapper
      .getComponent({ name: 'KnowledgeFolderPicker' })
      .vm.$emit('update:modelValue', 'Contracts')
    await wrapper.get('[data-testid="input-chat-message"]').setValue('Explain this')
    await wrapper.get('[data-testid="btn-chat-send"]').trigger('click')

    const choice = {
      includeReasoning: true,
      reasoningEffort: 'medium',
      modelId: 77,
      ragGroupKey: 'Contracts',
    }
    expect(wrapper.emitted('send')?.[0]?.[1]).toMatchObject(choice)
    expect((wrapper.vm as unknown as ComposerHandle).standingChoice()).toEqual(choice)
  })

  it('sends reasoning off when the chosen level is none', async () => {
    const store = useAiConfigStore()
    store.models.CHAT = [chatModel()]
    store.defaults.CHAT = 55

    const wrapper = mountInput()
    await flushPromises()
    await wrapper.get('[data-testid="input-chat-message"]').setValue('Hi')
    await wrapper.get('[data-testid="btn-model-toggle"]').trigger('click')
    await wrapper.get('[data-testid="btn-reasoning-toggle"]').trigger('click')
    await wrapper.get('[data-testid="btn-reasoning-none"]').trigger('click')
    await wrapper.get('[data-testid="btn-chat-send"]').trigger('click')

    const sent = wrapper.emitted('send')?.[0] as [
      string,
      { includeReasoning?: boolean; reasoningEffort?: string },
    ]
    expect(sent[1]).toMatchObject({ includeReasoning: false, reasoningEffort: 'none' })
  })

  it('keeps the level control hidden when the model has no levels', async () => {
    const store = useAiConfigStore()
    store.models.CHAT = [
      chatModel({
        id: 7,
        features: ['reasoning'],
        reasoningLevels: undefined,
        reasoningEffortDefault: undefined,
      }),
    ]
    store.defaults.CHAT = 7

    const wrapper = mountInput()
    await flushPromises()
    await wrapper.get('[data-testid="btn-model-toggle"]').trigger('click')

    expect(wrapper.find('[data-testid="dropdown-reasoning-panel"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="reasoning-level-current"]').exists()).toBe(false)
  })

  it('gives a model picked while New chat opens to the new chat, not to the one before', async () => {
    const store = useAiConfigStore()
    store.models.CHAT = [chatModel(), chatModel({ id: 77, name: 'GPT-5.4 pro' })]
    store.defaults.CHAT = 55
    useChatsStore().activeChatId = 10
    const wrapper = mountInput()
    await wrapper.setProps({ chatHandover: true })

    await wrapper.get('[data-testid="btn-model-toggle"]').trigger('click')
    await wrapper.get('[data-testid="btn-model-77"]').trigger('click')
    // The new chat could not be made: the chat before comes back as it was.
    await wrapper.setProps({ chatHandover: false })

    expect((wrapper.vm as unknown as ComposerHandle).standingChoice().modelId).toBeUndefined()
  })
})
