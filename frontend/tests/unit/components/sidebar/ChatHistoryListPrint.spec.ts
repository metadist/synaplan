import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import ChatHistoryList from '@/components/sidebar/ChatHistoryList.vue'
import type { HistoryChat } from '@/composables/useChatHistory'

const exportAllowed = vi.hoisted(() => ({ value: true }))

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string) => key }),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ prompt: vi.fn() }),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn(), error: vi.fn() }),
}))

vi.mock('@/composables/useChatWelcome', () => ({
  canShareChats: () => false,
  canExportChats: () => exportAllowed.value,
}))

vi.mock('@/stores/chats', () => ({
  useChatsStore: () => ({ updateChatTags: vi.fn(), pinPendingChatIds: new Set<number>() }),
}))

vi.mock('@/stores/chatRuns', () => ({
  useChatRunsStore: () => ({
    working: new Set<number>(),
    needsYou: new Set<number>(),
    watchMarks: vi.fn(),
  }),
}))

vi.mock('@/services/api/nativeHaptics', () => ({
  triggerHapticImpact: vi.fn(),
}))

const chat = { id: 7, title: 'Rent letter', tags: [], incoming: false } as unknown as HistoryChat

const mountList = () => {
  document.body.innerHTML = '<div id="app"></div>'
  return mount(ChatHistoryList, {
    attachTo: document.getElementById('app')!,
    props: {
      chats: [chat],
      activeChatId: null,
      titleOf: (row: HistoryChat) => row.title ?? '',
      timeOf: () => '',
      generating: () => false,
    },
    global: {
      mocks: { $t: (key: string) => key },
      stubs: { Icon: true, EllipsisHorizontalIcon: true, PrinterIcon: true },
    },
  })
}

afterEach(() => {
  exportAllowed.value = true
})

describe('ChatHistoryList print', () => {
  it('asks to print the chat from its row menu', async () => {
    const wrapper = mountList()
    await wrapper.get('[data-testid="btn-chat-v2-row-menu"]').trigger('click')
    const print = document.querySelector('[data-testid="btn-chat-v2-print"]')
    expect(print?.textContent).toContain('chat.print.action')
    print?.dispatchEvent(new MouseEvent('click', { bubbles: true }))
    await flushPromises()

    expect(wrapper.emitted('print')).toEqual([[7]])
    expect(document.querySelector('[data-testid="btn-chat-v2-print"]')).toBeNull()
    wrapper.unmount()
  })

  it('offers no Print where the instance turned chat export off', async () => {
    exportAllowed.value = false
    const wrapper = mountList()
    await wrapper.get('[data-testid="btn-chat-v2-row-menu"]').trigger('click')

    expect(document.querySelector('[data-testid="btn-chat-v2-print"]')).toBeNull()
    wrapper.unmount()
  })
})
