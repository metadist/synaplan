import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { computed, ref } from 'vue'
import ProjectOverviewTab from '@/components/projects/ProjectOverviewTab.vue'
import type { ItemsRest } from '@/composables/useProjectItemList'
import type { ProjectItems } from '@/composables/useProjectItems'
import type { BoardItem } from '@/services/api/projectBoardApi'
import { boardItem, englishI18n } from './fixtures'

function boardOf(
  items: BoardItem[],
  state: { loading?: boolean; failed?: boolean; rest?: ItemsRest } = {}
) {
  const list = ref(items)
  return {
    items: list,
    loading: ref(state.loading ?? false),
    failed: ref(state.failed ?? false),
    rest: ref<ItemsRest>(state.rest ?? null),
    busy: ref(new Set<string>()),
    openTasks: computed(() => list.value.length),
    load: vi.fn(async () => undefined),
    arrived: vi.fn(async () => undefined),
    add: vi.fn(),
    setDone: vi.fn<ProjectItems['setDone']>(async () => undefined),
    answer: vi.fn<ProjectItems['answer']>(async () => undefined),
    answerAll: vi.fn<ProjectItems['answerAll']>(async () => undefined),
    remove: vi.fn<ProjectItems['remove']>(async () => undefined),
    edit: vi.fn(async () => true),
    savesDates: computed(() => true),
    saveDate: vi.fn(async () => undefined),
    onlyMine: vi.fn<ProjectItems['onlyMine']>(() => false),
    showToAll: vi.fn<ProjectItems['showToAll']>(async () => undefined),
  } satisfies ProjectItems
}

function overview(
  board: ProjectItems,
  currency: string | null = 'EUR',
  status?: { text: string | null; at: Date | null }
) {
  return mount(ProjectOverviewTab, {
    props: {
      board,
      project: { id: PROJECT, currency },
      status: status && { text: ref(status.text), at: ref(status.at) },
    },
    // The select saves through the store: it has a spec of its own.
    global: { plugins: [englishI18n()], stubs: { ProjectCurrencySelect: true } },
    attachTo: document.body,
  })
}

const PROJECT = '00000000-0000-4000-8000-0000000000aa'

const id = (n: number) => `00000000-0000-4000-8000-${String(n).padStart(12, '0')}`
const card = (key: string) => `[data-testid="card-project-overview-${key}"]`
const row = (n: number) => `[data-testid="item-project-board-${id(n)}"]`

describe('the Overview tab of a project', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date(2026, 11, 21, 14, 0))
  })

  afterEach(() => {
    vi.useRealTimers()
    document.body.innerHTML = ''
  })

  it('says it is loading, and offers to try again when the list did not come', async () => {
    expect(overview(boardOf([], { loading: true })).text()).toContain('Loading')
    const board = boardOf([], { failed: true })
    const w = overview(board)
    expect(w.get('[role="alert"]').text()).not.toBe('')
    await w.get('[data-testid="btn-project-items-retry"]').trigger('click')
    expect(board.load).toHaveBeenCalled()
  })

  it('puts the written status on top, with its time and links to the items it names', async () => {
    const board = boardOf([
      boardItem({ id: id(1), title: 'Order the tiles' }),
      boardItem({ id: id(2), kind: 'date', title: 'Notary', startAt: '2026-12-28T09:00:00Z' }),
    ])
    const w = overview(board, 'EUR', {
      text: `[[item:${id(1)}|The tiles]] wait [[since:2026-12-17]], the [[item:${id(2)}|notary]] comes <b>[[on:2026-12-22]]</b>.`,
      at: new Date(2026, 11, 21, 9, 5),
    })

    const status = w.get('[data-testid="text-project-status"]')
    expect(status.text()).toBe('The tiles wait for 4 days, the notary comes <b>tomorrow</b>.')
    expect(status.find('b').exists()).toBe(false)
    expect(w.get('[data-testid="text-project-overview-progress"]').text()).toBe(
      'As of today, 09:05 AM. 0 of 1 task is done.'
    )

    const links = w.findAll('[data-testid="link-project-status-item"]')
    expect(links.map((link) => [link.text(), link.attributes('href')])).toEqual([
      ['The tiles', '?tab=tasks'],
      ['notary', '?tab=calendar'],
    ])
    await links[0].trigger('click')
    await links[1].trigger('click')
    await links[1].trigger('click', { metaKey: true })
    expect(w.emitted('open')).toEqual([
      ['tasks', 'item', id(1)],
      ['calendar', 'item', id(2)],
    ])

    // The words are counted anew when the day turns on the open page.
    vi.setSystemTime(new Date(2026, 11, 22, 0, 0, 1))
    vi.advanceTimersByTime(61000)
    await flushPromises()
    expect(w.get('[data-testid="text-project-status"]').text()).toContain(
      'wait for 5 days, the notary comes <b>today</b>'
    )
    expect(w.get('[data-testid="text-project-overview-progress"]').text()).toBe(
      'As of Mon, Dec 21, 09:05 AM. 0 of 1 task is done.'
    )
  })

  it('shows no status line without a status', () => {
    const w = overview(boardOf([boardItem()]), 'EUR', { text: null, at: new Date() })

    expect(w.find('[data-testid="text-project-status"]').exists()).toBe(false)
    expect(w.get('[data-testid="text-project-overview-progress"]').text()).toBe(
      '0 of 1 task is done.'
    )
  })

  it('says what will be here on an empty board, and leads to the line that adds a task', async () => {
    const w = overview(boardOf([]))
    expect(w.get('[data-testid="text-project-overview-empty"]').text()).toContain(
      'as soon as it has a task or a date'
    )
    expect(w.find('[data-testid^="card-project-overview-"]').exists()).toBe(false)
    await w.get('[data-testid="btn-project-overview-add"]').trigger('click')
    expect(w.emitted('open')).toEqual([['tasks', 'line']])
  })

  it('shows only the cards that have something in them', () => {
    const w = overview(boardOf([boardItem({ id: id(1) })]))
    expect(w.find(card('tasks')).exists()).toBe(true)
    for (const key of ['confirm', 'dates', 'costs', 'decisions']) {
      expect(w.find(card(key)).exists()).toBe(false)
    }
    expect(w.get('[data-testid="text-project-overview-progress"]').text()).toBe(
      '0 of 1 task is done.'
    )
  })

  it('counts the tasks that are done, and has no such line without a task', () => {
    const done = boardItem({ id: id(2), state: 'done' })
    const w = overview(boardOf([boardItem({ id: id(1) }), done, boardItem({ id: id(3) })]))
    expect(w.get('[data-testid="text-project-overview-progress"]').text()).toBe(
      '1 of 3 tasks are done.'
    )
    const dates = overview(boardOf([boardItem({ kind: 'date', startAt: '2026-12-24' })]))
    expect(dates.find('[data-testid="text-project-overview-progress"]').exists()).toBe(false)
  })

  describe('while a part of a long list is missing', () => {
    const items = [
      boardItem({ id: id(1), title: 'Order the tiles' }),
      boardItem({ id: id(2), title: 'Measure', state: 'done' }),
      boardItem({ id: id(3), kind: 'cost', title: 'Tiles', amount: '900.00' }),
      boardItem({ id: id(4), kind: 'decision', title: 'No gas' }),
    ]
    const line = '[data-testid="text-project-overview-progress"]'

    it('shows what is open, and no number or card that may still change', async () => {
      const board = boardOf(items, { rest: 'loading' })
      const w = overview(board, 'EUR', { text: 'All set.', at: new Date(2026, 11, 21, 9, 5) })

      expect(w.find(card('tasks')).exists()).toBe(true)
      expect(w.find(card('costs')).exists()).toBe(false)
      expect(w.find(card('decisions')).exists()).toBe(false)
      expect(w.get(line).text()).toBe('As of today, 09:05 AM. Loading more entries …')

      board.rest.value = null
      await flushPromises()
      expect(w.find(card('costs')).exists()).toBe(true)
      expect(w.find(card('decisions')).exists()).toBe(true)
      expect(w.get(line).text()).toBe('As of today, 09:05 AM. 1 of 2 tasks are done.')
    })

    it('does not call a board empty of which nothing is open', () => {
      const w = overview(boardOf([], { rest: 'loading' }))
      expect(w.find('[data-testid="text-project-overview-empty"]').exists()).toBe(false)
      expect(w.get(line).text()).toBe('Loading more entries …')
    })

    it('says so when the rest did not come, and offers to try again', async () => {
      const board = boardOf(items, { rest: 'failed' })
      const w = overview(board)
      expect(w.find(card('costs')).exists()).toBe(false)
      expect(w.find(line).exists()).toBe(false)
      expect(w.get('[role="alert"]').text()).toBe('The other entries could not be loaded.')

      await w.get('[data-testid="btn-project-items-rest-retry"]').trigger('click')
      expect(board.load).toHaveBeenCalledOnce()
    })
  })

  it('names three of the open tasks and leads to all of them', async () => {
    const tasks = [1, 2, 3, 4].map((n) => boardItem({ id: id(n), title: `Task ${n}` }))
    const w = overview(boardOf(tasks))
    expect(w.get(card('tasks')).findAll('li')).toHaveLength(3)
    const all = w.get('[data-testid="btn-project-overview-tasks-all"]')
    expect(all.text()).toBe('All 4')
    await all.trigger('click')
    expect(w.emitted('open')).toEqual([['tasks', 'tab']])
  })

  it('leads from the next dates to the calendar', async () => {
    const w = overview(boardOf([boardItem({ id: id(1), kind: 'date', startAt: '2026-12-24' })]))
    await w.get('[data-testid="btn-project-overview-dates-all"]').trigger('click')
    expect(w.emitted('open')).toEqual([['calendar', 'tab']])
  })

  it('ticks a task, answers a proposal and removes a cost through the board', async () => {
    const task = boardItem({ id: id(1) })
    const proposed = boardItem({ id: id(2), title: 'Proposed', state: 'proposed' })
    const cost = boardItem({ id: id(3), kind: 'cost', title: 'Tiles', amount: '80.00' as never })
    const board = boardOf([task, proposed, cost])
    const w = overview(board)

    await w.get(`${row(1)} [data-testid="input-project-item-done"]`).setValue(true)
    expect(board.setDone).toHaveBeenCalledWith(task, true)
    await w.get(`${card('confirm')} [data-testid="btn-project-item-add"]`).trigger('click')
    expect(board.answer).toHaveBeenCalledWith(proposed, true)
    await w.get(`${row(3)} [data-testid="btn-project-item-remove"]`).trigger('click')
    expect(board.remove).toHaveBeenCalledWith(cost)
    await flushPromises()
  })

  it('shows a cost with its amount, an estimate as "about", a paid one as paid', () => {
    const w = overview(
      boardOf([
        boardItem({
          id: id(1),
          kind: 'cost',
          title: 'Deposit',
          amount: '500.00' as never,
          state: 'done',
        }),
        boardItem({
          id: id(2),
          kind: 'cost',
          title: 'Tiles',
          amount: '1200.00' as never,
          estimated: true,
        }),
      ])
    )
    expect(w.get(card('costs')).get('h3').text()).toBe('Costs · 2')
    expect(w.get(`${row(1)} [data-testid="text-project-item-amount"]`).text()).toBe('€500.00')
    expect(w.get(row(1)).text()).toContain('Paid')
    expect(w.get(`${row(2)} [data-testid="text-project-item-amount"]`).text()).toBe(
      'about €1,200.00'
    )
    expect(w.get(row(2)).find('[data-testid="input-project-item-done"]').exists()).toBe(false)
  })

  it('has the currency of the costs under whatever it shows, also before a cost is there or confirmed', () => {
    const line = '[data-testid="line-project-currency"]'
    const proposed = boardItem({ id: id(1), kind: 'cost', title: 'Offer', state: 'proposed' })

    for (const items of [
      [],
      [proposed],
      [boardItem({ id: id(2), kind: 'cost', title: 'Tiles' })],
    ]) {
      const w = overview(boardOf(items))

      expect(w.get(line).text()).toContain('Currency of the costs')
      expect(w.get(line).getComponent({ name: 'ProjectCurrencySelect' }).props()).toEqual({
        projectId: PROJECT,
        currency: 'EUR',
      })
      expect(w.find(`${card('costs')} ${line}`).exists()).toBe(false)
      w.unmount()
    }
  })

  it('has no currency to pick while the board is not there', () => {
    for (const board of [boardOf([], { loading: true }), boardOf([], { failed: true })]) {
      const w = overview(board)
      expect(w.find('[data-testid="line-project-currency"]').exists()).toBe(false)
      w.unmount()
    }
  })

  it('shows a decision with its reason and nothing to tick', () => {
    const w = overview(
      boardOf([
        boardItem({
          id: id(1),
          kind: 'decision',
          state: 'done',
          title: 'Steinwerk',
          detail: 'Cheapest offer',
        }),
      ])
    )
    const decision = w.get(`${card('decisions')} ${row(1)}`)
    expect(decision.text()).toContain('Steinwerk')
    expect(decision.text()).toContain('Cheapest offer')
    expect(decision.find('[data-testid="input-project-item-done"]').exists()).toBe(false)
    expect(decision.get('[data-testid="text-project-item-title"]').classes()).not.toContain(
      'line-through'
    )
  })

  it('groups what waits by its source and answers a whole source, hidden entries included', async () => {
    const offer = { id: 7, name: 'Offer.pdf' }
    const read = [1, 2, 3, 4, 5, 6].map((n) =>
      boardItem({
        id: id(n),
        kind: n === 6 ? 'note' : 'task',
        title: `Read ${n}`,
        state: 'proposed',
        sourceKind: 'file',
        sourceFile: offer,
      })
    )
    const said = boardItem({ id: id(9), title: 'Said', state: 'proposed' })
    const board = boardOf([...read, said])
    board.answerAll.mockImplementation(async (items) => {
      board.items.value = board.items.value.filter((item) => !items.includes(item))
    })
    const w = overview(board)

    expect(w.get(`${card('confirm')} h3`).text()).toBe('To confirm · 7')
    const group = w.get('[data-testid="group-project-confirm-file-7"]')
    expect(group.findAll('li')).toHaveLength(5)
    // The heading names the file, so the rows do not repeat it.
    expect(group.find('[data-testid="btn-project-item-file"]').exists()).toBe(false)
    await group.get('[data-testid="btn-project-confirm-file"]').trigger('click')
    expect(w.emitted('openFile')).toEqual([[7]])
    await group.get('[data-testid="btn-project-confirm-more"]').trigger('click')
    expect(group.text()).toContain('Note for the AI')

    const chat = w.get('[data-testid="group-project-confirm-chat"]')
    expect(chat.text()).toContain('From the chat')
    expect(chat.find('[data-testid="btn-project-confirm-reject-all"]').exists()).toBe(false)

    const add = group.get('[data-testid="btn-project-confirm-add-all"]')
    expect(add.text()).toBe('Add all 6')
    const reject = group.get('[data-testid="btn-project-confirm-reject-all"]')
    ;(reject.element as HTMLElement).focus()
    await reject.trigger('click')
    await flushPromises()
    expect(board.answerAll).toHaveBeenCalledExactlyOnceWith(read, false)
    expect(w.find('[data-testid="group-project-confirm-file-7"]').exists()).toBe(false)
    expect(document.activeElement).toBe(w.element)
  })

  const waitsAs = {
    new: { state: 'proposed' },
    change: { proposedChange: { startAt: '2027-01-08' } },
    removal: { proposedChange: { state: 'dropped' } },
    done: { proposedChange: { state: 'done' } },
  } satisfies Record<string, Partial<BoardItem>>

  it.each<[string, Array<keyof typeof waitsAs>]>([
    ['Add all 2', ['new', 'new']],
    ['Remove all 2', ['removal', 'removal']],
    ['Accept all 2', ['change', 'done']],
    ['Accept all 2', ['new', 'removal']],
    ['Accept all 3', ['new', 'change', 'removal']],
  ])('says "%s" for the yes to all of %j', (label, kinds) => {
    const w = overview(boardOf(kinds.map((kind, n) => boardItem({ id: id(n), ...waitsAs[kind] }))))

    expect(w.get('[data-testid="btn-project-confirm-add-all"]').text()).toBe(label)
    expect(w.get('[data-testid="btn-project-confirm-reject-all"]').text()).toBe(
      `Reject all ${kinds.length}`
    )
  })

  it('starts a long list short and opens the rest on request', async () => {
    const costs = [1, 2, 3, 4, 5, 6, 7].map((n) =>
      boardItem({ id: id(n), kind: 'cost', title: `Cost ${n}`, amount: '1.00' as never })
    )
    const w = overview(boardOf(costs))
    expect(w.get(card('costs')).findAll('li')).toHaveLength(5)
    const more = w.get('[data-testid="btn-project-overview-costs-more"]')
    expect(more.text()).toBe('Show all 7')
    expect(more.attributes('aria-expanded')).toBe('false')
    await more.trigger('click')
    expect(w.get(card('costs')).findAll('li')).toHaveLength(7)
    expect(more.text()).toBe('Show fewer')
    expect(more.attributes('aria-expanded')).toBe('true')
  })

  it('hands the keyboard to the neighbouring item of the card when an item leaves', async () => {
    const tiles = boardItem({ id: id(1), kind: 'cost', title: 'Tiles', amount: '80.00' as never })
    const movers = boardItem({
      id: id(3),
      kind: 'cost',
      title: 'Movers',
      amount: '300.00' as never,
    })
    const board = boardOf([tiles, movers, boardItem({ id: id(2) })])
    board.remove.mockImplementation(async (item) => {
      board.items.value = board.items.value.filter((other) => other.id !== item.id)
    })
    const w = overview(board)
    const remove = w.get(`${row(1)} [data-testid="btn-project-item-remove"]`)
    ;(remove.element as HTMLElement).focus()
    await remove.trigger('click')
    await flushPromises()
    expect(w.find(row(1)).exists()).toBe(false)
    expect(document.activeElement?.closest(row(3))).not.toBe(null)
    expect(document.activeElement?.getAttribute('data-testid')).toBe('btn-project-item-remove')
  })

  it('does not put the keyboard on the cross of a proposal that was accepted', async () => {
    const proposal = boardItem({ id: id(1), kind: 'decision', title: 'Oak', state: 'proposed' })
    const board = boardOf([proposal])
    board.answer.mockImplementation(async (item) => {
      board.items.value = board.items.value.map((other) =>
        other.id === item.id ? { ...other, state: 'done' as const } : other
      )
    })
    const w = overview(board)
    const add = w.get(`${row(1)} [data-testid="btn-project-item-add"]`)
    ;(add.element as HTMLElement).focus()
    await add.trigger('click')
    await flushPromises()
    expect(w.get(card('decisions')).find(row(1)).exists()).toBe(true)
    expect(document.activeElement).toBe(w.element)
  })

  it('never hands the keyboard to an item of another card', async () => {
    const cost = boardItem({ id: id(1), kind: 'cost', title: 'Tiles', amount: '80.00' as never })
    const board = boardOf([cost, boardItem({ id: id(2) })])
    board.remove.mockImplementation(async (item) => {
      board.items.value = board.items.value.filter((other) => other.id !== item.id)
    })
    const w = overview(board)
    const remove = w.get(`${row(1)} [data-testid="btn-project-item-remove"]`)
    ;(remove.element as HTMLElement).focus()
    await remove.trigger('click')
    await flushPromises()
    expect(w.find(card('costs')).exists()).toBe(false)
    expect(document.activeElement).toBe(w.element)
  })

  it('keeps the keyboard on the page when the last item leaves', async () => {
    const board = boardOf([boardItem({ id: id(1) })])
    board.remove.mockImplementation(async (item) => {
      board.items.value = board.items.value.filter((other) => other.id !== item.id)
    })
    const w = overview(board)
    const remove = w.get(`${row(1)} [data-testid="btn-project-item-remove"]`)
    ;(remove.element as HTMLElement).focus()
    await remove.trigger('click')
    await flushPromises()
    expect(w.find(row(1)).exists()).toBe(false)
    expect(w.element.contains(document.activeElement)).toBe(true)
  })
})
