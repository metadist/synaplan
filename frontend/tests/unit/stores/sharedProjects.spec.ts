import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { watch } from 'vue'

const api = vi.hoisted(() => ({ list: vi.fn(), listChats: vi.fn(), get: vi.fn(), leave: vi.fn() }))
const iam = vi.hoisted(() => ({
  listSharedWithMe: vi.fn(),
  markSharedItemSeen: vi.fn(),
  countUnseenShared: vi.fn(),
}))
const sharing = vi.hoisted(() => ({ on: true }))

vi.mock('@/services/api/projectsApi', () => ({ projectsApi: api }))
vi.mock('@/services/api/iamApi', () => ({ iamApi: iam }))
vi.mock('@/composables/useIamFeature', async (original) => ({
  ...(await original<typeof import('@/composables/useIamFeature')>()),
  isProjectSharingEnabled: () => sharing.on,
}))

import { ApiError } from '@/services/api/httpClient'
import type { ProjectItem } from '@/services/api/projectsApi'
import { useChatsStore } from '@/stores/chats'
import { useProjectNewsStore } from '@/stores/projectNews'
import { useProjectsStore } from '@/stores/projects'
import { projectItem } from '../projects/fixtures'

const OWN = projectItem({ id: 'own', name: 'Garden' })
const ANAS = projectItem({
  id: 'anas',
  name: 'Kitchen',
  role: 'member',
  shared: true,
  owner: { id: 7, name: 'Ana' },
})
const gone = () => new ApiError(404, 'gone')

async function loaded(projects: ProjectItem[] = [OWN, ANAS]) {
  api.list.mockResolvedValue({ projects, canCreate: true })
  const store = useProjectsStore()
  await store.load()
  await vi.waitFor(() => undefined)
  return store
}

beforeEach(() => {
  setActivePinia(createPinia())
  for (const fn of [...Object.values(api), ...Object.values(iam)]) fn.mockReset()
  sharing.on = true
  api.listChats.mockImplementation(async (id: string) =>
    id === 'anas' ? [{ id: 5, title: 'Plan', updatedAt: '2026-12-01T10:00:00+00:00' }] : []
  )
  iam.listSharedWithMe.mockResolvedValue([{ id: 'anas', isNew: true }])
  iam.markSharedItemSeen.mockResolvedValue(undefined)
  iam.countUnseenShared.mockResolvedValue(0)
})

describe('a project of somebody else in the list', () => {
  it('is lost with a word once the server says 404, and its chats go with it', async () => {
    const store = await loaded()
    api.get.mockRejectedValue(gone())
    await expect(store.stillThere('anas')).resolves.toBe(false)
    expect(store.lost).toEqual({ anas: 'Kitchen' })
    expect(store.projects.map((p) => p.id)).toEqual(['own'])
    expect(store.mayHoldChat(5)).toBe(false)
    await expect(store.stillThere('anas')).resolves.toBe(false)
    expect(api.get).toHaveBeenCalledTimes(1)
  })

  it('is known as lost before the chat on screen goes, so its page can keep what is typed', async () => {
    const store = await loaded()
    api.get.mockRejectedValue(gone())
    const chats = useChatsStore()
    chats.activeChatId = 5
    let selected: number | null | undefined
    const stop = watch(
      () => store.lost.anas,
      () => {
        selected = chats.activeChatId
      },
      { flush: 'sync' }
    )
    vi.spyOn(chats, 'loadChats').mockResolvedValue(undefined as never)
    await chats.releaseUnavailableChat(5, 404).catch(() => undefined)
    stop()
    expect(selected).toBe(5)
    expect(chats.activeChatId).toBeNull()
  })

  it('does not call an own chat deleted when the person was taken out of the project', async () => {
    await loaded()
    api.get.mockRejectedValue(gone())
    const chats = useChatsStore()
    chats.chats = [{ id: 5, title: 'Plan' }] as never
    vi.spyOn(chats, 'loadChats').mockResolvedValue(undefined as never)
    await expect(chats.releaseUnavailableChat(5, 404)).resolves.toBe('unshared')
  })

  it('stays when the question itself fails', async () => {
    const store = await loaded()
    api.get.mockRejectedValue(new ApiError(500, 'down'))
    await expect(store.stillThere('anas')).resolves.toBe(true)
    expect(store.lost).toEqual({})
  })

  it('asks nothing about an own project nobody else is in', async () => {
    const store = await loaded()
    await expect(store.stillThere('own')).resolves.toBe(true)
    expect(api.get).not.toHaveBeenCalled()
  })

  it('is lost when a new list no longer has it, and back when one has it again', async () => {
    const store = await loaded()
    await loaded([OWN])
    expect(store.lost).toEqual({ anas: 'Kitchen' })
    await loaded()
    expect(store.lost).toEqual({})
  })

  it('is not reported as lost to the person who left it', async () => {
    const store = await loaded()
    api.leave.mockResolvedValue(undefined)
    await store.leave('anas')
    await loaded([OWN])
    expect(store.lost).toEqual({})
  })

  it('may hold a chat that is not the own one; an own project does not', async () => {
    const store = await loaded()
    expect(store.mayHoldChat(5)).toBe(true)
    expect(store.mayHoldChat(6)).toBe(false)
  })

  it('keeps a chat nobody knows yet while the list is on its way', async () => {
    api.list.mockReturnValue(new Promise(() => undefined))
    const store = useProjectsStore()
    void store.load()
    expect(store.mayHoldChat(6)).toBe(true)
    sharing.on = false
    expect(store.mayHoldChat(6)).toBe(false)
  })
})

describe('the dot of a new project', () => {
  it('is there until the project is opened, and then for good', async () => {
    await loaded()
    const news = useProjectNewsStore()
    await vi.waitFor(() => expect([...news.unopened]).toEqual(['anas']))
    await news.opened('anas')
    expect(news.unopened.size).toBe(0)
    expect(iam.markSharedItemSeen).toHaveBeenCalledWith('project', 'anas')
  })

  it('asks nothing while every project is an own one', async () => {
    await loaded([OWN])
    expect(iam.listSharedWithMe).not.toHaveBeenCalled()
  })

  it('asks nothing on return while projects cannot be shared here', async () => {
    const store = await loaded([OWN])
    sharing.on = false
    await store.lookForNews()
    expect(iam.countUnseenShared).not.toHaveBeenCalled()
  })

  it('reads the list again on return only when something new waits, once a minute', async () => {
    const store = await loaded([OWN])
    iam.countUnseenShared.mockResolvedValue(1)
    await store.lookForNews()
    await store.lookForNews()
    expect(iam.countUnseenShared).toHaveBeenCalledTimes(1)
    expect(api.list).toHaveBeenCalledTimes(2)
  })
})
