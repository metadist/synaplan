import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ChatMessage from '@/components/ChatMessage.vue'
import type { Part } from '@/stores/history'

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn(), resolve: () => ({ href: '#' }) }),
}))

const text: Part[] = [{ type: 'text', content: 'The printing press spread through Europe and' }]

const NOTICE = '[data-testid="section-answer-cut-off"]'
const BUTTON = '[data-testid="btn-continue-response"]'

function mountAnswer(props: Record<string, unknown>) {
  return mount(ChatMessage, {
    props: {
      role: 'assistant',
      parts: text,
      timestamp: new Date('2026-12-22T10:00:00Z'),
      backendMessageId: 71,
      truncated: true,
      canRewrite: true,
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

describe('ChatMessage under a cut-off answer', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  it('says the answer was cut off and hands Continue up', async () => {
    const wrapper = mountAnswer({})

    expect(wrapper.get(NOTICE).text()).toContain('message.truncated')
    await wrapper.get(BUTTON).trigger('click')

    expect(wrapper.emitted('continue')).toHaveLength(1)
  })

  it('keeps the notice and drops the button for an answer without a stored row', () => {
    const incognito = mountAnswer({ backendMessageId: undefined })

    expect(incognito.find(NOTICE).exists()).toBe(true)
    expect(incognito.find(BUTTON).exists()).toBe(false)
  })

  it('shows nothing while the answer streams, to a reader, or when it ended itself', () => {
    expect(mountAnswer({ isStreaming: true }).find(NOTICE).exists()).toBe(false)
    expect(mountAnswer({ canRewrite: false }).find(NOTICE).exists()).toBe(false)
    expect(mountAnswer({ truncated: false }).find(NOTICE).exists()).toBe(false)
  })
})
