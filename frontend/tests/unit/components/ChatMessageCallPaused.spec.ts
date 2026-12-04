import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ChatMessage from '@/components/ChatMessage.vue'
import type { Part } from '@/stores/history'

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn(), resolve: () => ({ href: '#' }) }),
}))

const text: Part[] = [{ type: 'text', content: 'Make a short clip of the harbour.' }]

function mountChatMessage(props: Record<string, unknown>) {
  return mount(ChatMessage, {
    props: {
      role: 'user',
      parts: text,
      timestamp: new Date('2026-12-04T10:00:00Z'),
      backendMessageId: 71,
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

describe('ChatMessage while a live call runs', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  it('offers Edit on a sent message outside a call and not during one', () => {
    const outside = mountChatMessage({ canRewrite: true })
    expect(outside.find('[data-testid="btn-message-edit"]').exists()).toBe(true)

    const inCall = mountChatMessage({ canRewrite: false, callPaused: true })
    expect(inCall.find('[data-testid="btn-message-edit"]').exists()).toBe(false)
  })

  it('keeps the media job controls during a call and takes them from a reader', () => {
    const job = { role: 'assistant', mediaJob: { id: 5, state: 'running', kind: 'video' } }

    const inCall = mountChatMessage({ ...job, canRewrite: false, callPaused: true })
    expect(inCall.findComponent({ name: 'MediaJobStatus' }).props('readonly')).toBe(false)

    const reader = mountChatMessage({ ...job, canRewrite: false })
    expect(reader.findComponent({ name: 'MediaJobStatus' }).props('readonly')).toBe(true)
  })
})
