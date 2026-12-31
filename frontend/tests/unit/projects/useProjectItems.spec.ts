import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, ref, type Ref } from 'vue'
import { useProjectItems, type ProjectItems } from '@/composables/useProjectItems'
import type { BoardItem, BoardItemsPart } from '@/services/api/projectBoardApi'
import { useProjectBoardStore, useProjectBoardSwitch } from '@/stores/projectBoard'
import { noteUserChannelEvent } from '@/stores/userChannelEvents'
import { useProjectsStore } from '@/stores/projects'
import { boardItem, englishI18n, itemsPart, projectItem } from './fixtures'

const api = vi.hoisted(() => ({
  items: vi.fn(),
  decide: vi.fn(),
  answer: vi.fn(),
  changes: vi.fn(),
  undo: vi.fn(),
  saveDate: vi.fn(),
  showItem: vi.fn(),
}))
const toast = vi.hoisted(() => ({
  push: vi.fn(),
  error: vi.fn(),
  warning: vi.fn(),
  success: vi.fn(),
}))
const confirm = vi.hoisted(() => vi.fn())

vi.mock('@/services/api/projectBoardApi', () => ({ projectBoardApi: api }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => toast }))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm }) }))

const KITCHEN = '11111111-1111-1111-1111-111111111111'
const GARDEN = '22222222-2222-2222-2222-222222222222'

function openPage(projectId: Ref<string>): { items: ProjectItems; leave: () => void } {
  let items!: ProjectItems
  const page = mount(
    defineComponent({
      setup() {
        items = useProjectItems(projectId)
        return () => h('div')
      },
    }),
    { global: { plugins: [englishI18n()] } }
  )
  return { items, leave: () => page.unmount() }
}

function mountItems(projectId: Ref<string>): ProjectItems {
  return openPage(projectId).items
}

/** The server answers a change with the item as it then is. */
function serverApplies(): void {
  api.decide.mockImplementation(
    async (_project: string, id: string, to: { state?: BoardItem['state'] }) =>
      boardItem({ id, state: to.state ?? 'open' })
  )
}

describe('the items of a project board', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    for (const mock of [...Object.values(api), ...Object.values(toast)]) mock.mockReset()
    api.items.mockResolvedValue(
      itemsPart([boardItem({ id: 'a' }), boardItem({ id: 'b', state: 'done' })])
    )
  })

  it('reads the items once and counts the open tasks', async () => {
    const items = mountItems(ref(KITCHEN))
    expect(items.loading.value).toBe(true)
    await flushPromises()

    expect(api.items).toHaveBeenCalledExactlyOnceWith(KITCHEN, null, expect.any(AbortSignal))
    expect(items.loading.value).toBe(false)
    expect(items.items.value.map((item) => item.id)).toEqual(['a', 'b'])
    expect(items.openTasks.value).toBe(1)
  })

  it('reads the list again, once, when a file of the project was read for the board', async () => {
    vi.useFakeTimers()
    try {
      mountItems(ref(KITCHEN))
      await flushPromises()
      const event = (messageId: number | null) =>
        noteUserChannelEvent({
          type: 'project.item',
          data: { projectId: KITCHEN, itemUuid: 'x', action: 'proposed', messageId },
        } as never)
      event(null)
      event(null)
      await vi.runAllTimersAsync()

      expect(api.items).toHaveBeenCalledTimes(2)
      expect(api.changes).not.toHaveBeenCalled()
    } finally {
      vi.useRealTimers()
    }
  })

  it('knows what only the person sees among other people, and shows it to them after a yes', async () => {
    api.items.mockResolvedValue(itemsPart([boardItem({ id: 'a', visibility: 'private' })]))
    api.showItem.mockResolvedValue(boardItem({ id: 'a', visibility: 'project' }))
    const items = mountItems(ref(KITCHEN))
    await flushPromises()
    const [item] = items.items.value
    useProjectsStore().projects = [projectItem({ id: KITCHEN, role: 'owner', shared: false })]
    expect(items.onlyMine(item)).toBe(false)
    useProjectsStore().projects = [projectItem({ id: KITCHEN, role: 'owner', shared: true })]
    expect(items.onlyMine(item)).toBe(true)

    confirm.mockResolvedValueOnce(false)
    await items.showToAll(item)
    expect(api.showItem).not.toHaveBeenCalled()

    confirm.mockResolvedValueOnce(true)
    await items.showToAll(item)
    expect(api.showItem).toHaveBeenCalledExactlyOnceWith(KITCHEN, 'a')
    expect(items.onlyMine(items.items.value[0])).toBe(false)
    expect(items.busy.value.size).toBe(0)
  })

  it('reads the list again when an item could not be shown: it may be gone', async () => {
    api.showItem.mockRejectedValue(new Error('404'))
    confirm.mockResolvedValueOnce(true)
    const items = mountItems(ref(KITCHEN))
    await flushPromises()
    vi.spyOn(useProjectsStore(), 'refresh').mockResolvedValue(true)
    api.items.mockResolvedValue(itemsPart([]))
    await items.showToAll(items.items.value[0])
    await flushPromises()
    expect(items.items.value).toEqual([])
    expect(items.busy.value.size).toBe(0)
    expect(toast.error).toHaveBeenCalledOnce()
  })

  it('says so when the list cannot be read', async () => {
    api.items.mockRejectedValue(new Error('offline'))
    const items = mountItems(ref(KITCHEN))
    await flushPromises()

    expect(items.failed.value).toBe(true)
    expect(items.loading.value).toBe(false)
  })

  it('keeps the list it has when a later read fails', async () => {
    const items = mountItems(ref(KITCHEN))
    await flushPromises()
    api.items.mockRejectedValue(new Error('offline'))
    await items.load()

    expect(items.failed.value).toBe(false)
    expect(items.items.value).toHaveLength(2)
  })

  it('reads again when an answer in the chat changed the board', async () => {
    const items = mountItems(ref(KITCHEN))
    await flushPromises()
    api.items.mockResolvedValue(itemsPart([boardItem({ id: 'c' })]))

    useProjectBoardStore().revision++
    await flushPromises()

    expect(items.items.value.map((item) => item.id)).toEqual(['c'])
  })

  it('reads the other project and drops the answer of the one before', async () => {
    const project = ref(KITCHEN)
    let answerKitchen: (part: BoardItemsPart) => void = () => undefined
    api.items.mockImplementation(
      (id: string) =>
        new Promise<BoardItemsPart>((resolve) => {
          if (id === KITCHEN) answerKitchen = resolve
          else resolve(itemsPart([boardItem({ id: 'garden' })]))
        })
    )
    const items = mountItems(project)

    project.value = GARDEN
    await flushPromises()
    answerKitchen(itemsPart([boardItem({ id: 'kitchen' })]))
    await flushPromises()

    expect(items.items.value.map((item) => item.id)).toEqual(['garden'])
  })

  it('ticks a task and opens it again', async () => {
    serverApplies()
    const items = mountItems(ref(KITCHEN))
    await flushPromises()

    await items.setDone(items.items.value[0], true)
    expect(api.decide).toHaveBeenLastCalledWith(KITCHEN, 'a', { state: 'done' })
    expect(items.openTasks.value).toBe(0)

    await items.setDone(items.items.value.find((item) => item.id === 'a') as BoardItem, false)
    expect(api.decide).toHaveBeenLastCalledWith(KITCHEN, 'a', { state: 'open' })
    expect(items.openTasks.value).toBe(1)
  })

  it('leaves the task as it was and says so when the server refuses', async () => {
    api.decide.mockRejectedValue(new Error('no'))
    const items = mountItems(ref(KITCHEN))
    await flushPromises()

    await items.setDone(items.items.value[0], true)

    expect(items.items.value[0].state).toBe('open')
    expect(toast.error).toHaveBeenCalledOnce()
    expect(items.busy.value.size).toBe(0)
  })

  it('reads the list again after a refused change, so an item that is gone leaves it', async () => {
    api.decide.mockRejectedValue(new Error('gone'))
    const items = mountItems(ref(KITCHEN))
    await flushPromises()
    api.items.mockResolvedValue(itemsPart([boardItem({ id: 'b', state: 'done' })]))

    await items.remove(items.items.value[0])
    await flushPromises()

    expect(api.items).toHaveBeenCalledTimes(2)
    expect(items.items.value.map((item) => item.id)).toEqual(['b'])
    expect(toast.push).not.toHaveBeenCalled()
  })

  it('does not send a second change of an item while the first one waits', async () => {
    let answer: (item: BoardItem) => void = () => undefined
    api.decide.mockImplementation(() => new Promise<BoardItem>((resolve) => (answer = resolve)))
    const items = mountItems(ref(KITCHEN))
    await flushPromises()

    const first = items.setDone(items.items.value[0], true)
    expect(items.busy.value.has('a')).toBe(true)
    await items.setDone(items.items.value[0], true)
    answer(boardItem({ id: 'a', state: 'done' }))
    await first

    expect(api.decide).toHaveBeenCalledOnce()
    expect(items.busy.value.size).toBe(0)
  })

  it('adds a proposed item on yes and takes it off the list on no', async () => {
    serverApplies()
    api.items.mockResolvedValue(
      itemsPart([
        boardItem({ id: 'yes', state: 'proposed' }),
        boardItem({ id: 'no', state: 'proposed' }),
      ])
    )
    const items = mountItems(ref(KITCHEN))
    await flushPromises()

    await items.answer(items.items.value[0], true)
    await items.answer(items.items.value.find((item) => item.id === 'no') as BoardItem, false)

    expect(api.decide).toHaveBeenCalledWith(KITCHEN, 'yes', { state: 'open' })
    expect(api.decide).toHaveBeenCalledWith(KITCHEN, 'no', { state: 'dropped' })
    expect(items.items.value.map((item) => [item.id, item.state])).toEqual([['yes', 'open']])
    // A yes stays on the page; a no can be taken back.
    expect(toast.push).toHaveBeenCalledOnce()
    expect(toast.push.mock.calls[0][0].message).toBe('“Buy a rake” rejected.')
    api.answer.mockResolvedValue({ items: [boardItem({ id: 'no', state: 'proposed' })], kept: 0 })
    toast.push.mock.calls[0][0].action.onClick()
    await flushPromises()
    expect(api.answer).toHaveBeenCalledExactlyOnceWith(KITCHEN, ['no'], 'undo')
    expect(items.items.value.find((item) => item.id === 'no')?.state).toBe('proposed')
  })

  it('accepts or rejects a change proposed to an item', async () => {
    serverApplies()
    api.items.mockResolvedValue(
      itemsPart([boardItem({ id: 'a', proposedChange: { dueAt: '2026-12-22' } })])
    )
    const items = mountItems(ref(KITCHEN))
    await flushPromises()

    await items.answer(items.items.value[0], true)
    expect(api.decide).toHaveBeenLastCalledWith(KITCHEN, 'a', { proposedChange: 'accept' })
    await items.answer(items.items.value[0], false)
    expect(api.decide).toHaveBeenLastCalledWith(KITCHEN, 'a', { proposedChange: 'reject' })
  })

  it('says that a date stays as it is after a no to a change of it, and offers the change again', async () => {
    const date = boardItem({ id: 'a', kind: 'date', proposedChange: { startAt: '2027-01-08' } })
    api.items.mockResolvedValue(itemsPart([date]))
    api.decide.mockResolvedValueOnce({ ...date, proposedChange: null })
    const items = mountItems(ref(KITCHEN))
    await flushPromises()

    await items.answer(items.items.value[0], false)

    const shown = toast.push.mock.calls[0][0]
    expect(shown.message).toBe('“Buy a rake” stays as it is.')
    api.answer.mockResolvedValueOnce({ items: [date], kept: 0 })
    shown.action.onClick()
    await flushPromises()
    expect(api.answer).toHaveBeenCalledExactlyOnceWith(KITCHEN, ['a'], 'undo')
  })

  it('says what a yes to a change did, and brings the old values back by Undo', async () => {
    const change = { title: 'Buy two rakes', startAt: '2027-01-08' }
    const date = boardItem({ id: 'a', kind: 'date', startAt: '2027-01-05', proposedChange: change })
    api.items.mockResolvedValue(itemsPart([date]))
    api.decide.mockResolvedValueOnce({ ...date, ...change, proposedChange: null })
    const items = mountItems(ref(KITCHEN))
    await flushPromises()

    await items.answer(items.items.value[0], true)

    expect(items.items.value[0].startAt).toBe('2027-01-08')
    const shown = toast.push.mock.calls[0][0]
    expect(shown.message).toBe('“Buy two rakes” changed.')
    api.answer.mockResolvedValueOnce({ items: [date], kept: 0 })
    shown.action.onClick()
    await flushPromises()
    expect(api.answer).toHaveBeenCalledExactlyOnceWith(KITCHEN, ['a'], 'undo')
    expect(items.items.value).toEqual([date])
  })

  it.each(['open', 'done'] as const)(
    'puts an item that was %s back with its proposal by Undo after a yes to removing it',
    async (state) => {
      const date = boardItem({ id: 'a', kind: 'date', state, proposedChange: { state: 'dropped' } })
      api.items.mockResolvedValue(itemsPart([date]))
      api.decide.mockResolvedValueOnce({ ...date, state: 'dropped', proposedChange: null })
      const items = mountItems(ref(KITCHEN))
      await flushPromises()

      await items.answer(items.items.value[0], true)
      expect(api.decide).toHaveBeenLastCalledWith(KITCHEN, 'a', { proposedChange: 'accept' })
      expect(items.items.value).toEqual([])
      const shown = toast.push.mock.calls[0][0]
      expect(shown.message).toBe('Removed “Buy a rake”.')

      api.answer.mockResolvedValueOnce({ items: [date], kept: 0 })
      shown.action.onClick()
      await flushPromises()
      expect(api.answer).toHaveBeenCalledExactlyOnceWith(KITCHEN, ['a'], 'undo')
      expect(api.decide).toHaveBeenCalledOnce()
      expect(items.items.value).toEqual([date])
    }
  )

  it('answers several proposals in one call, with one Undo for all', async () => {
    const waiting = [
      boardItem({ id: 'a', state: 'proposed' }),
      boardItem({ id: 'b', state: 'proposed' }),
    ]
    api.items.mockResolvedValue(itemsPart(waiting))
    const items = mountItems(ref(KITCHEN))
    await flushPromises()

    api.answer.mockResolvedValueOnce({
      items: waiting.map((item) => ({ ...item, state: 'dropped' })),
      kept: 0,
    })
    const answering = items.answerAll(items.items.value, false)
    expect([...items.busy.value]).toEqual(['a', 'b'])
    await answering
    expect(api.answer).toHaveBeenCalledExactlyOnceWith(KITCHEN, ['a', 'b'], 'reject')
    expect(items.items.value).toEqual([])
    expect(items.busy.value.size).toBe(0)
    expect(toast.push.mock.calls[0][0].message).toBe('2 suggestions rejected.')

    api.answer.mockResolvedValueOnce({ items: waiting, kept: 0 })
    toast.push.mock.calls[0][0].action.onClick()
    await flushPromises()
    expect(api.answer).toHaveBeenLastCalledWith(KITCHEN, ['a', 'b'], 'undo')
    expect(items.items.value).toHaveLength(2)
  })

  const isNew = boardItem({ id: 'new', state: 'proposed' })
  const moves = boardItem({ id: 'moves', proposedChange: { startAt: '2027-01-08' } })
  const goes = boardItem({ id: 'goes', proposedChange: { state: 'dropped' } })
  const goesToo = { ...goes, id: 'goes-too' }

  it.each([
    ['1 suggestion added.', [isNew], [isNew]],
    ['2 entries removed.', [goes, goesToo], [goes, goesToo]],
    ['1 suggestion accepted.', [moves], [moves]],
    ['3 suggestions accepted.', [isNew, moves, goes], [isNew, moves, goes]],
    // What was left alone does not count: only the date was removed.
    ['1 entry removed.', [isNew, goes], [goes]],
  ])('says "%s" after a yes to all, by what it did', async (message, sent, answered) => {
    api.items.mockResolvedValue(itemsPart(sent))
    const items = mountItems(ref(KITCHEN))
    await flushPromises()
    api.answer.mockResolvedValueOnce({
      items: answered.map((item) => ({
        ...item,
        state: item.proposedChange?.state ?? 'open',
        proposedChange: null,
      })),
      kept: sent.length - answered.length,
    })

    await items.answerAll(sent, true)

    expect(toast.push.mock.calls[0][0].message).toBe(message)
  })

  it('reads the list again and says so when some had changed, and when the answer failed', async () => {
    const items = mountItems(ref(KITCHEN))
    await flushPromises()

    api.answer.mockResolvedValueOnce({ items: [], kept: 2 })
    await items.answerAll(items.items.value, true)
    expect(toast.warning).toHaveBeenCalledOnce()
    expect(toast.push).not.toHaveBeenCalled()
    expect(api.items).toHaveBeenCalledTimes(2)

    api.answer.mockRejectedValueOnce(new Error('offline'))
    await items.answerAll(items.items.value, true)
    expect(toast.error).toHaveBeenCalledOnce()
    expect(items.items.value).toHaveLength(2)
    expect(items.busy.value.size).toBe(0)
  })

  it('removes an item and puts it back as it was with Undo', async () => {
    serverApplies()
    const items = mountItems(ref(KITCHEN))
    await flushPromises()
    const finished = items.items.value[1]

    await items.remove(finished)
    expect(items.items.value.map((item) => item.id)).toEqual(['a'])
    const shown = toast.push.mock.calls[0][0]
    expect(shown.message).toBe('Removed “Buy a rake”.')

    shown.action.onClick()
    await flushPromises()

    expect(api.decide.mock.calls.map((call) => call[2])).toEqual([
      { state: 'dropped' },
      { state: 'open' },
      { state: 'done' },
    ])
    expect(items.items.value.find((item) => item.id === 'b')?.state).toBe('done')
  })

  it('puts an item back in the project it was removed from, whichever is on the page', async () => {
    serverApplies()
    const project = ref(KITCHEN)
    const items = mountItems(project)
    await flushPromises()
    await items.remove(items.items.value[1])
    api.items.mockResolvedValue(itemsPart([boardItem({ id: 'rake' })]))
    project.value = GARDEN
    await flushPromises()

    toast.push.mock.calls[0][0].action.onClick()
    await flushPromises()

    expect(api.decide.mock.calls.slice(1)).toEqual([
      [KITCHEN, 'b', { state: 'open' }],
      [KITCHEN, 'b', { state: 'done' }],
    ])
    expect(toast.error).not.toHaveBeenCalled()
    expect(items.items.value.map((item) => item.id)).toEqual(['rake'])
  })

  it('shows an item that is put back after its page was left and opened again', async () => {
    serverApplies()
    const before = openPage(ref(KITCHEN))
    await flushPromises()
    await before.items.remove(before.items.items.value[0])
    before.leave()
    api.items.mockResolvedValue(itemsPart([boardItem({ id: 'b', state: 'done' })]))
    const now = mountItems(ref(KITCHEN))
    await flushPromises()
    expect(now.items.value.map((item) => item.id)).toEqual(['b'])

    api.items.mockResolvedValue(
      itemsPart([boardItem({ id: 'a' }), boardItem({ id: 'b', state: 'done' })])
    )
    toast.push.mock.calls[0][0].action.onClick()
    await flushPromises()

    expect(now.items.value.map((item) => item.id)).toEqual(['a', 'b'])
  })

  it('does not read the list again for an Undo on the page it belongs to', async () => {
    serverApplies()
    const items = mountItems(ref(KITCHEN))
    await flushPromises()
    await items.remove(items.items.value[0])

    toast.push.mock.calls[0][0].action.onClick()
    await flushPromises()

    expect(items.items.value.map((item) => item.id).sort()).toEqual(['a', 'b'])
    expect(api.items).toHaveBeenCalledTimes(1)
  })

  it('shows no Undo when the item could not be removed', async () => {
    api.decide.mockRejectedValue(new Error('no'))
    const items = mountItems(ref(KITCHEN))
    await flushPromises()

    await items.remove(items.items.value[0])

    expect(toast.push).not.toHaveBeenCalled()
    expect(items.items.value).toHaveLength(2)
  })

  it('stores a correction of a note, and says when it was not stored', async () => {
    const items = mountItems(ref(KITCHEN))
    await flushPromises()
    const fields = { title: 'Other', detail: null }

    api.decide.mockResolvedValueOnce(boardItem({ id: 'a', title: 'Other' }))
    expect(await items.edit(items.items.value[0], fields)).toBe(true)
    expect(api.decide).toHaveBeenCalledWith(KITCHEN, 'a', fields)
    expect(items.items.value.find((item) => item.id === 'a')?.title).toBe('Other')

    api.decide.mockRejectedValueOnce(new Error('no'))
    expect(await items.edit(items.items.value[0], fields)).toBe(false)
    expect(toast.error).toHaveBeenCalledOnce()
  })

  it('takes in what was just created without another read', async () => {
    const items = mountItems(ref(KITCHEN))
    await flushPromises()

    items.add([boardItem({ id: 'new' })])
    await flushPromises()

    expect(items.items.value.map((item) => item.id)).toEqual(['a', 'b', 'new'])
    expect(api.items).toHaveBeenCalledOnce()
  })

  it('keeps what was created while the list was on its way', async () => {
    let answer: (part: BoardItemsPart) => void = () => undefined
    api.items.mockImplementationOnce(
      () => new Promise<BoardItemsPart>((resolve) => (answer = resolve))
    )
    const items = mountItems(ref(KITCHEN))

    items.add([boardItem({ id: 'new' })])
    expect(items.items.value.map((item) => item.id)).toEqual(['new'])
    answer(itemsPart([boardItem({ id: 'a' })]))
    await flushPromises()

    expect(items.items.value.map((item) => item.id)).toEqual(['a', 'new'])
    expect(api.items).toHaveBeenCalledOnce()
  })

  it('saves a date as a calendar file, and says so when it could not', async () => {
    const items = mountItems(ref(KITCHEN))
    await flushPromises()
    expect(items.savesDates.value).toBe(false)
    useProjectBoardSwitch().calendarFiles = true
    expect(items.savesDates.value).toBe(true)

    await items.saveDate(boardItem({ id: 'a', kind: 'date' }))
    expect(api.saveDate).toHaveBeenCalledWith(KITCHEN, 'a')
    expect(toast.error).not.toHaveBeenCalled()

    api.saveDate.mockRejectedValueOnce(new Error('offline'))
    await items.saveDate(boardItem({ id: 'a', kind: 'date' }))
    expect(toast.error).toHaveBeenCalledWith('The file could not be downloaded.')
  })
})
