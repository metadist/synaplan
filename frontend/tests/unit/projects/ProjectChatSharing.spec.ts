import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ProjectChatShare from '@/components/projects/ProjectChatShare.vue'
import ProjectChatsTab from '@/components/projects/ProjectChatsTab.vue'
import { ApiError } from '@/services/api/httpClient'
import type { ProjectChatItem, ProjectItem } from '@/services/api/projectsApi'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore, type Message } from '@/stores/history'
import { useProjectBoardStore, useProjectBoardSwitch } from '@/stores/projectBoard'
import { useProjectChatsStore } from '@/stores/projectChats'
import { useProjectsStore } from '@/stores/projects'
import { englishI18n, projectItem } from './fixtures'

const api = vi.hoisted(() => ({ setChatShared: vi.fn(), get: vi.fn(), listChats: vi.fn() }))
const confirm = vi.hoisted(() => vi.fn())
const notify = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn(), info: vi.fn() }))

vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('@/services/api/projectsApi', () => ({ projectsApi: api }))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm }) }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => notify }))
vi.mock('@/composables/useChatHistory', () => ({ openChatShare: vi.fn() }))
vi.mock('@/composables/useChatWelcome', () => ({ canShareChats: () => false }))

const PROJECT = projectItem().id
const chat = (overrides: Partial<ProjectChatItem> = {}) =>
  ({
    id: 4,
    title: 'Paint',
    updatedAt: '2026-12-16T08:46:00Z',
    shared: false,
    owner: null,
    ...overrides,
  }) as ProjectChatItem

const BUTTON = '[data-testid="btn-project-chat-audience"]'
const TOGGLE = '[data-testid="btn-project-chat-share-toggle"]'

function setUp(chats: ProjectChatItem[], project: Partial<ProjectItem> = {}) {
  const shown = projectItem({ role: 'owner', shared: true, ...project })
  useProjectsStore().projects = [shown]
  api.get.mockResolvedValue(shown)
  api.listChats.mockResolvedValue(chats)
  useProjectChatsStore().set(PROJECT, chats)
  useChatsStore().activeChatId = 4
}
const global = { plugins: [englishI18n()], stubs: { teleport: true } }
const header = () => mount(ProjectChatShare, { props: { projectId: PROJECT, activeId: 4 }, global })

async function press(wrapper: ReturnType<typeof header>): Promise<void> {
  await wrapper.get(BUTTON).trigger('click')
  await wrapper.get(TOGGLE).trigger('click')
  await flushPromises()
}

beforeEach(() => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  confirm.mockResolvedValue(true)
  vi.spyOn(useHistoryStore(), 'loadMessages').mockResolvedValue(undefined as never)
})

describe('sharing a chat beside its title', () => {
  it.each([
    ['the chat of somebody else', { owner: { id: 2, name: 'Ben' }, shared: true }, {}],
    ['a project nobody else is in', {}, { shared: false }],
  ])('is absent for %s', (_name, overrides, project) => {
    setUp([chat(overrides as Partial<ProjectChatItem>)], project)
    expect(header().find(BUTTON).exists()).toBe(false)
  })

  it('says who sees the chat, and shares it after a yes', async () => {
    setUp([chat()])
    api.setChatShared.mockResolvedValue(chat({ shared: true }))
    const wrapper = header()
    expect(wrapper.get(BUTTON).text()).toBe('Only you')
    const before = useProjectBoardStore().revision
    await press(wrapper)

    expect(confirm.mock.calls[0][0].message).toContain('from its beginning')
    expect(api.setChatShared).toHaveBeenCalledExactlyOnceWith(PROJECT, 4, true)
    expect(wrapper.get(BUTTON).text()).toBe('Shared')
    expect(notify.success).toHaveBeenCalledWith('Everyone in the project sees this chat now.')
    expect(wrapper.emitted('changed')).toHaveLength(1)
    // What came out of it is on the board, and the chat becomes one of several people.
    expect(useProjectBoardStore().revision).toBe(before + 1)
    expect(useHistoryStore().loadMessages).toHaveBeenCalledWith(4, 0, 50, true)
  })

  it('takes it back, and says before that files and board stay visible', async () => {
    setUp([chat({ shared: true })], { board: true })
    api.setChatShared.mockResolvedValue(chat())
    const wrapper = header()
    await press(wrapper)
    expect(confirm.mock.calls[0][0].message).toContain(
      'Its files and what is already on the board stay visible to everyone.'
    )
    expect(api.setChatShared).toHaveBeenCalledWith(PROJECT, 4, false)
    expect(wrapper.get(BUTTON).text()).toBe('Only you')
  })

  it('does nothing without a yes', async () => {
    setUp([chat()])
    confirm.mockResolvedValue(false)
    const wrapper = header()
    await press(wrapper)
    expect(api.setChatShared).not.toHaveBeenCalled()
    expect(wrapper.emitted('changed')).toBeUndefined()
  })

  it('does not cut off an answer: the chat is read again once it is written', async () => {
    setUp([chat()])
    api.setChatShared.mockResolvedValue(chat({ shared: true }))
    const history = useHistoryStore()
    history.messages = [
      {
        id: 'a',
        role: 'assistant',
        isStreaming: true,
        parts: [],
        timestamp: new Date(),
      } as Message,
    ]
    expect(history.hasLiveStream()).toBe(true)
    await press(header())
    expect(history.loadMessages).not.toHaveBeenCalled()
    history.messages[0].isStreaming = false
    await flushPromises()
    expect(history.loadMessages).toHaveBeenCalledOnce()
  })

  it.each([
    ['content_blocked', 422, 'error', 'This chat was removed from sharing and cannot be shared.'],
    ['project_not_shared', 422, 'info', 'Nobody else is in this project any more.'],
    [undefined, 500, 'error', 'The chat could not be shared. Please try again.'],
  ] as const)('says why it was not shared (%s)', async (code, status, tone, message) => {
    setUp([chat()])
    api.setChatShared.mockRejectedValue(new ApiError(status, '', code))
    const wrapper = header()
    await press(wrapper)
    expect(notify[tone]).toHaveBeenCalledExactlyOnceWith(message)
    expect(wrapper.get(BUTTON).text()).toBe('Only you')
    expect(wrapper.get(BUTTON).attributes('disabled')).toBeUndefined()
  })

  it('goes by what the list says when only the answer was lost', async () => {
    setUp([chat()])
    api.setChatShared.mockRejectedValue(new TypeError('Failed to fetch'))
    api.listChats.mockResolvedValue([chat({ shared: true })])
    const wrapper = header()
    await press(wrapper)
    expect(wrapper.get(BUTTON).text()).toBe('Shared')
    expect(notify.success).toHaveBeenCalledWith('Everyone in the project sees this chat now.')
    expect(notify.error).not.toHaveBeenCalled()
  })

  it('says that the chat was deleted elsewhere, not that it is still shared', async () => {
    setUp([chat({ shared: true })])
    api.setChatShared.mockRejectedValue(new ApiError(404, ''))
    api.listChats.mockResolvedValue([])
    const wrapper = header()
    await press(wrapper)
    expect(notify.info).toHaveBeenCalledExactlyOnceWith('This chat was deleted.')
    expect(notify.error).not.toHaveBeenCalled()
    expect(wrapper.find(BUTTON).exists()).toBe(false)
  })

  it.each([true, false])('names the board only where there is one (%s)', async (on) => {
    useProjectBoardSwitch().on = on
    setUp([chat()], { board: on })
    confirm.mockResolvedValue(false)
    await press(header())
    useProjectChatsStore().set(PROJECT, [chat({ shared: true })])
    await press(header())
    const [share, takeBack] = confirm.mock.calls.map(([asked]) => asked.message)
    expect(share).toContain('even from files only you see')
    expect(share.includes('board')).toBe(on)
    expect(takeBack.includes('board')).toBe(on)
  })
})

describe('sharing a chat from the list', () => {
  it('has the button on the own chats only', async () => {
    setUp([chat(), chat({ id: 9, owner: { id: 2, name: 'Ben' }, shared: true })])
    api.setChatShared.mockResolvedValue(chat({ shared: true }))
    const wrapper = mount(ProjectChatsTab, { props: { projectId: PROJECT }, global })
    await flushPromises()
    expect(wrapper.findAll(TOGGLE)).toHaveLength(1)
    expect(wrapper.get(TOGGLE).text()).toBe('Share with the project')
    await wrapper.get(TOGGLE).trigger('click')
    await flushPromises()
    expect(wrapper.get(TOGGLE).text()).toBe('Stop sharing')
  })
})
