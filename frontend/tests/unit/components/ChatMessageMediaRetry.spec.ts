import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ChatMessage from '@/components/ChatMessage.vue'
import { useAiConfigStore } from '@/stores/aiConfig'
import type { Part } from '@/stores/history'
import type { AIModel } from '@/types/ai-models'

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn(), resolve: () => ({ href: '#' }) }),
}))

const reply: Part[] = [{ type: 'text', content: '' }]

const model = (id: number, service: string, name: string, tag: string): AIModel =>
  ({ id, service, name, tag, quality: 1, rating: 1, description: null }) as unknown as AIModel

function mountFailedTurn(props: Record<string, unknown>) {
  return mount(ChatMessage, {
    props: {
      role: 'assistant',
      parts: reply,
      timestamp: new Date('2026-12-17T10:00:00Z'),
      backendMessageId: 88,
      canRewrite: true,
      canRetryModel: true,
      errorReason: 'no_media',
      errorMessage: 'Google did not create an image and replied with text instead.',
      ...props,
    },
    global: {
      mocks: { $t: (key: string) => key },
      stubs: {
        RouterLink: true,
        Icon: true,
        FileOfficeActions: true,
        MessagePart: true,
        MessageMemories: true,
        MessageFeedbacks: true,
        ServiceIcon: true,
        ModelCostBadge: true,
        ToolBadge: true,
        TaskPlanBubble: true,
        MediaJobStatus: true,
        ExternalLinkWarning: true,
      },
    },
  })
}

const optionLabels = (wrapper: ReturnType<typeof mountFailedTurn>) =>
  wrapper
    .get('[data-testid="chat-error-model-select"]')
    .findAll('option')
    .map((option) => option.text())

describe('ChatMessage retry after a failed media turn', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    useAiConfigStore().models = {
      CHAT: [model(1, 'Hetzner', 'Bienenelfe 1', 'chat'), model(2, 'Anthropic', 'Claude', 'chat')],
      TEXT2PIC: [
        model(10, 'Google', 'gemini-3.1-flash-image', 'text2pic'),
        model(11, 'OpenAI', 'gpt-image-2', 'text2pic'),
        model(12, 'xAI', 'grok-image', 'text2pic'),
      ],
    }
  })

  it('offers image models, never the failed one and never a chat model', () => {
    const wrapper = mountFailedTurn({
      topic: 'ERROR',
      originalTopic: 'mediamaker',
      originalMediaType: 'image',
      aiModels: { chat: { provider: 'google', model: 'gemini-3.1-flash-image', model_id: 10 } },
    })

    expect(optionLabels(wrapper)).toEqual(['gpt-image-2', 'grok-image'])
    expect(wrapper.get('[data-testid="chat-error-title"]').text()).not.toBe('')
  })

  it('keeps chat models for a failed chat turn', () => {
    const wrapper = mountFailedTurn({
      topic: 'ERROR',
      originalTopic: 'general',
      errorReason: 'timeout',
      aiModels: { chat: { provider: 'anthropic', model: 'Claude', model_id: 2 } },
    })

    expect(wrapper.find('[data-testid="chat-error-model-select"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="btn-chat-error-retry"]').text()).toContain('Bienenelfe 1')
  })

  it('keeps chat models and the plain title for a voice reply read aloud', () => {
    useAiConfigStore().models = {
      ...useAiConfigStore().models,
      TEXT2SOUND: [model(20, 'OpenAI', 'tts-1', 'text2sound')],
    }
    const wrapper = mountFailedTurn({
      parts: [
        { type: 'text', content: '' },
        { type: 'audio', url: '/api/v1/files/1/download' },
      ],
      topic: 'general',
      errorReason: 'timeout',
      aiModels: {
        chat: { provider: 'anthropic', model: 'Claude', model_id: 2 },
        audio: { provider: 'openai', model: 'tts-1', model_id: 20 },
      },
    })

    expect(wrapper.get('[data-testid="btn-chat-error-retry"]').text()).toContain('Bienenelfe 1')
    expect(wrapper.get('[data-testid="chat-error-title"]').text()).not.toMatch(/audio/i)
  })
})
