import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { flushPromises } from '@vue/test-utils'
import { ref } from 'vue'
import { useProjectItemList } from '@/composables/useProjectItemList'
import type { BoardItemsPart } from '@/services/api/projectBoardApi'
import { boardItem, itemsPart } from './fixtures'

const api = vi.hoisted(() => ({ items: vi.fn() }))
vi.mock('@/services/api/projectBoardApi', () => ({ projectBoardApi: api }))

const KITCHEN = '11111111-1111-1111-1111-111111111111'
const GARDEN = '22222222-2222-2222-2222-222222222222'

interface Asked {
  project: string
  after: string | null
  answer: (part: BoardItemsPart) => void
  fail: () => void
}

describe('the items of a project, read in parts', () => {
  /** Every request the list sent; each waits until the test answers it. */
  let asked: Asked[] = []

  beforeEach(() => {
    setActivePinia(createPinia())
    asked = []
    api.items.mockReset().mockImplementation(
      (project: string, after: string | null, signal: AbortSignal) =>
        new Promise<BoardItemsPart>((resolve, reject) => {
          const fail = () => reject(new Error('offline'))
          signal.addEventListener('abort', fail)
          asked.push({ project, after, answer: resolve, fail })
        })
    )
  })
  afterEach(() => vi.useRealTimers())

  async function answer(at: number, part: BoardItemsPart): Promise<void> {
    asked[at].answer(part)
    await flushPromises()
  }

  async function fail(at: number): Promise<void> {
    asked[at].fail()
    await flushPromises()
  }

  const open = boardItem({ id: 'open' })
  const later = boardItem({ id: 'later', dueAt: '2027-02-01' })
  const done = boardItem({ id: 'done', state: 'done' })

  function start(project = ref(KITCHEN)) {
    const list = useProjectItemList(project)
    const ids = () => list.items.value.map((item) => item.id)
    void list.load()
    return { ...list, project, ids }
  }

  /** A list of two parts that is all there. */
  async function loaded() {
    const list = start()
    await answer(0, itemsPart([open], 'n1'))
    await answer(1, itemsPart([done]))
    return list
  }

  it('shows a short list after one request, and nothing is left', async () => {
    const list = start()
    expect(list.loading.value).toBe(true)

    await answer(0, itemsPart([open, done]))

    expect(asked.map((one) => one.after)).toEqual([null])
    expect(list.ids()).toEqual(['open', 'done'])
    expect(list.loading.value).toBe(false)
    expect(list.rest.value).toBeNull()
  })

  it('shows what is open once all of it is there, and the rest when it has come', async () => {
    const list = start()

    await answer(0, itemsPart([open], 'n1', true))
    expect(list.loading.value).toBe(true)
    expect(list.ids()).toEqual([])

    await answer(1, itemsPart([later], 'n2'))
    expect(list.loading.value).toBe(false)
    expect(list.rest.value).toBe('loading')
    expect(list.ids()).toEqual(['open', 'later'])

    await answer(2, itemsPart([done]))
    expect(list.rest.value).toBeNull()
    expect(list.ids()).toEqual(['open', 'later', 'done'])
    expect(asked.map((one) => one.after)).toEqual([null, 'n1', 'n2'])
  })

  it('keeps what is there when the rest fails, and trying again brings all of it', async () => {
    const list = start()
    await answer(0, itemsPart([open], 'n1'))
    await fail(1)

    expect(list.rest.value).toBe('failed')
    expect(list.failed.value).toBe(false)
    expect(list.ids()).toEqual(['open'])

    void list.load()
    expect(list.rest.value).toBe('loading')
    await answer(2, itemsPart([open], 'n1'))
    await answer(3, itemsPart([done]))
    expect(list.rest.value).toBeNull()
    expect(list.ids()).toEqual(['open', 'done'])
  })

  it('has failed when a part before the end of what is open does', async () => {
    const list = start()
    await answer(0, itemsPart([open], 'n1', true))
    await fail(1)

    expect(list.failed.value).toBe(true)
    expect(list.rest.value).toBeNull()
    expect(list.ids()).toEqual([])
  })

  it('replaces the list only when a later read is complete, and leaves it when that fails', async () => {
    const list = await loaded()

    void list.load()
    await answer(2, itemsPart([boardItem({ id: 'new' })], 'n1'))
    expect(list.ids()).toEqual(['open', 'done'])
    expect(list.rest.value).toBeNull()
    await answer(3, itemsPart([done]))
    expect(list.ids()).toEqual(['new', 'done'])

    void list.load()
    await answer(4, itemsPart([], 'n1'))
    await fail(5)
    expect(list.ids()).toEqual(['new', 'done'])
    expect(list.failed.value).toBe(false)
    expect(list.rest.value).toBeNull()
  })

  it('lists an item once that was finished between two parts', async () => {
    const list = start()
    await answer(0, itemsPart([open, later], 'n1'))
    await answer(1, itemsPart([{ ...open, state: 'done' }, done]))

    expect(list.ids()).toEqual(['open', 'later', 'done'])
    expect(list.items.value[0].state).toBe('done')
  })

  it('keeps what the page changed while the parts were on their way', async () => {
    const list = start()
    await answer(0, itemsPart([open, later], 'n1'))

    list.put([{ ...open, state: 'done' }])
    list.put([{ ...later, state: 'dropped' }])
    list.add([boardItem({ id: 'new' })])
    await answer(1, itemsPart([done]))

    expect(list.items.value.map((item) => [item.id, item.state])).toEqual([
      ['open', 'done'],
      ['done', 'done'],
      ['new', 'open'],
    ])
    expect(asked).toHaveLength(2)
  })

  it('takes the word of the server again on the next read', async () => {
    const list = await loaded()
    list.put([{ ...open, state: 'done' }])

    void list.load()
    await answer(2, itemsPart([open, done]))

    expect(list.items.value.find((item) => item.id === 'open')?.state).toBe('open')
  })

  it('reads once more for everyone who asked while a read was running', async () => {
    const list = start()
    const ended = vi.fn()
    void list.load().then(ended)
    void list.load().then(ended)

    await answer(0, itemsPart([open]))
    expect(ended).not.toHaveBeenCalled()
    expect(asked).toHaveLength(2)

    await answer(1, itemsPart([open, done]))
    expect(ended).toHaveBeenCalledTimes(2)
    expect(list.ids()).toEqual(['open', 'done'])
    expect(asked).toHaveLength(2)
  })

  it('joins the read that waits when it is asked just as another one ends', async () => {
    const list = start()
    const ended = vi.fn()
    // Told first that the read is over, before the waiting one begins.
    void list
      .arrived()
      .then(() => list.load())
      .then(ended)
    void list.load().then(ended)

    await answer(0, itemsPart([open]))
    expect(ended).not.toHaveBeenCalled()

    await answer(1, itemsPart([open]))
    expect(ended).toHaveBeenCalledTimes(2)
    expect(asked).toHaveLength(2)
  })

  it('gives up a part that never comes, and can be read again', async () => {
    vi.useFakeTimers()
    const list = start()
    await vi.advanceTimersByTimeAsync(59_000)
    expect(list.loading.value).toBe(true)
    await vi.advanceTimersByTimeAsync(1_000)
    expect(list.failed.value).toBe(true)

    void list.load()
    asked[1].answer(itemsPart([open]))
    await vi.advanceTimersByTimeAsync(0)
    expect(list.ids()).toEqual(['open'])
    // The time of a part that came does not run on.
    expect(vi.getTimerCount()).toBe(0)
  })

  it('begins at once for another project and drops what the one before still brings', async () => {
    const list = start()
    await answer(0, itemsPart([open], 'n1'))
    const waited = vi.fn()
    void list.load().then(waited)

    list.project.value = GARDEN
    list.restart()
    expect(list.loading.value).toBe(true)
    expect(list.ids()).toEqual([])
    expect(asked[2]).toMatchObject({ project: GARDEN, after: null })

    await answer(1, itemsPart([done], 'n2'))
    expect(waited).toHaveBeenCalledOnce()
    expect(list.ids()).toEqual([])
    await answer(2, itemsPart([later]))

    expect(list.ids()).toEqual(['later'])
    expect(asked).toHaveLength(3)
  })

  it('says so when a list without an item cannot be read again', async () => {
    const list = start()
    await answer(0, itemsPart([]))
    expect(list.failed.value).toBe(false)

    void list.load()
    expect(list.loading.value).toBe(false)
    await fail(1)
    expect(list.failed.value).toBe(true)
  })

  it('reads a list again that failed, in full or in part, when something is added to it', async () => {
    const list = start()
    await fail(0)
    list.add([boardItem({ id: 'new' })])
    expect(asked).toHaveLength(2)

    await answer(1, itemsPart([open], 'n1'))
    await fail(2)
    expect(list.rest.value).toBe('failed')
    list.add([boardItem({ id: 'newer' })])
    expect(asked).toHaveLength(4)
  })
})
