import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { computed, nextTick, ref } from 'vue'
import ProjectBoardTab from '@/components/projects/ProjectBoardTab.vue'
import type { ItemsRest } from '@/composables/useProjectItemList'
import type { ProjectItems } from '@/composables/useProjectItems'
import type { ProjectQuickAdd } from '@/composables/useProjectQuickAdd'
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

/** The line to add with; submitting it puts these items on the board. */
function quickOf(board?: ReturnType<typeof boardOf>, created: BoardItem[] = []): ProjectQuickAdd {
  const line = () => ({
    text: 'typed',
    adding: false,
    problem: null,
    added: [] as BoardItem[],
    asTyped: false,
  })
  const lines = ref({ task: line(), date: line() })
  return {
    lines: computed(() => lines.value),
    submit: vi.fn(async () => {
      if (board) board.items.value = [...board.items.value, ...created]
      return created
    }),
    forget: vi.fn(),
  }
}

function tab(kind: 'task' | 'date', board: ProjectItems, quick = quickOf()) {
  return mount(ProjectBoardTab, {
    props: { kind, board, quick },
    global: { plugins: [englishI18n()] },
  })
}

const group = (key: string) => `[data-testid="group-project-items-${key}"]`
const filter = (key: string) => `[data-testid="btn-project-items-filter-${key}"]`

describe('the Tasks and Calendar tabs of a project', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date(2026, 11, 21, 14, 0))
  })
  afterEach(() => vi.useRealTimers())

  const tasks = [
    boardItem({ id: 'late', title: 'Call the bank', dueAt: '2026-12-18' }),
    boardItem({ id: 'soon', title: 'Send the extract', dueAt: '2026-12-23' }),
    boardItem({ id: 'finished', title: 'Measure the niche', state: 'done' }),
    boardItem({ id: 'notary', kind: 'date', title: 'Notary', startAt: '2026-12-24' }),
  ]

  it('lists the tasks in groups with their count, and no date', () => {
    const w = tab('task', boardOf(tasks))

    expect(w.get(group('overdue')).text()).toContain('Overdue · 1')
    expect(w.get(group('overdue')).text()).toContain('Call the bank')
    expect(w.get(group('week')).text()).toContain('Send the extract')
    expect(w.get(group('done')).text()).toContain('Measure the niche')
    expect(w.text()).not.toContain('Notary')
  })

  it('shows only the open tasks, or only what is done', async () => {
    const w = tab('task', boardOf(tasks))

    await w.get(filter('open')).trigger('click')
    expect(w.find(group('done')).exists()).toBe(false)
    expect(w.get(filter('open')).attributes('aria-pressed')).toBe('true')

    await w.get(filter('done')).trigger('click')
    expect(w.find(group('overdue')).exists()).toBe(false)
    expect(w.get(group('done')).text()).toContain('Measure the niche')
  })

  it('says so when a view holds nothing', async () => {
    const w = tab('task', boardOf([tasks[0]]))
    await w.get(filter('done')).trigger('click')
    expect(w.get('[data-testid="text-project-items-none"]').text()).toBe('Nothing in this view.')
  })

  it('keeps the focus on a task that moved to another group', async () => {
    const board = boardOf(tasks)
    board.setDone.mockImplementation(async (item: BoardItem) => {
      board.items.value = board.items.value.map((other) =>
        other.id === item.id ? { ...other, state: 'done' as const } : other
      )
    })
    const w = mount(ProjectBoardTab, {
      props: { kind: 'task', board, quick: quickOf() },
      global: { plugins: [englishI18n()] },
      attachTo: document.body,
    })
    const box = w.get(`${group('overdue')} [data-testid="input-project-item-done"]`)
    ;(box.element as HTMLElement).focus()
    await box.setValue(true)
    await vi.waitFor(() =>
      expect(document.activeElement?.closest('[data-testid="item-project-board-late"]')).not.toBe(
        null
      )
    )
    expect(document.activeElement?.getAttribute('data-testid')).toBe('input-project-item-done')
    expect(w.find(group('overdue')).exists()).toBe(false)
    w.unmount()
  })

  it('moves the focus to the next item when the focused one is gone', async () => {
    const board = boardOf(tasks)
    board.remove.mockImplementation(async (item: BoardItem) => {
      board.items.value = board.items.value.filter((other) => other.id !== item.id)
    })
    const w = mount(ProjectBoardTab, {
      props: { kind: 'task', board, quick: quickOf() },
      global: { plugins: [englishI18n()] },
      attachTo: document.body,
    })
    const cross = w.get(`${group('overdue')} [data-testid="btn-project-item-remove"]`)
    ;(cross.element as HTMLElement).focus()
    await cross.trigger('click')
    await vi.waitFor(() =>
      expect(document.activeElement?.closest('[data-testid="item-project-board-soon"]')).not.toBe(
        null
      )
    )
    expect(document.activeElement?.getAttribute('data-testid')).toBe('btn-project-item-remove')
    w.unmount()
  })

  it('moves the focus to the line to add with when no item is left', async () => {
    const board = boardOf(tasks.filter((task) => task.id === 'late'))
    board.remove.mockImplementation(async (item: BoardItem) => {
      board.items.value = board.items.value.filter((other) => other.id !== item.id)
    })
    const w = mount(ProjectBoardTab, {
      props: { kind: 'task', board, quick: quickOf() },
      global: { plugins: [englishI18n()] },
      attachTo: document.body,
    })
    const cross = w.get(`${group('overdue')} [data-testid="btn-project-item-remove"]`)
    ;(cross.element as HTMLElement).focus()
    await cross.trigger('click')
    await vi.waitFor(() =>
      expect(document.activeElement?.getAttribute('data-testid')).toBe('input-project-quick')
    )
    w.unmount()
  })

  it('passes a tick, an answer and a removal on with their item', async () => {
    const board = boardOf(tasks)
    const quick = quickOf()
    const w = tab('task', board, quick)
    const late = w.get('[data-testid="item-project-board-late"]')

    await late.get('[data-testid="input-project-item-done"]').trigger('change')
    await late.get('[data-testid="btn-project-item-remove"]').trigger('click')

    expect(board.setDone).toHaveBeenCalledExactlyOnceWith(tasks[0], true)
    expect(board.remove).toHaveBeenCalledExactlyOnceWith(tasks[0])
    // "Added: …" would still name it.
    expect(quick.forget).toHaveBeenCalledWith('task')
  })

  it('lists the dates that come and, on Past, the ones that are over', async () => {
    const dates = [
      boardItem({ id: 'notary', kind: 'date', title: 'Notary', startAt: '2026-12-24' }),
      boardItem({ id: 'keys', kind: 'date', title: 'Handover', startAt: '2027-01-15' }),
      boardItem({ id: 'visit', kind: 'date', title: 'First visit', startAt: '2026-11-03' }),
    ]
    const w = tab('date', boardOf(dates))

    expect(w.get(group('week')).text()).toContain('Next 7 days · 1')
    expect(w.get(group('2027-01')).text()).toContain('January 2027 · 1')
    expect(w.text()).not.toContain('First visit')

    await w.get(filter('past')).trigger('click')
    expect(w.get(group('2026-11')).text()).toContain('November 2026')
    expect(w.get(group('2026-11')).text()).toContain('First visit')
  })

  it('says what to do while the project has no task or no date', () => {
    const onlyDate = boardOf([tasks[3]])
    expect(tab('task', onlyDate).get('[data-testid="text-project-tasks-empty"]').text()).toContain(
      'No tasks yet'
    )
    expect(
      tab('date', boardOf([])).get('[data-testid="text-project-dates-empty"]').text()
    ).toContain('Write an appointment in the line above')
  })

  it('shows that it loads, and offers to try again when it failed', async () => {
    expect(tab('task', boardOf([], { loading: true })).text()).toContain('Loading')

    const board = boardOf([], { failed: true })
    const w = tab('task', board)
    expect(w.get('[role="alert"]').text()).toBe('The list could not be loaded.')
    await w.get('[data-testid="btn-project-items-retry"]').trigger('click')
    expect(board.load).toHaveBeenCalledOnce()
  })

  it('offers the line to add with while the project is empty, and not when the list failed', () => {
    const line = '[data-testid="input-project-quick"]'
    expect(tab('task', boardOf([])).find(line).exists()).toBe(true)
    expect(
      tab('task', boardOf([], { loading: true }))
        .find(line)
        .exists()
    ).toBe(true)
    expect(
      tab('task', boardOf([], { failed: true }))
        .find(line)
        .exists()
    ).toBe(false)
  })

  it('leaves a view that would hide what was just added', async () => {
    const board = boardOf(tasks)
    const added = boardItem({ id: 'new', title: 'Buy milk' })
    const w = tab('task', board, quickOf(board, [added]))
    await w.get(filter('done')).trigger('click')

    await w.get('form').trigger('submit')
    await flushPromises()

    expect(w.get(filter('all')).attributes('aria-pressed')).toBe('true')
    expect(w.text()).toContain('Buy milk')
  })

  it('keeps the view that shows it, and goes to Past for a date that is over', async () => {
    const board = boardOf(tasks)
    const w = tab('task', board, quickOf(board, [boardItem({ id: 'new', title: 'Buy milk' })]))
    await w.get(filter('open')).trigger('click')
    await w.get('form').trigger('submit')
    await flushPromises()
    expect(w.get(filter('open')).attributes('aria-pressed')).toBe('true')

    const dates = boardOf([tasks[3]])
    const past = boardItem({ id: 'old', kind: 'date', title: 'Visit', startAt: '2026-11-03' })
    const c = tab('date', dates, quickOf(dates, [past]))
    await c.get('form').trigger('submit')
    await flushPromises()
    expect(c.get(filter('past')).attributes('aria-pressed')).toBe('true')
    expect(c.text()).toContain('Visit')
  })
})

describe('a board tab of which a part is still missing', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date(2026, 11, 21, 14, 0))
  })
  afterEach(() => vi.useRealTimers())

  const REST = '[data-testid="text-project-items-rest"]'
  const late = boardItem({ id: 'late', title: 'Call the bank', dueAt: '2026-12-18' })
  const finished = boardItem({ id: 'finished', title: 'Measure the niche', state: 'done' })

  it('counts what is open, and the done tasks only once all of them are there', async () => {
    const board = boardOf([late, finished], { rest: 'loading' })
    const w = tab('task', board)

    expect(w.get(`${group('overdue')} h3`).text()).toBe('Overdue · 1')
    expect(w.get(`${group('done')} h3`).text()).toBe('Done')
    expect(w.get(REST).text()).toBe('Loading more entries …')
    expect(w.get(REST).attributes('role')).toBe('status')

    board.rest.value = null
    await nextTick()
    expect(w.get(`${group('done')} h3`).text()).toBe('Done · 1')
    expect(w.find(REST).exists()).toBe(false)
  })

  it('does not say that there is nothing while more may come', async () => {
    const none = tab('task', boardOf([], { rest: 'loading' }))
    expect(none.find('[data-testid="text-project-tasks-empty"]').exists()).toBe(false)
    expect(none.find('[data-testid="text-project-items-none"]').exists()).toBe(false)
    expect(none.find(REST).exists()).toBe(true)

    // What is open is all there: of that it can be said.
    await none.get(filter('open')).trigger('click')
    expect(none.find('[data-testid="text-project-items-none"]').exists()).toBe(true)
    expect(none.find(REST).exists()).toBe(false)
  })

  it('does the same on Past, while the dates that come are all there', async () => {
    const past = boardItem({ id: 'visit', kind: 'date', title: 'Visit', startAt: '2026-11-03' })
    const next = boardItem({ id: 'notary', kind: 'date', title: 'Notary', startAt: '2026-12-24' })
    const w = tab('date', boardOf([past, next], { rest: 'loading' }))
    expect(w.get(`${group('week')} h3`).text()).toBe('Next 7 days · 1')
    expect(w.find(REST).exists()).toBe(false)

    await w.get(filter('past')).trigger('click')
    expect(w.get(`${group('2026-11')} h3`).text()).toBe('November 2026')
    expect(w.find(REST).exists()).toBe(true)
  })

  it('says so when the rest did not come, and offers to try again', async () => {
    const board = boardOf([late], { rest: 'failed' })
    const w = tab('task', board)
    expect(w.text()).toContain('Call the bank')
    expect(w.get('[role="alert"]').text()).toBe('The other entries could not be loaded.')

    await w.get('[data-testid="btn-project-items-rest-retry"]').trigger('click')
    expect(board.load).toHaveBeenCalledOnce()
  })
})

describe('a board tab with a long group', () => {
  const many = Array.from({ length: 130 }, (_, i) =>
    boardItem({
      id: `t${i}`,
      title: `Task ${i}`,
      createdAt: `2026-12-01T09:${String(i % 60).padStart(2, '0')}:00+00:00`,
    })
  )
  const rows = '[data-testid^="item-project-board-"]'

  it('starts with a hundred rows under the full number', async () => {
    const w = tab('task', boardOf(many))
    expect(w.get(`${group('noDate')} h3`).text()).toContain('· 130')
    expect(w.findAll(rows)).toHaveLength(100)

    await w.get('[data-testid="btn-project-rows-all"]').trigger('click')
    expect(w.findAll(rows)).toHaveLength(130)
  })

  it('names no number of done tasks before all of them are there', () => {
    const done = many.map((item) => ({ ...item, state: 'done' as const }))
    const w = tab('task', boardOf(done, { rest: 'loading' }))
    expect(w.get('[data-testid="btn-project-rows-all"]').text()).toBe('Show all')
  })

  it('opens for a task that is no longer done, and the keyboard goes with it', async () => {
    const item = boardItem({
      id: 'back',
      title: 'Buy milk',
      state: 'done',
      createdAt: '2026-12-02T09:00:00+00:00',
    })
    const board = boardOf([...many, item])
    vi.mocked(board.setDone).mockImplementation(async () => {
      board.items.value = [...many, { ...item, state: 'open' }]
    })
    const w = mount(ProjectBoardTab, {
      props: { kind: 'task', board, quick: quickOf() },
      global: { plugins: [englishI18n()] },
      attachTo: document.body,
    })
    const box = (key: string) =>
      w.get<HTMLInputElement>(`${group(key)} [data-testid="item-project-board-back"] input`)

    box('done').element.focus()
    await box('done').setValue(false)
    await flushPromises()

    expect(document.activeElement).toBe(box('noDate').element)
    w.unmount()
  })

  it('opens for what was just added, which stands at its end', async () => {
    const board = boardOf(many)
    const added = boardItem({
      id: 'new',
      title: 'Buy milk',
      createdAt: '2026-12-02T09:00:00+00:00',
    })
    const w = tab('task', board, quickOf(board, [added]))

    await w.get('form').trigger('submit')
    await flushPromises()

    expect(w.find('[data-testid="item-project-board-new"]').exists()).toBe(true)
  })
})

describe('a board tab left open over midnight', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date(2026, 11, 21, 23, 59, 30))
  })
  afterEach(() => vi.useRealTimers())

  const day = (id: string) =>
    `[data-testid="item-project-board-${id}"] [data-testid="text-project-item-day"]`

  it('moves a repeating date to the new day and yesterday to Past', async () => {
    const w = tab(
      'date',
      boardOf([
        boardItem({
          id: 'standup',
          kind: 'date',
          title: 'Standup',
          startAt: '2026-11-02',
          rrule: 'FREQ=DAILY',
        }),
        boardItem({ id: 'viewing', kind: 'date', title: 'Viewing', startAt: '2026-12-21' }),
      ])
    )
    expect(w.get(day('standup')).text()).toBe('Mon, Dec 21')
    expect(w.text()).toContain('Viewing')

    vi.advanceTimersByTime(60_000)
    await nextTick()

    expect(w.get(day('standup')).text()).toBe('Tue, Dec 22')
    expect(w.text()).not.toContain('Viewing')
    await w.get(filter('past')).trigger('click')
    expect(w.text()).toContain('Viewing')
    w.unmount()
  })

  it('marks a task of yesterday as overdue and keeps the keyboard on it', async () => {
    const w = mount(ProjectBoardTab, {
      props: {
        kind: 'task',
        board: boardOf([
          boardItem({ id: 'rent', title: 'Pay rent', dueAt: '2026-12-21', allDay: true }),
        ]),
        quick: quickOf(),
      },
      global: { plugins: [englishI18n()] },
      attachTo: document.body,
    })
    expect(w.find(group('overdue')).exists()).toBe(false)
    const box = '[data-testid="item-project-board-rent"] [data-testid="input-project-item-done"]'
    w.get<HTMLInputElement>(box).element.focus()

    vi.advanceTimersByTime(60_000)
    await nextTick()
    await nextTick()

    expect(w.get(group('overdue')).text()).toContain('Pay rent')
    const at = document.activeElement
    expect(at?.getAttribute('data-testid')).toBe('input-project-item-done')
    expect(at?.closest('[data-testid="item-project-board-rent"]')).not.toBeNull()
    w.unmount()
  })

  it('offers the calendar subscription on the Calendar tab, and only with the switch', () => {
    const offered = (kind: 'task' | 'date', on: boolean) =>
      mount(ProjectBoardTab, {
        props: {
          kind,
          board: { ...boardOf([]), savesDates: computed(() => on) },
          quick: quickOf(),
          projectId: 'p1',
        },
        global: { plugins: [englishI18n()] },
      })
        .find('[data-testid="btn-project-calendar-feed"]')
        .exists()

    expect(offered('date', true)).toBe(true)
    expect(offered('date', false)).toBe(false)
    expect(offered('task', true)).toBe(false)
  })
})
