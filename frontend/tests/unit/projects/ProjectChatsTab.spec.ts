import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ProjectChatsTab from '@/components/projects/ProjectChatsTab.vue'
import { useProjectChatsStore } from '@/stores/projectChats'
import { englishI18n } from './fixtures'

const openChatShare = vi.fn()
let shareOn = true

vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('@/composables/useChatHistory', () => ({
  openChatShare: (...args: unknown[]) => openChatShare(...args),
}))
vi.mock('@/composables/useChatWelcome', () => ({ canShareChats: () => shareOn }))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm: vi.fn() }) }))
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ error: vi.fn(), success: vi.fn() }),
}))

const PROJECT = '11111111-1111-1111-1111-111111111111'

function mountTab(title = 'Keys and costs') {
  const store = useProjectChatsStore()
  vi.spyOn(store, 'refresh').mockResolvedValue(undefined as never)
  vi.spyOn(store, 'chatsOf').mockReturnValue([
    { id: 42, title, updatedAt: '2026-12-16T08:46:00Z' },
  ] as never)
  return mount(ProjectChatsTab, {
    props: { projectId: PROJECT },
    global: { plugins: [englishI18n()] },
  })
}

describe('ProjectChatsTab', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    openChatShare.mockReset()
    shareOn = true
  })

  it('shares a project chat from its row, as the sidebar would', async () => {
    const wrapper = mountTab()
    await flushPromises()
    const share = wrapper.find('[data-testid="btn-project-chat-share"]')
    expect(share.attributes('aria-label')).toBe('Share')
    await share.trigger('click')
    expect(openChatShare).toHaveBeenCalledWith(42, 'Keys and costs')
  })

  it('names a chat without a title of its own in the language of the page', async () => {
    const wrapper = mountTab('New Chat')
    await flushPromises()
    expect(wrapper.find('[data-testid="btn-project-chat-open"]').text()).toContain('New chat')
    await wrapper.find('[data-testid="btn-project-chat-share"]').trigger('click')
    expect(openChatShare).toHaveBeenCalledWith(42, 'New chat')
  })

  it('offers no sharing where the instance turned it off', async () => {
    shareOn = false
    const wrapper = mountTab()
    await flushPromises()
    expect(wrapper.find('[data-testid="btn-project-chat-share"]').exists()).toBe(false)
  })
})
