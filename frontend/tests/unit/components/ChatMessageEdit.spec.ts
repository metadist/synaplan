import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ChatMessage from '@/components/ChatMessage.vue'
import type { Part } from '@/stores/history'

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn(), resolve: () => ({ href: '#' }) }),
}))

const SENT = 'Which train goes to Bremen?'
const EDIT = '[data-testid="btn-message-edit"]'
const FIELD = '[data-testid="input-message-edit"]'
const SAVE = '[data-testid="btn-message-edit-save"]'
const CANCEL = '[data-testid="btn-message-edit-cancel"]'

function mountSent() {
  const parts: Part[] = [{ type: 'text', content: SENT }]
  return mount(ChatMessage, {
    attachTo: document.body,
    props: {
      role: 'user',
      parts,
      timestamp: new Date('2026-12-22T10:00:00Z'),
      backendMessageId: 71,
      canRewrite: true,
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

describe('ChatMessage: editing a sent message', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  it('puts the cursor after the text, so the person can type at once', async () => {
    const wrapper = mountSent()
    await wrapper.get(EDIT).trigger('click')

    const field = wrapper.get<HTMLTextAreaElement>(FIELD).element
    expect(field.value).toBe(SENT)
    expect(document.activeElement).toBe(field)
    expect([field.selectionStart, field.selectionEnd]).toEqual([SENT.length, SENT.length])
  })

  it('hands the new text up once, and nothing for an empty one', async () => {
    const wrapper = mountSent()
    await wrapper.get(EDIT).trigger('click')

    await wrapper.get(FIELD).setValue('   ')
    await wrapper.get(SAVE).trigger('click')
    expect(wrapper.emitted('editMessage')).toBeUndefined()
    expect(wrapper.find(FIELD).exists()).toBe(true)

    await wrapper.get(FIELD).setValue(' Which bus goes to Bremen? ')
    await wrapper.get(SAVE).trigger('click')
    expect(wrapper.emitted('editMessage')).toEqual([['Which bus goes to Bremen?']])
    expect(wrapper.find(FIELD).exists()).toBe(false)
  })

  it('forgets a draft that was cancelled', async () => {
    const wrapper = mountSent()
    await wrapper.get(EDIT).trigger('click')
    await wrapper.get(FIELD).setValue('Something else')
    await wrapper.get(CANCEL).trigger('click')
    await wrapper.get(EDIT).trigger('click')

    expect(wrapper.get<HTMLTextAreaElement>(FIELD).element.value).toBe(SENT)
  })
})
