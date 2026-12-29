import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import ChatFilePreview from '@/components/chat/ChatFilePreview.vue'
import { i18n } from '@/i18n'
import { useChatsStore } from '@/stores/chats'
import { useSharedChatStore } from '@/stores/sharedChat'

vi.mock('@/services/filesService', () => ({
  exportUrl: vi.fn(() => ''),
  getFileContent: vi.fn(async () => ({ extracted_text: 'Counter 60 cm.' })),
}))

async function library(canReattach: boolean): Promise<boolean> {
  const wrapper = mount(ChatFilePreview, {
    props: { open: true, file: { id: 3, filename: 'plan.txt' }, canReattach },
    global: { plugins: [i18n], stubs: { teleport: true, RouterLink: true } },
  })
  await flushPromises()
  const shown = wrapper.find('[data-testid="btn-chat-file-library"]').exists()
  wrapper.unmount()
  return shown
}

describe('ChatFilePreview', () => {
  beforeEach(() => setActivePinia(createPinia()))
  afterEach(() => vi.clearAllMocks())

  it('leads to the library from the own chat', async () => {
    expect(await library(true)).toBe(true)
    expect(await library(false)).toBe(true)
  })

  it('does not lead there for the file of somebody else', async () => {
    useChatsStore().conversationAccess = 'read'
    expect(await library(false)).toBe(false)

    useChatsStore().conversationAccess = 'owner'
    useChatsStore().activeChatId = 5
    useSharedChatStore().opened(5, 'm1')
    expect(await library(false)).toBe(false)
    expect(await library(true)).toBe(true)
  })
})
