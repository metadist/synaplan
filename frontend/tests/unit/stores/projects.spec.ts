import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'

const api = vi.hoisted(() => ({
  list: vi.fn(),
  get: vi.fn(),
  listChats: vi.fn(),
  create: vi.fn(),
  update: vi.fn(),
  remove: vi.fn(),
  createChat: vi.fn(),
  joinChat: vi.fn(),
  leaveChat: vi.fn(),
}))

vi.mock('@/services/api/projectsApi', () => ({ projectsApi: api }))

import { useAuthStore } from '@/stores/auth'
import { useProjectsStore } from '@/stores/projects'
import { useProjectBoardSwitch } from '@/stores/projectBoard'
import { useProjectExportStore } from '@/stores/projectExport'
import { useProjectChatsStore } from '@/stores/projectChats'
import { ApiError } from '@/services/api/httpClient'

const project = (id: string, updatedAt: string) => ({
  id,
  name: `Project ${id}`,
  description: null,
  instructions: null,
  createdAt: updatedAt,
  updatedAt,
})

/** The 404 of the module gate: projects are off, or off for this account. */
const noProjectsHere = () =>
  new ApiError(404, 'x', undefined, {
    error: 'feature_not_configured',
    module: 'projects',
    docs: '',
  })

describe('projects store', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    Object.values(api).forEach((fn) => fn.mockReset())
  })

  it('loads projects newest first and indexes their chats', async () => {
    api.list.mockResolvedValue({
      projects: [
        project('a', '2026-11-01T10:00:00+00:00'),
        project('b', '2026-11-02T10:00:00+00:00'),
      ],
      board: true,
      calendarFiles: true,
      export: true,
    })
    api.listChats.mockImplementation(async (id: string) =>
      id === 'a' ? [{ id: 5, title: 'Plan', updatedAt: '2026-11-01T10:00:00+00:00' }] : []
    )
    const store = useProjectsStore()
    await store.load()
    expect(store.projects.map((p) => p.id)).toEqual(['b', 'a'])
    expect(store.projectOfChat(5)?.id).toBe('a')
    expect(store.projectOfChat(6)).toBeUndefined()
    expect(store.projectOfChat(null)).toBeUndefined()
    expect(store.available).toBe(true)
    expect(useProjectBoardSwitch().on).toBe(true)
    expect(useProjectBoardSwitch().calendarFiles).toBe(true)
    expect(useProjectExportStore().on).toBe(true)

    store.reset()
    expect(store.loaded).toBe(false)
  })

  it('treats the module gate 404 as "not available", not as an error', async () => {
    api.list.mockRejectedValue(
      new ApiError(404, 'x', undefined, {
        error: 'feature_not_configured',
        module: 'projects',
        docs: '',
      })
    )
    const store = useProjectsStore()
    await store.load()
    expect(store.available).toBe(false)
    expect(store.loadFailed).toBe(false)
    expect(store.projects).toEqual([])
  })

  it('flags a real failure and keeps the module available', async () => {
    api.list.mockRejectedValue(new ApiError(500, 'boom'))
    const store = useProjectsStore()
    await store.load()
    expect(store.available).toBe(true)
    expect(store.loadFailed).toBe(true)
  })

  it('a first call that failed has not answered, and the next one asks again', async () => {
    api.list.mockRejectedValueOnce(new ApiError(500, 'boom'))
    const store = useProjectsStore()
    await store.loadOnce()
    expect(store.loaded).toBe(false)

    api.list.mockRejectedValueOnce(noProjectsHere())
    await store.loadOnce()
    expect(api.list).toHaveBeenCalledTimes(2)
    expect(store.loaded).toBe(true)
    expect(store.available).toBe(false)
    expect(store.loadFailed).toBe(false)
  })

  it('a refresh that fails keeps the list the call before gave', async () => {
    api.list.mockResolvedValueOnce({
      projects: [project('a', '2026-11-01T10:00:00+00:00')],
      board: false,
      export: false,
    })
    api.listChats.mockResolvedValue([])
    const store = useProjectsStore()
    await store.load()

    api.list.mockRejectedValueOnce(new ApiError(500, 'boom'))
    await store.load()
    expect(store.loaded).toBe(true)
    expect(store.loadFailed).toBe(true)
    expect(store.projects.map((p) => p.id)).toEqual(['a'])
  })

  it('reads the list again when the account changes its plan, so projects open without a reload', async () => {
    const auth = useAuthStore()
    auth.user = { id: 7, email: 'person@example.com', level: 'NEW' }
    api.list.mockRejectedValueOnce(noProjectsHere())
    const store = useProjectsStore()
    await store.loadOnce()
    expect(store.available).toBe(false)

    api.list.mockResolvedValueOnce({
      projects: [project('a', '2026-11-01T10:00:00+00:00')],
      board: true,
      calendarFiles: true,
      export: true,
    })
    api.listChats.mockResolvedValue([])
    auth.user = { ...auth.user, level: 'CORE' }
    await vi.waitFor(() => expect(store.available).toBe(true))
    expect(store.projects.map((p) => p.id)).toEqual(['a'])
    expect(useProjectBoardSwitch().on).toBe(true)
  })

  it('a plan change asks again after a first call that failed', async () => {
    const auth = useAuthStore()
    auth.user = { id: 7, email: 'person@example.com', level: 'NEW' }
    api.list.mockRejectedValueOnce(new ApiError(500, 'boom'))
    const store = useProjectsStore()
    await store.loadOnce()
    expect(store.loaded).toBe(false)

    api.list.mockResolvedValueOnce({
      projects: [],
      board: false,
      calendarFiles: false,
      export: false,
    })
    auth.user = { ...auth.user, level: 'CORE' }
    await vi.waitFor(() => expect(store.loaded).toBe(true))
    expect(api.list).toHaveBeenCalledTimes(2)
    expect(store.available).toBe(true)
  })

  it('takes the board from the newest call only: a late answer of the plan before changes nothing', async () => {
    let answerOfThePlanBefore: (value: {
      projects: never[]
      board: boolean
      calendarFiles: boolean
      export: boolean
    }) => void = () => {}
    api.list.mockReturnValueOnce(
      new Promise((resolve) => {
        answerOfThePlanBefore = resolve
      })
    )
    api.list.mockResolvedValueOnce({
      projects: [],
      board: false,
      calendarFiles: false,
      export: false,
    })
    const store = useProjectsStore()
    const first = store.load()
    await store.load()
    expect(useProjectBoardSwitch().on).toBe(false)

    answerOfThePlanBefore({ projects: [], board: true, calendarFiles: true, export: true })
    await first
    expect(useProjectBoardSwitch().on).toBe(false)
    expect(useProjectBoardSwitch().calendarFiles).toBe(false)
    expect(useProjectExportStore().on).toBe(false)
  })

  it('leaves another account to the reset: a new sign-in asks once, through loadOnce', async () => {
    const auth = useAuthStore()
    auth.user = { id: 7, email: 'person@example.com', level: 'CORE' }
    api.list.mockResolvedValue({ projects: [], board: false, calendarFiles: false, export: false })
    const store = useProjectsStore()
    await store.loadOnce()

    auth.user = { id: 8, email: 'other@example.com', level: 'NEW' }
    await Promise.resolve()
    await Promise.resolve()
    expect(api.list).toHaveBeenCalledTimes(1)
  })

  it('asks for nothing on a plan change while the list was never asked for', async () => {
    const auth = useAuthStore()
    auth.user = { id: 7, email: 'person@example.com', level: 'NEW' }
    useProjectsStore()

    auth.user = { ...auth.user, level: 'CORE' }
    await Promise.resolve()
    await Promise.resolve()
    expect(api.list).not.toHaveBeenCalled()
  })

  it('moving a chat refreshes its old and its new project', async () => {
    api.list.mockResolvedValue({
      projects: [
        project('a', '2026-11-01T10:00:00+00:00'),
        project('b', '2026-11-02T10:00:00+00:00'),
      ],
      board: false,
      export: false,
    })
    const chat = { id: 5, title: 'Plan', updatedAt: '2026-11-01T10:00:00+00:00' }
    let inB = false
    api.listChats.mockImplementation(async (id: string) => {
      if (id === 'a') return inB ? [] : [chat]
      return inB ? [chat] : []
    })
    api.joinChat.mockImplementation(async () => {
      inB = true
    })
    const store = useProjectsStore()
    await store.load()
    expect(store.projectOfChat(5)?.id).toBe('a')
    await useProjectChatsStore().move('b', 5)
    expect(api.joinChat).toHaveBeenCalledWith('b', 5)
    expect(store.projectOfChat(5)?.id).toBe('b')
  })

  it('removing a chat drops it from the index', async () => {
    api.list.mockResolvedValue({
      projects: [project('a', '2026-11-01T10:00:00+00:00')],
      board: false,
      export: false,
    })
    api.listChats.mockResolvedValue([
      { id: 5, title: 'Plan', updatedAt: '2026-11-01T10:00:00+00:00' },
    ])
    api.leaveChat.mockResolvedValue(undefined)
    const store = useProjectsStore()
    await store.load()
    await useProjectChatsStore().remove('a', 5)
    expect(store.projectOfChat(5)).toBeUndefined()
  })

  it('deleting a project forgets it and its chats', async () => {
    api.list.mockResolvedValue({
      projects: [project('a', '2026-11-01T10:00:00+00:00')],
      board: false,
      export: false,
    })
    api.listChats.mockResolvedValue([
      { id: 5, title: 'Plan', updatedAt: '2026-11-01T10:00:00+00:00' },
    ])
    api.remove.mockResolvedValue(undefined)
    const store = useProjectsStore()
    await store.load()
    await store.remove('a', 'keep')
    expect(api.remove).toHaveBeenCalledWith('a', 'keep')
    expect(store.projects).toEqual([])
    expect(store.projectOfChat(5)).toBeUndefined()
  })

  it('reset clears everything so no project outlives a sign-out', async () => {
    api.list.mockResolvedValue({
      projects: [project('a', '2026-11-01T10:00:00+00:00')],
      board: false,
      export: false,
    })
    api.listChats.mockResolvedValue([])
    api.createChat.mockResolvedValue({
      id: 5,
      title: 'New chat',
      updatedAt: '2026-11-01T10:00:00+00:00',
    })
    const store = useProjectsStore()
    const chats = useProjectChatsStore()
    await store.load()
    await chats.create('a')
    expect(chats.isCreatedHere(5)).toBe(true)
    store.reset()
    expect(store.projects).toEqual([])
    expect(store.projectOfChat(5)).toBeUndefined()
    expect(chats.isCreatedHere(5)).toBe(false)
    expect(store.loaded).toBe(false)
  })

  it('reads one project again, so what the server changed by itself is there', async () => {
    api.list.mockResolvedValue({
      projects: [
        project('a', '2026-11-01T10:00:00+00:00'),
        project('b', '2026-11-02T10:00:00+00:00'),
      ],
      board: true,
    })
    api.listChats.mockResolvedValue([])
    const store = useProjectsStore()
    await store.load()

    api.get.mockResolvedValue({ ...project('a', '2026-11-01T10:00:00+00:00'), currency: 'USD' })
    await store.refresh('a')

    expect(api.get).toHaveBeenCalledExactlyOnceWith('a')
    expect(store.projectById('a')).toMatchObject({ currency: 'USD' })
    expect(store.projects.map((p) => p.id)).toEqual(['b', 'a'])
  })

  it('a read of one project that fails, or of one that left the list, changes nothing', async () => {
    api.list.mockResolvedValue({
      projects: [project('a', '2026-11-01T10:00:00+00:00')],
      board: true,
    })
    api.listChats.mockResolvedValue([])
    const store = useProjectsStore()
    await store.load()

    api.get.mockRejectedValue(new Error('offline'))
    await store.refresh('a')
    api.get.mockResolvedValue(project('gone', '2026-11-03T10:00:00+00:00'))
    await store.refresh('gone')

    expect(store.projects.map((p) => p.id)).toEqual(['a'])
    expect(store.loadFailed).toBe(false)
  })

  it('refresh re-reads one project so a renamed chat shows its new title', async () => {
    const chats = useProjectChatsStore()
    chats.set('a', [{ id: 5, title: 'New chat', updatedAt: '2026-11-01T10:00:00+00:00' }])
    chats.set('b', [{ id: 6, title: 'Other', updatedAt: '2026-11-01T10:00:00+00:00' }])
    api.listChats.mockResolvedValue([
      { id: 5, title: 'Kitchen budget', updatedAt: '2026-11-02T10:00:00+00:00' },
    ])
    await chats.refresh('a')
    expect(api.listChats).toHaveBeenCalledWith('a')
    expect(chats.chatsOf('a').map((c) => c.title)).toEqual(['Kitchen budget'])
    expect(chats.chatsOf('b').map((c) => c.title)).toEqual(['Other'])
  })
})
