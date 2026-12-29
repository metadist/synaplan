import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, ref } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import { flushPromises } from '@vue/test-utils'
import type { ItemsRest } from '@/composables/useProjectItemList'
import { useProjectStatus } from '@/composables/useProjectStatus'
import { projectBoardApi, type BoardItem, type BoardStatus } from '@/services/api/projectBoardApi'
import { noteUserChannelEvent } from '@/stores/userChannelEvents'
import { boardItem } from './fixtures'

function answer(statusText: string | null, statusAt: string | null = null): BoardStatus {
  return { success: true, statusText, statusAt, done: 0, total: 1 }
}

describe('the written status of a project', () => {
  const board = vi.spyOn(projectBoardApi, 'board')
  const refresh = vi.spyOn(projectBoardApi, 'refresh')
  let scope = effectScope()

  function status(project = ref('p1'), items = ref<BoardItem[]>([]), language = ref('en')) {
    const loading = ref(false)
    const rest = ref<ItemsRest>(null)
    const load = vi.fn(async () => {
      items.value = [...items.value, boardItem({ id: 'from-elsewhere' })]
    })
    const read = scope.run(() =>
      useProjectStatus(project, { items, loading, rest, load }, language)
    )
    if (!read) throw new Error('no scope')
    return { ...read, project, items, loading, rest, load, language }
  }

  beforeEach(() => {
    vi.useFakeTimers({ now: new Date(2026, 11, 22, 12, 0, 0) })
    setActivePinia(createPinia())
    board.mockReset()
    refresh.mockReset().mockResolvedValue(false)
    scope = effectScope()
  })

  afterEach(() => {
    scope.stop()
    vi.useRealTimers()
  })

  it('is read when the project opens', async () => {
    board.mockResolvedValue(answer('The tiles are next.', '2026-12-22T09:05:00+00:00'))

    const { text, at } = status()
    await flushPromises()

    expect(board).toHaveBeenCalledExactlyOnceWith('p1')
    expect(text.value).toBe('The tiles are next.')
    expect(at.value?.toISOString()).toBe('2026-12-22T09:05:00.000Z')
  })

  it('is read again when the server says it wrote a new one, for this project only', async () => {
    board.mockResolvedValueOnce(answer(null)).mockResolvedValueOnce(answer('New.'))
    const { text } = status()
    await flushPromises()

    noteUserChannelEvent({ type: 'project.status', data: { projectId: 'p2' } } as never)
    await flushPromises()
    expect(board).toHaveBeenCalledTimes(1)

    noteUserChannelEvent({ type: 'project.status', data: { projectId: 'p1' } } as never)
    await flushPromises()
    expect(text.value).toBe('New.')
  })

  it('reads the list again with a new status, and does not take that for a change', async () => {
    board.mockResolvedValue(answer('New.'))
    const { items, load } = status()
    await flushPromises()

    noteUserChannelEvent({ type: 'project.status', data: { projectId: 'p1' } } as never)
    await flushPromises()

    expect(load).toHaveBeenCalledOnce()
    expect(items.value.map((item) => item.id)).toEqual(['from-elsewhere'])
    vi.advanceTimersByTime(60000)
    expect(board).toHaveBeenCalledTimes(2)
  })

  it('asks once more a while after the list changed, and not for the list it opened with', async () => {
    board.mockResolvedValue(answer(null))
    const { items, loading } = status()
    await flushPromises()

    loading.value = true
    items.value = [boardItem()]
    loading.value = false
    vi.advanceTimersByTime(60000)
    expect(board).toHaveBeenCalledTimes(1)

    items.value = [boardItem({ state: 'done' })]
    vi.advanceTimersByTime(20000)
    items.value = [boardItem()]
    vi.advanceTimersByTime(44000)
    expect(board).toHaveBeenCalledTimes(1)
    vi.advanceTimersByTime(1000)
    expect(board).toHaveBeenCalledTimes(2)
  })

  it('does not take the second half of a long list for a change', async () => {
    board.mockResolvedValue(answer(null))
    const { items, loading, rest } = status()
    await flushPromises()

    loading.value = true
    items.value = [boardItem()]
    loading.value = false
    rest.value = 'loading'
    items.value = [boardItem(), boardItem({ id: 'done', state: 'done' })]
    rest.value = null
    vi.advanceTimersByTime(60000)
    expect(board).toHaveBeenCalledTimes(1)

    items.value = [boardItem()]
    vi.advanceTimersByTime(45000)
    expect(board).toHaveBeenCalledTimes(2)
  })

  it('counts the first item of an empty project as a change', async () => {
    board.mockResolvedValue(answer(null))
    const { items, loading } = status()
    await flushPromises()
    loading.value = true
    items.value = []
    loading.value = false

    items.value = [boardItem()]
    vi.advanceTimersByTime(45000)

    expect(board).toHaveBeenCalledTimes(2)
  })

  it('does not ask again for the list of the project that was left', async () => {
    board.mockResolvedValue(answer(null))
    const { items, project } = status()
    await flushPromises()

    items.value = [boardItem()]
    project.value = 'p2'
    await flushPromises()
    vi.advanceTimersByTime(60000)

    expect(board.mock.calls).toEqual([['p1'], ['p2']])
  })

  it('drops the status of the project that was left, and an answer that comes late', async () => {
    let late: (value: BoardStatus) => void = () => undefined
    board
      .mockResolvedValueOnce(answer('Kitchen.'))
      .mockImplementationOnce(() => new Promise((resolve) => (late = resolve)))
      .mockResolvedValueOnce(answer('Garden.'))
    const { text, project } = status()
    await flushPromises()

    project.value = 'p2'
    await nextTick()
    expect(text.value).toBeNull()
    project.value = 'p3'
    await flushPromises()
    late(answer('Too late.'))
    await flushPromises()

    expect(text.value).toBe('Garden.')
  })

  it('asks for a new status when the one it finds is of an earlier day, once', async () => {
    board
      .mockResolvedValueOnce(answer('Due tomorrow.', new Date(2026, 11, 21, 23, 50).toISOString()))
      .mockResolvedValue(answer('Due today.', new Date(2026, 11, 22, 12, 0).toISOString()))
    refresh.mockResolvedValue(true)
    const { text } = status()
    await flushPromises()

    expect(refresh).toHaveBeenCalledExactlyOnceWith('p1', 'en')
    expect(text.value).toBe('Due tomorrow.')

    // The page missed the server's word: it reads once more by itself.
    await vi.advanceTimersByTimeAsync(45000)
    expect(text.value).toBe('Due today.')
    expect(refresh).toHaveBeenCalledOnce()
  })

  it('asks for none while the status is of today', async () => {
    board.mockResolvedValue(answer('Due today.', new Date(2026, 11, 22, 0, 5).toISOString()))
    status()
    await flushPromises()

    expect(refresh).not.toHaveBeenCalled()
  })

  it('asks once per project and day, also when there is no status', async () => {
    board.mockResolvedValue(answer(null))
    const { project } = status()
    await flushPromises()
    noteUserChannelEvent({ type: 'project.status', data: { projectId: 'p1' } } as never)
    await flushPromises()
    expect(refresh.mock.calls).toEqual([['p1', 'en']])

    project.value = 'p2'
    await flushPromises()
    expect(refresh.mock.calls).toEqual([
      ['p1', 'en'],
      ['p2', 'en'],
    ])
    expect(board).toHaveBeenCalledTimes(3)
  })

  it('asks again when the day turns with the page open', async () => {
    board.mockResolvedValue(answer('Due tomorrow.', new Date(2026, 11, 22, 9, 0).toISOString()))
    status()
    await flushPromises()
    expect(refresh).not.toHaveBeenCalled()

    await vi.advanceTimersByTimeAsync(12 * 60 * 60 * 1000 + 60000)

    expect(refresh).toHaveBeenCalledExactlyOnceWith('p1', 'en')
  })

  const today = new Date(2026, 11, 22, 9, 0).toISOString()

  it('asks for a status of today in the language of the page, once', async () => {
    board.mockResolvedValue(answer('[[lang:en]]Due today.', today))
    refresh.mockResolvedValue(true)
    status(undefined, undefined, ref('de'))
    await flushPromises()
    expect(refresh).toHaveBeenCalledExactlyOnceWith('p1', 'de')

    // It came in another language again, asked for by another page: the two do not take turns.
    noteUserChannelEvent({ type: 'project.status', data: { projectId: 'p1' } } as never)
    await flushPromises()
    expect(board).toHaveBeenCalledTimes(2)
    expect(refresh).toHaveBeenCalledOnce()
  })

  it('asks for none while the status is in the language of the page', async () => {
    board.mockResolvedValue(answer('[[lang:de]]Heute fällig.', today))
    status(undefined, undefined, ref('de'))
    await flushPromises()

    expect(refresh).not.toHaveBeenCalled()
  })

  it('asks when the person switches the language', async () => {
    board.mockResolvedValue(answer('[[lang:en]]Due today.', today))
    refresh.mockResolvedValue(true)
    const { language } = status()
    await flushPromises()
    expect(refresh).not.toHaveBeenCalled()

    language.value = 'fr'
    await flushPromises()
    expect(refresh).toHaveBeenCalledExactlyOnceWith('p1', 'fr')
  })

  it('asks for the language again when a change was still waiting for its status', async () => {
    board.mockResolvedValue(answer('[[lang:en]]Due today.', today))
    refresh.mockResolvedValueOnce(false).mockResolvedValue(true)
    status(undefined, undefined, ref('de'))
    await flushPromises()
    expect(refresh).toHaveBeenCalledOnce()

    await vi.advanceTimersByTimeAsync(45000)
    expect(refresh).toHaveBeenCalledTimes(2)
    await vi.advanceTimersByTimeAsync(120000)
    expect(refresh).toHaveBeenCalledTimes(2)
  })

  it('keeps the status it has when asking fails', async () => {
    board.mockResolvedValue(answer('Due tomorrow.', new Date(2026, 11, 20, 9, 0).toISOString()))
    refresh.mockRejectedValue(new Error('offline'))
    const { text } = status()
    await flushPromises()

    expect(text.value).toBe('Due tomorrow.')
    vi.advanceTimersByTime(60000)
    expect(board).toHaveBeenCalledOnce()
  })

  it('keeps what it has when the read fails, and stops asking when it is gone', async () => {
    board.mockResolvedValueOnce(answer('Kitchen.')).mockRejectedValue(new Error('offline'))
    const { text, items } = status()
    await flushPromises()

    noteUserChannelEvent({ type: 'project.status', data: { projectId: 'p1' } } as never)
    await flushPromises()
    expect(text.value).toBe('Kitchen.')

    items.value = [boardItem()]
    items.value = [boardItem({ state: 'done' })]
    await nextTick()
    scope.stop()
    vi.advanceTimersByTime(60000)
    expect(board).toHaveBeenCalledTimes(2)
  })
})
