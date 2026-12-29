import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { projectChatToOpen, useProjectChatBoot } from '@/composables/useProjectChatBoot'
import { createChatHistoryLoads } from '@/composables/useChatHistoryLoads'
import { useAiConfigStore } from '@/stores/aiConfig'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'
import { useProjectChatsStore } from '@/stores/projectChats'
import type { ProjectChatItem } from '@/services/api/projectsApi'

vi.mock('@/composables/useChatBoot', () => ({
  subscribeChatRealtime: vi.fn(),
  loadBadgesInBackground: vi.fn(),
}))
vi.mock('@/services/api/chatApi', () => ({ prefetchSseToken: vi.fn() }))

const PROJECT = '11111111-1111-1111-1111-111111111111'

function chat(id: number, updatedAt: string): ProjectChatItem {
  return { id, title: `Chat ${id}`, updatedAt } as ProjectChatItem
}

const CHATS = [
  chat(4, '2026-12-10T08:00:00Z'),
  chat(9, '2026-12-20T08:00:00Z'),
  chat(6, '2026-12-15T08:00:00Z'),
]

describe('projectChatToOpen', () => {
  it('opens the chat the person wrote in last', () => {
    expect(projectChatToOpen(CHATS, undefined)).toBe(9)
  })

  it('opens the chat the address names when it is in the project', () => {
    expect(projectChatToOpen(CHATS, '4')).toBe(4)
  })

  it('ignores a chat of the address that is not in the project', () => {
    expect(projectChatToOpen(CHATS, '77')).toBe(9)
    expect(projectChatToOpen(CHATS, 'abc')).toBe(9)
    expect(projectChatToOpen(CHATS, ['6', '4'])).toBe(6)
  })

  it('has none to open in a project without a chat', () => {
    expect(projectChatToOpen([], '4')).toBeNull()
  })
})

describe('useProjectChatBoot', () => {
  let order: string[]

  function arrange(chats: ProjectChatItem[]) {
    order = []
    const projectChats = useProjectChatsStore()
    const chatsStore = useChatsStore()
    const history = useHistoryStore()
    const aiConfig = useAiConfigStore()
    vi.spyOn(projectChats, 'refresh').mockImplementation(async () => {
      projectChats.set(PROJECT, chats)
    })
    const create = vi
      .spyOn(projectChats, 'create')
      .mockResolvedValue(chat(31, '2026-12-21T08:00:00Z'))
    vi.spyOn(chatsStore, 'loadChats').mockResolvedValue(undefined as never)
    vi.spyOn(aiConfig, 'loadModels').mockResolvedValue(undefined as never)
    vi.spyOn(aiConfig, 'loadDefaults').mockResolvedValue(undefined as never)
    const setActive = vi.spyOn(chatsStore, 'setActiveChat').mockImplementation((id) => {
      order.push(`active:${id}`)
    })
    vi.spyOn(history, 'clear').mockImplementation(() => {
      order.push('clear')
    })
    const load = vi.spyOn(history, 'loadMessages').mockImplementation(async (id) => {
      order.push(`load:${id}`)
    })
    return { create, setActive, load, projectChats }
  }

  function boot(askedChat: unknown = undefined, isUnmounted = () => false) {
    const loads = createChatHistoryLoads()
    const markBootstrapped = vi.fn()
    const run = useProjectChatBoot({
      projectId: () => PROJECT,
      askedChat: () => askedChat,
      loads,
      markBootstrapped,
      isUnmounted,
    })
    return { run, loads, markBootstrapped }
  }

  beforeEach(() => {
    setActivePinia(createPinia())
  })

  it('opens the last chat of the project with its history, then shows the chat', async () => {
    const { create } = arrange(CHATS)
    const { run, loads, markBootstrapped } = boot()

    await run.start()

    expect(order).toEqual(['clear', 'active:9', 'load:9'])
    expect(create).not.toHaveBeenCalled()
    expect(loads.loadedChat.get()).toBe(9)
    expect(loads.bootSettled()).toBe(true)
    expect(markBootstrapped).toHaveBeenCalledOnce()
    expect(run.ready.value).toBe(true)
    expect(run.failed.value).toBe(false)
    expect(run.firstChat()).toBeNull()
  })

  it('opens the chat the address names', async () => {
    arrange(CHATS)
    const { run } = boot('6')
    await run.start()
    expect(order).toEqual(['clear', 'active:6', 'load:6'])
  })

  it('starts a chat in a project that has none', async () => {
    const { create } = arrange([])
    const { run } = boot()
    await run.start()
    expect(create).toHaveBeenCalledWith(PROJECT)
    expect(order).toEqual(['clear', 'active:31', 'load:31'])
    expect(run.ready.value).toBe(true)
    expect(run.firstChat()).toBe(31)
  })

  it('says so when the chats cannot be read, and shows no chat', async () => {
    const { projectChats, setActive } = arrange(CHATS)
    vi.spyOn(projectChats, 'refresh').mockRejectedValue(new Error('offline'))
    const { run } = boot()
    await run.start()
    expect(run.failed.value).toBe(true)
    expect(run.ready.value).toBe(false)
    expect(setActive).not.toHaveBeenCalled()
  })

  it('touches no chat once the page is gone', async () => {
    const { setActive } = arrange(CHATS)
    const { run } = boot(undefined, () => true)
    await run.start()
    expect(setActive).not.toHaveBeenCalled()
    expect(run.ready.value).toBe(false)
  })
})
