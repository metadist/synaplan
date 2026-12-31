import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { ref } from 'vue'
import ChatProjectPicker from '@/components/projects/ChatProjectPicker.vue'
import { projectsApi, type ProjectItem } from '@/services/api/projectsApi'
import { useChatsStore } from '@/stores/chats'

vi.mock('@/composables/useMediaQuery', () => ({ useMediaQuery: () => ref(true) }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => ({ error: vi.fn() }) }))

const KITCHEN = '11111111-1111-1111-1111-111111111111'
const GARDEN = '22222222-2222-2222-2222-222222222222'
const project = (id: string, name: string) =>
  ({ id, name, pinned: false, updatedAt: '2026-12-20T08:00:00Z' }) as ProjectItem

describe('ChatProjectPicker', () => {
  const join = vi.spyOn(projectsApi, 'joinChat')

  async function mountPicker() {
    const wrapper = mount(ChatProjectPicker, {
      props: { enabled: true, locked: false },
      global: { stubs: { RouterLink: true, Teleport: true } },
      attachTo: document.body,
    })
    await flushPromises()
    return wrapper
  }

  beforeEach(() => {
    setActivePinia(createPinia())
    useChatsStore().activeChatId = 9
    join.mockReset().mockResolvedValue(undefined as never)
    vi.spyOn(projectsApi, 'list').mockResolvedValue({
      projects: [project(KITCHEN, 'Kitchen'), project(GARDEN, 'Garden')],
      board: true,
    } as never)
    vi.spyOn(projectsApi, 'listChats').mockImplementation(
      async (id) => (id === KITCHEN ? [{ id: 9, title: 'Taps' }] : []) as never
    )
  })

  it('moves the chat on screen into the project that is picked', async () => {
    const wrapper = await mountPicker()
    expect(wrapper.get('[data-testid="btn-chat-project"]').text()).toBe('Kitchen')
    await wrapper.get('[data-testid="btn-chat-project"]').trigger('click')
    await wrapper.get(`[data-testid="btn-chat-project-${GARDEN}"]`).trigger('click')
    expect(join).toHaveBeenCalledExactlyOnceWith(GARDEN, 9)
  })

  it('names whose project it is where it is not the own one', async () => {
    vi.spyOn(projectsApi, 'list').mockResolvedValue({
      projects: [
        project(KITCHEN, 'Kitchen'),
        { ...project(GARDEN, 'Kitchen'), role: 'member', owner: { id: 7, name: 'Ana' } },
      ],
    } as never)
    const wrapper = await mountPicker()
    await wrapper.get('[data-testid="btn-chat-project"]').trigger('click')
    expect(wrapper.get(`[data-testid="btn-chat-project-${KITCHEN}"]`).text()).toBe('Kitchen')
    expect(wrapper.get(`[data-testid="btn-chat-project-${GARDEN}"]`).text()).toContain('from Ana')
  })

  it('takes no pick while New Chat replaces the chat on screen', async () => {
    const wrapper = await mountPicker()
    const chip = wrapper.get('[data-testid="btn-chat-project"]')
    await chip.trigger('click')

    await wrapper.setProps({ locked: true })
    expect(chip.attributes('disabled')).toBeDefined()
    // A list that was open before is closed by the pick, and nothing moves.
    await wrapper.get(`[data-testid="btn-chat-project-${GARDEN}"]`).trigger('click')
    expect(wrapper.find('[data-testid="menu-chat-project"]').exists()).toBe(false)
    expect(join).not.toHaveBeenCalled()

    await wrapper.setProps({ locked: false })
    expect(chip.attributes('disabled')).toBeUndefined()
  })
})
