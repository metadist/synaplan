import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ProjectChatSwitcher from '@/components/projects/ProjectChatSwitcher.vue'
import { useProjectChatsStore } from '@/stores/projectChats'
import { englishI18n } from './fixtures'

const PROJECT = '11111111-1111-1111-1111-111111111111'

function mountSwitcher(activeId: number | null) {
  const store = useProjectChatsStore()
  const refresh = vi.spyOn(store, 'refresh').mockResolvedValue(undefined as never)
  store.set(PROJECT, [
    { id: 4, title: 'Keys and costs', updatedAt: '2026-12-16T08:46:00Z' },
    { id: 9, title: 'New Chat', updatedAt: '2026-12-18T08:46:00Z' },
  ] as never)
  const app = document.createElement('div')
  app.id = 'app'
  document.body.appendChild(app)
  const wrapper = mount(ProjectChatSwitcher, {
    props: { projectId: PROJECT, activeId },
    global: { plugins: [englishI18n()] },
    attachTo: app,
  })
  return { wrapper, refresh }
}

async function openMenu(wrapper: ReturnType<typeof mountSwitcher>['wrapper']): Promise<void> {
  await wrapper.get('[data-testid="btn-project-chat-switch"]').trigger('click')
  await wrapper.vm.$nextTick()
}

function entry(testid: string): HTMLElement {
  const found = document.querySelector<HTMLElement>(`[data-testid="${testid}"]`)
  if (!found) throw new Error(`no ${testid}`)
  return found
}

describe('ProjectChatSwitcher', () => {
  beforeEach(() => {
    document.body.innerHTML = ''
    setActivePinia(createPinia())
  })

  it('names the chat on screen, and names it in full on hover', () => {
    const { wrapper } = mountSwitcher(4)
    const title = wrapper.get('[data-testid="text-project-chat-title"]')
    expect(title.text()).toBe('Keys and costs')
    expect(title.attributes('title')).toBe('Keys and costs')
  })

  it('names a chat without a title as the chat history does', () => {
    const { wrapper } = mountSwitcher(9)
    expect(wrapper.get('[data-testid="text-project-chat-title"]').text()).toBe('New chat')
  })

  it('lists the chats of the project, marks the one on screen and reads the titles again', async () => {
    const { wrapper, refresh } = mountSwitcher(4)
    await openMenu(wrapper)
    expect(refresh).toHaveBeenCalledWith(PROJECT)
    expect(entry('btn-project-chat-pick-4').getAttribute('aria-checked')).toBe('true')
    expect(entry('btn-project-chat-pick-9').getAttribute('aria-checked')).toBe('false')
    expect(entry('btn-project-chat-pick-9').textContent).toContain('New chat')
  })

  it('opens another chat when it is picked, and nothing for the one on screen', async () => {
    const { wrapper } = mountSwitcher(4)
    await openMenu(wrapper)
    entry('btn-project-chat-pick-4').click()
    expect(wrapper.emitted('pick')).toBeUndefined()
    await openMenu(wrapper)
    entry('btn-project-chat-pick-9').click()
    expect(wrapper.emitted('pick')).toEqual([[9]])
  })

  it('asks for a new chat', async () => {
    const { wrapper } = mountSwitcher(4)
    await openMenu(wrapper)
    entry('btn-project-chat-new').click()
    expect(wrapper.emitted('new')).toHaveLength(1)
  })
})
