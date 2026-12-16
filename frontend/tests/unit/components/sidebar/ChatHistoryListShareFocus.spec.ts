import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import ChatHistoryList from '@/components/sidebar/ChatHistoryList.vue'
import type { HistoryChat } from '@/composables/useChatHistory'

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
  canShareChats: () => true,
  canExportChats: () => false,
}))

vi.mock('@/stores/chats', () => ({
  useChatsStore: () => ({
    updateChatTags: vi.fn(),
    pinPendingChatIds: new Set<number>(),
  }),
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

describe('ChatHistoryList share', () => {
  it('puts focus on the row button before the share dialog opens', async () => {
    document.body.innerHTML = '<div id="app"></div>'
    const wrapper = mount(ChatHistoryList, {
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
        stubs: { Icon: true, EllipsisHorizontalIcon: true },
      },
    })
    const rowButton = wrapper.get('[data-testid="btn-chat-v2-row-menu"]')
    await rowButton.trigger('click')
    const share = document.querySelector<HTMLElement>('[data-testid="btn-chat-v2-share"]')!
    share.focus()

    share.click()

    // The menu item unmounts with the menu; the dialog can only give focus
    // back to an element that is still on the page.
    expect(document.activeElement).toBe(rowButton.element)
    expect(wrapper.emitted('share')).toEqual([[7]])
    wrapper.unmount()
  })
})
