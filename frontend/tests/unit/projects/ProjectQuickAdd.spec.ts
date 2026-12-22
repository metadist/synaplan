import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { computed, ref } from 'vue'
import ProjectQuickAdd from '@/components/projects/ProjectQuickAdd.vue'
import type { QuickAddKind, QuickAddLine } from '@/composables/useProjectQuickAdd'
import { boardItem, englishI18n } from './fixtures'

const INPUT = '[data-testid="input-project-quick"]'
const BUTTON = '[data-testid="btn-project-quick-add"]'
const STATUS = '[data-testid="text-project-quick-status"]'
const PROBLEM = '[data-testid="text-project-quick-problem"]'

function mountLine(state: Partial<QuickAddLine> = {}, kind: QuickAddKind = 'task') {
  const empty = { text: '', adding: false, problem: null, added: [], asTyped: false }
  const lines = ref<Record<QuickAddKind, QuickAddLine>>({
    task: { ...empty, ...state },
    date: { ...empty, ...state },
  })
  const submit = vi.fn(async () => [boardItem()])
  const forget = (of: QuickAddKind) =>
    Object.assign(lines.value[of], { problem: null, added: [], asTyped: false })
  const w = mount(ProjectQuickAdd, {
    props: { kind, quick: { lines: computed(() => lines.value), submit, forget } },
    global: { plugins: [englishI18n()] },
    attachTo: document.body,
  })
  return { w, lines, submit }
}

describe('the line that adds a task or a date', () => {
  it('names itself, and adds only when something is typed', async () => {
    const { w, submit } = mountLine()
    expect(w.get(INPUT).attributes('aria-label')).toBe('Add a task')
    expect(w.get(BUTTON).attributes('disabled')).toBeDefined()

    await w.get(INPUT).setValue('Buy milk')
    expect(w.get(BUTTON).attributes('disabled')).toBeUndefined()
    await w.get('form').trigger('submit')
    await flushPromises()

    expect(submit).toHaveBeenCalledExactlyOnceWith('task')
    expect(w.emitted('added')).toHaveLength(1)
    expect(document.activeElement).toBe(w.get(INPUT).element)
    w.unmount()
  })

  it('holds the line still while it is added', () => {
    const { w } = mountLine({ text: 'Buy milk', adding: true })
    expect(w.get(INPUT).attributes('readonly')).toBeDefined()
    expect(w.get(BUTTON).attributes('disabled')).toBeDefined()
    expect(w.get(STATUS).text()).toBe('Adding …')
    w.unmount()
  })

  it('says what the line became, with day, time and rhythm', () => {
    const startAt = new Date(2030, 0, 15, 10, 30).toISOString()
    const { w } = mountLine(
      {
        added: [
          boardItem({
            kind: 'date',
            title: 'Yoga',
            startAt,
            allDay: false,
            rrule: 'FREQ=WEEKLY',
          }),
          boardItem({ id: 'b', kind: 'date', title: 'Notary', startAt: '2030-01-16' }),
        ],
      },
      'date'
    )
    const text = w.get(STATUS).text()
    expect(text).toMatch(/^Added: Yoga, Tue, Jan 15, 2030, 10:30.AM, Every week · Notary, Wed/)
    w.unmount()
  })

  it('says until when a date of several days runs', () => {
    const fair = boardItem({
      kind: 'date',
      title: 'Fair',
      startAt: '2030-03-04',
      endAt: '2030-03-06',
    })
    const { w } = mountLine({ added: [fair] }, 'date')
    expect(w.get(STATUS).text()).toBe('Added: Fair, Mon, Mar 4, 2030, until Wed, Mar 6, 2030')
    w.unmount()
  })

  it('says when a task was taken as typed', () => {
    const { w } = mountLine({ added: [boardItem({ title: 'Call Anna Friday' })], asTyped: true })
    expect(w.get(STATUS).text()).toBe('Added as typed: Call Anna Friday')
    w.unmount()
  })

  it('ties the problem to the field, and drops it with the next words', async () => {
    const { w, lines } = mountLine({ text: 'Notary', problem: 'dayMissing' }, 'date')
    const problem = w.get(PROBLEM)
    expect(problem.text()).toContain('A date needs a day')
    expect(w.get(INPUT).attributes('aria-describedby')).toBe(problem.attributes('id'))

    await w.get(INPUT).setValue('Notary on Friday')
    expect(w.find(PROBLEM).exists()).toBe(false)
    expect(lines.value.date).toMatchObject({ text: 'Notary on Friday', problem: null })
    w.unmount()
  })
})
