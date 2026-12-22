import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, ref } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import { flushPromises } from '@vue/test-utils'
import { useProjectStatus } from '@/composables/useProjectStatus'
import { projectBoardApi, type BoardItem, type BoardStatus } from '@/services/api/projectBoardApi'
import { noteUserChannelEvent } from '@/stores/userChannelEvents'
import { boardItem } from './fixtures'

function answer(statusText: string | null, statusAt: string | null = null): BoardStatus {
  return { success: true, statusText, statusAt, done: 0, total: 1 }
}

describe('the written status of a project', () => {
  const board = vi.spyOn(projectBoardApi, 'board')
  let scope = effectScope()

  function status(project = ref('p1'), items = ref<BoardItem[]>([])) {
    const loading = ref(false)
    const load = vi.fn(async () => {
      items.value = [...items.value, boardItem({ id: 'from-elsewhere' })]
    })
    const read = scope.run(() => useProjectStatus(project, { items, loading, load }))
    if (!read) throw new Error('no scope')
    return { ...read, project, items, loading, load }
  }

  beforeEach(() => {
    vi.useFakeTimers()
    setActivePinia(createPinia())
    board.mockReset()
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
