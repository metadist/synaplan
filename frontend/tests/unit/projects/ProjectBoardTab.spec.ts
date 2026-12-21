import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { computed, ref } from 'vue'
import ProjectBoardTab from '@/components/projects/ProjectBoardTab.vue'
import type { ProjectItems } from '@/composables/useProjectItems'
import type { BoardItem } from '@/services/api/projectBoardApi'
import { boardItem, englishI18n } from './fixtures'

function boardOf(items: BoardItem[], state: { loading?: boolean; failed?: boolean } = {}) {
  const list = ref(items)
  return {
    items: list,
    loading: ref(state.loading ?? false),
    failed: ref(state.failed ?? false),
    busy: ref(new Set<string>()),
    openTasks: computed(() => list.value.length),
    load: vi.fn(async () => undefined),
    setDone: vi.fn<ProjectItems['setDone']>(async () => undefined),
    answer: vi.fn<ProjectItems['answer']>(async () => undefined),
    remove: vi.fn<ProjectItems['remove']>(async () => undefined),
  } satisfies ProjectItems
}

function tab(kind: 'task' | 'date', board: ProjectItems) {
  return mount(ProjectBoardTab, {
    props: { kind, board },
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
      props: { kind: 'task', board },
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

  it('moves the focus to the filter when the focused item is gone', async () => {
    const board = boardOf(tasks)
    board.remove.mockImplementation(async (item: BoardItem) => {
      board.items.value = board.items.value.filter((other) => other.id !== item.id)
    })
    const w = mount(ProjectBoardTab, {
      props: { kind: 'task', board },
      global: { plugins: [englishI18n()] },
      attachTo: document.body,
    })
    const cross = w.get(`${group('overdue')} [data-testid="btn-project-item-remove"]`)
    ;(cross.element as HTMLElement).focus()
    await cross.trigger('click')
    await vi.waitFor(() =>
      expect(document.activeElement?.getAttribute('data-testid')).toBe(
        'btn-project-items-filter-all'
      )
    )
    w.unmount()
  })

  it('passes a tick, an answer and a removal on with their item', async () => {
    const board = boardOf(tasks)
    const w = tab('task', board)
    const late = w.get('[data-testid="item-project-board-late"]')

    await late.get('[data-testid="input-project-item-done"]').trigger('change')
    await late.get('[data-testid="btn-project-item-remove"]').trigger('click')

    expect(board.setDone).toHaveBeenCalledExactlyOnceWith(tasks[0], true)
    expect(board.remove).toHaveBeenCalledExactlyOnceWith(tasks[0])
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
    ).toContain('Mention an appointment in the chat')
  })

  it('shows that it loads, and offers to try again when it failed', async () => {
    expect(tab('task', boardOf([], { loading: true })).text()).toContain('Loading')

    const board = boardOf([], { failed: true })
    const w = tab('task', board)
    expect(w.get('[role="alert"]').text()).toBe('The list could not be loaded.')
    await w.get('[data-testid="btn-project-items-retry"]').trigger('click')
    expect(board.load).toHaveBeenCalledOnce()
  })
})
