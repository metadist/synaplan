import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ChatMessage from '@/components/ChatMessage.vue'
import MessageLimitBanner from '@/components/chat/MessageLimitBanner.vue'
import type { Part } from '@/stores/history'

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn(), resolve: () => ({ href: '#' }) }),
}))

const SENT = 'Which train goes to Bremen?'
const EDIT = '[data-testid="btn-message-edit"]'
const FIELD = '[data-testid="input-message-edit"]'
const SAVE = '[data-testid="btn-message-edit-save"]'
const CANCEL = '[data-testid="btn-message-edit-cancel"]'

function mountSent(props: { status?: 'rate_limited'; canRewrite?: boolean } = {}) {
  const parts: Part[] = [{ type: 'text', content: SENT }]
  return mount(ChatMessage, {
    attachTo: document.body,
    props: {
      role: 'user',
      parts,
      timestamp: new Date('2026-12-22T10:00:00Z'),
      backendMessageId: 71,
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

  it('leaves a pasted /search out, also when a phone keyboard inserts it', async () => {
    const wrapper = mountSent()
    await wrapper.get(EDIT).trigger('click')
    const field = wrapper.get<HTMLTextAreaElement>(FIELD)

    field.element.setSelectionRange(0, SENT.length)
    await field.trigger('paste', { clipboardData: { getData: () => '/search our prices' } })
    expect(field.element.value).toBe('our prices')
    field.element.setSelectionRange(0, 0)
    await field.trigger('beforeinput', { data: '/SEARCH of the mail: ' })
    expect(field.element.value).toBe('of the mail: our prices')

    await wrapper.get(SAVE).trigger('click')
    expect(wrapper.emitted('editMessage')).toEqual([['of the mail: our prices']])
  })

  it('puts the cursor behind what went in, and stops nothing it cannot stop', async () => {
    const wrapper = mountSent()
    await wrapper.get(EDIT).trigger('click')
    const field = wrapper.get<HTMLTextAreaElement>(FIELD).element
    field.setSelectionRange(0, 0)
    // happy-dom works out the place of the cursor wrongly here: what counts is the request.
    const put = vi.spyOn(field, 'setRangeText')

    field.dispatchEvent(new InputEvent('beforeinput', { data: '/search our prices ' }))
    expect(field.value).toBe(SENT)
    field.dispatchEvent(
      new InputEvent('beforeinput', { data: '/search our prices ', cancelable: true })
    )
    expect(field.value).toBe(`our prices ${SENT}`)
    expect(put).toHaveBeenCalledExactlyOnceWith('our prices ', 0, 0, 'end')
  })

  it('leaves /search in the middle of a message to the browser, as the word it is', async () => {
    const wrapper = mountSent()
    await wrapper.get(EDIT).trigger('click')
    const field = wrapper.get<HTMLTextAreaElement>(FIELD).element
    const paste = () => {
      const event = new Event('paste', { bubbles: true, cancelable: true })
      return field.dispatchEvent(
        Object.assign(event, { clipboardData: { getData: () => '/search our prices' } })
      )
    }

    expect(paste()).toBe(true)
    field.setSelectionRange(6, 11)
    expect(paste()).toBe(true)
    field.setSelectionRange(0, 5)
    expect(paste()).toBe(false)
  })

  it('leaves any other paste and every typed key to the browser', async () => {
    const wrapper = mountSent()
    await wrapper.get(EDIT).trigger('click')
    const field = wrapper.get(FIELD).element
    const stopped = (event: Event) => !field.dispatchEvent(event)
    const paste = (text: string) =>
      Object.assign(new Event('paste', { bubbles: true, cancelable: true }), {
        clipboardData: { getData: () => text },
      })
    const typed = (data: string) =>
      new InputEvent('beforeinput', { data, bubbles: true, cancelable: true })

    expect(stopped(paste('our prices'))).toBe(false)
    for (const key of '/search our') expect(stopped(typed(key))).toBe(false)
  })

  it('forgets a draft that was cancelled', async () => {
    const wrapper = mountSent()
    await wrapper.get(EDIT).trigger('click')
    await wrapper.get(FIELD).setValue('Something else')
    await wrapper.get(CANCEL).trigger('click')
    await wrapper.get(EDIT).trigger('click')

    expect(wrapper.get<HTMLTextAreaElement>(FIELD).element.value).toBe(SENT)
  })

  it('asks for the retry of a question a limit held back, and offers none in a read-only chat', async () => {
    const wrapper = mountSent({ status: 'rate_limited' })
    const banner = wrapper.getComponent(MessageLimitBanner)
    await banner.get('.btn-secondary').trigger('click')
    expect(wrapper.emitted('retry')).toHaveLength(1)

    const readOnly = mountSent({ status: 'rate_limited', canRewrite: false })
    expect(readOnly.getComponent(MessageLimitBanner).find('.btn-secondary').exists()).toBe(false)
  })
})
