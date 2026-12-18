import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ChatMessage from '@/components/ChatMessage.vue'
import { useChatsStore } from '@/stores/chats'
import { useProjectChatsStore } from '@/stores/projectChats'
import type { ProjectChatItem } from '@/services/api/projectsApi'

/**
 * A feedback example ("Not correct") is stored with the person's own
 * memories. A project keeps to itself, so an answer in a project chat does
 * not offer it; the server refuses it as well.
 */

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn(), resolve: () => ({ href: '#' }) }),
}))

vi.mock('@/services/api/httpClient', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/httpClient')>()),
  getConfigSync: () => ({ features: { memoryService: true } }),
}))

const PROJECT_CHAT_ID = 12
const PLAIN_CHAT_ID = 11

function offersFalsePositive(activeChatId: number): boolean {
  useProjectChatsStore().set('project-1', [{ id: PROJECT_CHAT_ID } as ProjectChatItem])
  useChatsStore().activeChatId = activeChatId
  const wrapper = mount(ChatMessage, {
    global: {
      mocks: { $t: (key: string) => key },
      stubs: {
        RouterLink: true,
        Icon: true,
        MessagePart: true,
        MessageMemories: true,
        MessageFeedbacks: true,
        ServiceIcon: true,
        ModelCostBadge: true,
        ToolBadge: true,
        TaskPlanBubble: true,
        MediaJobStatus: true,
        ExternalLinkWarning: true,
        ResearchReplyActions: true,
        MessageFeedbackActions: {
          props: ['showFalsePositive'],
          template: '<div data-testid="more" :data-false-positive="String(showFalsePositive)" />',
        },
      },
    },
    props: {
      role: 'assistant',
      parts: [{ type: 'text', content: 'The worktop is oak.' }],
      timestamp: new Date(),
      backendMessageId: 4711,
    },
  })
  return wrapper.find('[data-testid="more"]').attributes('data-false-positive') === 'true'
}

describe('ChatMessage feedback in a project chat', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  it('offers "Not correct" in a plain chat', () => {
    expect(offersFalsePositive(PLAIN_CHAT_ID)).toBe(true)
  })

  it('does not offer "Not correct" in a project chat', () => {
    expect(offersFalsePositive(PROJECT_CHAT_ID)).toBe(false)
  })
})
