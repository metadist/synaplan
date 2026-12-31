import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'

const runtimeConfig = vi.hoisted(() => ({ chatActions: { share: true } }))

vi.mock('@/services/api/httpClient', () => ({
  httpClient: vi.fn(),
  getApiBaseUrl: () => '',
  getConfigSync: () => ({ ...runtimeConfig, features: { iamSharing: true } }),
}))

import ChatBrowser from '@/components/ChatBrowser.vue'
import { useDialog } from '@/composables/useDialog'
import en from '@/i18n/locales/en/chat.json'
import { useChatsStore } from '@/stores/chats'
import { useIncomingStore } from '@/stores/incoming'

async function mountBrowser() {
  const chats = useChatsStore()
  vi.spyOn(chats, 'loadChats').mockResolvedValue(undefined)
  vi.spyOn(useIncomingStore(), 'load').mockResolvedValue(undefined)
  chats.chats = [
    { id: 1, title: 'Invoice', createdAt: '2026-01-01', updatedAt: '2026-01-01' },
    { id: 2, title: 'Contract', createdAt: '2026-02-01', updatedAt: '2026-02-01' },
  ]
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/', component: { template: '<div />' } }],
  })
  const wrapper = mount(ChatBrowser, {
    global: { plugins: [router], stubs: { Icon: true, ChatShareModal: true, ShareDialog: true } },
  })
  await flushPromises()
  return wrapper
}

describe('ChatBrowser', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    runtimeConfig.chatActions.share = true
  })

  it.each([true, false])('offers Share on a chat: %s', async (share) => {
    runtimeConfig.chatActions.share = share
    const wrapper = await mountBrowser()

    expect(wrapper.find('[data-testid="btn-chat-delete"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="btn-chat-share"]').exists()).toBe(share)
  })

  it('keeps the button on a chat with a public link, so that the link can be taken back', async () => {
    runtimeConfig.chatActions.share = false
    const wrapper = await mountBrowser()
    useChatsStore().chats[0].isShared = true
    await flushPromises()

    await wrapper.get('[data-testid="btn-chat-share"]').trigger('click')

    expect(wrapper.findAll('[data-testid="btn-chat-share"]')).toHaveLength(1)
    expect(wrapper.getComponent({ name: 'ChatShareModal' }).props()).toMatchObject({
      isOpen: true,
      chatId: 1,
    })
  })

  it('sorts the chats by their last message, both ways', async () => {
    const wrapper = await mountBrowser()
    const order = () => wrapper.text().indexOf('Contract') - wrapper.text().indexOf('Invoice')

    expect(order()).toBeLessThan(0)
    await wrapper.get('[data-testid="select-sort"]').setValue('oldest')
    expect(order()).toBeGreaterThan(0)
  })

  it('says that the uploads of a visitor go with the chat, and only then', async () => {
    const wrapper = await mountBrowser()
    useChatsStore().chats[1].widgetSession = {
      widgetId: 'wdg_1',
      widgetName: 'Shop',
      sessionId: 'sess_1',
      messageCount: 2,
      lastMessage: null,
      created: 0,
      expires: 0,
    }
    await flushPromises()
    const { dialog } = useDialog()
    const asked = async (click: () => Promise<void>) => {
      await click()
      const { message } = dialog.value
      ;(dialog.value.resolve as (value: boolean) => void)(false)
      await flushPromises()
      return message
    }

    // The newest chat, the visitor's, is on top.
    const [visitor, own] = wrapper.findAll('[data-testid="btn-chat-delete"]')
    expect(await asked(() => visitor.trigger('click'))).toBe(en.chat.deleteVisitorConfirm)
    expect(await asked(() => own.trigger('click'))).toBe(en.chat.deleteConfirm)

    await wrapper.findAll('[data-testid="checkbox-chat-select"]')[1].setValue(true)
    const bulk = () => wrapper.get('[data-testid="btn-bulk-delete"]').trigger('click')
    expect(await asked(bulk)).not.toContain(en.chat.browser.deleteMultipleVisitorFiles)
    await wrapper.findAll('[data-testid="checkbox-chat-select"]')[0].setValue(true)
    expect(await asked(bulk)).toContain(en.chat.browser.deleteMultipleVisitorFiles)
  })
})
