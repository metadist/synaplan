import { describe, it, expect, vi, beforeEach } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const appBaseUrl = vi.hoisted(() => ({ value: 'https://web.synaplan.com' }))
const getShareInfo = vi.hoisted(() => vi.fn())
const shareChat = vi.hoisted(() => vi.fn())
const showError = vi.hoisted(() => vi.fn())

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({
    get appBaseUrl() {
      return appBaseUrl.value
    },
  }),
}))

vi.mock('@/stores/chats', () => ({
  useChatsStore: () => ({
    getShareInfo,
    shareChat,
  }),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({
    success: vi.fn(),
    error: showError,
  }),
}))

vi.mock('@/composables/useEscapeKey', () => ({
  useEscapeKey: vi.fn(),
}))

import ChatShareModal from '@/components/ChatShareModal.vue'
import { ApiError } from '@/services/api/httpClient'

async function mountOpenModal() {
  const wrapper = mount(ChatShareModal, {
    props: {
      isOpen: false,
      chatId: 42,
      chatTitle: 'Weekly recap',
    },
    global: {
      mocks: {
        $t: (key: string) => key,
      },
      stubs: {
        Teleport: true,
        Transition: false,
      },
    },
  })
  // Share info loads when the modal opens, same as the in-app usage.
  await wrapper.setProps({ isOpen: true })
  await flushPromises()
  return wrapper
}

describe('ChatShareModal share URL', () => {
  beforeEach(() => {
    appBaseUrl.value = 'https://web.synaplan.com'
    getShareInfo.mockReset()
    getShareInfo.mockResolvedValue({
      isShared: true,
      shareToken: 'share_tok_1',
      shareUrl: 'https://web.synaplan.com/shared/share_tok_1',
    })
  })

  it('shows a platform HTTPS link, not the current page origin', async () => {
    const wrapper = await mountOpenModal()

    const link = wrapper.find('[data-testid="share-link-input"]')
    expect(link.exists()).toBe(true)
    expect(link.text()).toBe('https://web.synaplan.com/shared/share_tok_1')
    expect(link.text()).not.toContain(window.location.origin)
    expect(link.text()).not.toContain('capacitor://')

    wrapper.unmount()
  })

  it('follows a staging platform origin from appBaseUrl', async () => {
    appBaseUrl.value = 'https://staging.synaplan.com'
    const wrapper = await mountOpenModal()

    expect(wrapper.find('[data-testid="share-link-input"]').text()).toBe(
      'https://staging.synaplan.com/shared/share_tok_1'
    )
    expect(wrapper.find('[data-testid="share-link-input"]').text()).not.toContain(
      window.location.origin
    )

    wrapper.unmount()
  })

  it('loads the platform link when the modal is already open on mount', async () => {
    const wrapper = mount(ChatShareModal, {
      props: {
        isOpen: true,
        chatId: 42,
        chatTitle: 'Weekly recap',
      },
      global: {
        mocks: {
          $t: (key: string) => key,
        },
        stubs: {
          Teleport: true,
          Transition: false,
        },
      },
    })
    await flushPromises()

    expect(wrapper.find('[data-testid="share-link-input"]').text()).toBe(
      'https://web.synaplan.com/shared/share_tok_1'
    )

    wrapper.unmount()
  })
})

describe('ChatShareModal after a moderation removal', () => {
  beforeEach(() => {
    getShareInfo.mockReset()
    getShareInfo.mockResolvedValue({
      isShared: false,
      shareToken: null,
      shareUrl: null,
      shareBlocked: false,
    })
    shareChat.mockReset()
    showError.mockReset()
  })

  it('explains why the chat cannot be made public again', async () => {
    shareChat.mockRejectedValue(new ApiError(403, 'Removed from sharing.', 'content_blocked'))
    const wrapper = await mountOpenModal()

    await wrapper.get('[data-testid="btn-chat-share-make-public"]').trigger('click')
    await flushPromises()

    expect(showError).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="notice-content-blocked"]').exists()).toBe(true)
    expect(
      wrapper.get('[data-testid="btn-chat-share-make-public"]').attributes('disabled')
    ).toBeDefined()

    wrapper.unmount()
  })

  it('shows the removal as soon as it opens, before anyone tries', async () => {
    getShareInfo.mockResolvedValue({
      isShared: false,
      shareToken: null,
      shareUrl: null,
      shareBlocked: true,
    })
    const wrapper = await mountOpenModal()

    expect(wrapper.find('[data-testid="notice-content-blocked"]').exists()).toBe(true)
    expect(
      wrapper.get('[data-testid="btn-chat-share-make-public"]').attributes('disabled')
    ).toBeDefined()
    expect(wrapper.text()).not.toContain('Why share your chat?')
    expect(shareChat).not.toHaveBeenCalled()

    wrapper.unmount()
  })

  it('keeps the generic error for other failures', async () => {
    shareChat.mockRejectedValue(new ApiError(500, 'Server error'))
    const wrapper = await mountOpenModal()

    await wrapper.get('[data-testid="btn-chat-share-make-public"]').trigger('click')
    await flushPromises()

    expect(showError).toHaveBeenCalled()
    expect(wrapper.find('[data-testid="notice-content-blocked"]').exists()).toBe(false)

    wrapper.unmount()
  })
})
