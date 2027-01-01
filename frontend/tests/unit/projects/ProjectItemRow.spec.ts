import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import ProjectItemRow from '@/components/projects/ProjectItemRow.vue'
import type { BoardItem } from '@/services/api/projectBoardApi'
import { boardItem, englishI18n } from './fixtures'

function row(
  item: BoardItem,
  props: {
    busy?: boolean
    late?: boolean
    currency?: string | null
    downloadable?: boolean
    underSource?: boolean
    onlyMine?: boolean
  } = {}
) {
  return mount(ProjectItemRow, {
    props: { item, ...props },
    global: { plugins: [englishI18n()], stubs: { teleport: true } },
  })
}

const MENU = '[data-testid="btn-project-item-menu"]'
const TICK = '[data-testid="input-project-item-done"]'
const DUE = '[data-testid="text-project-item-due"]'

describe('a row of the project board', () => {
  // A row names the year only for a day in another year, so the tests have a day of their own.
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date(2026, 11, 21, 14, 0))
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('ticks an open task and names it for a screen reader', async () => {
    const w = row(boardItem())
    const tick = w.get(TICK)

    expect((tick.element as HTMLInputElement).checked).toBe(false)
    expect(tick.attributes('aria-label')).toBe('“Buy a rake” is done')
    await tick.trigger('change')

    expect(w.emitted('done')).toEqual([[true]])
  })

  it('shows a finished task ticked and struck through, and opens it again', async () => {
    const w = row(boardItem({ state: 'done' }))

    expect((w.get(TICK).element as HTMLInputElement).checked).toBe(true)
    expect(w.get('[data-testid="text-project-item-title"]').classes()).toContain('line-through')
    await w.get(TICK).trigger('change')

    expect(w.emitted('done')).toEqual([[false]])
  })

  it('says that only the person sees it, and offers to show it to everyone', async () => {
    const w = row(boardItem(), { onlyMine: true })
    expect(w.get('[data-testid="text-project-only-you"]').text()).toContain('Only you see this')
    const show = w.get('[data-testid="btn-project-show-to-all"]')
    expect(show.attributes('aria-label')).toBe('Show to everyone: Buy a rake')
    await show.trigger('click')
    expect(w.emitted('show')).toHaveLength(1)
    expect(row(boardItem()).find('[data-testid="text-project-only-you"]').exists()).toBe(false)
  })

  it('names the file an item was read from and opens it', async () => {
    const w = row(boardItem({ state: 'proposed', sourceFile: { id: 7, name: 'Offer.pdf' } }))
    const source = w.get('[data-testid="btn-project-item-file"]')

    expect(source.text()).toBe('From “Offer.pdf”')
    await source.trigger('click')

    expect(w.emitted('openFile')).toEqual([[7]])
    expect(row(boardItem()).find('[data-testid="btn-project-item-file"]').exists()).toBe(false)
  })

  it('shows the day of a task, and its time of day when it has one', () => {
    expect(
      row(boardItem({ dueAt: '2026-12-24' }))
        .get(DUE)
        .text()
    ).toBe('Thu, Dec 24')
    const timed = new Date(2026, 11, 24, 9, 30).toISOString()
    expect(
      row(boardItem({ dueAt: timed, allDay: false }))
        .get(DUE)
        .text()
    ).toBe('Thu, Dec 24, 09:30 AM')
  })

  it('marks the day of an overdue task', () => {
    const w = row(boardItem({ dueAt: '2026-12-01' }), { late: true })
    expect(w.get(DUE).classes()).toContain('text-red-600')
  })

  it('says who a task waits on and whom to ask', () => {
    const w = row(boardItem({ waitingSince: '2026-12-01T09:00:00+00:00', contact: 'Mr Vogt' }))
    expect(w.text()).toContain('Waiting on others · Mr Vogt')
  })

  it('offers Add for a task the AI proposed, and no tick', async () => {
    const w = row(boardItem({ state: 'proposed' }))

    expect(w.find(TICK).exists()).toBe(false)
    await w.get('[data-testid="btn-project-item-add"]').trigger('click')
    const reject = w.get('[data-testid="btn-project-item-remove"]')
    expect(reject.attributes('aria-label')).toBe('Do not add “Buy a rake”')
    await reject.trigger('click')

    expect(w.emitted('answer')).toEqual([[true], [false]])

    expect(
      row(boardItem({ proposedChange: { dueAt: '2026-12-22T10:00:00' } }))
        .get('[data-testid="text-project-item-proposal"]')
        .text()
    ).toContain('Proposed change: Tue, Dec 22, 10:00 AM.')
    expect(w.emitted('remove')).toBeUndefined()
  })

  it('removes an item that is on the board', async () => {
    const w = row(boardItem())
    const remove = w.get('[data-testid="btn-project-item-remove"]')

    expect(remove.attributes('aria-label')).toBe('Remove “Buy a rake”')
    await remove.trigger('click')

    expect(w.emitted('remove')).toHaveLength(1)
  })

  it('asks about a change the AI proposed to the item', async () => {
    const w = row(boardItem({ proposedChange: { dueAt: '2026-12-22' } }))

    expect(w.get('[data-testid="text-project-item-proposal"]').text()).toContain(
      'Proposed change: Tue, Dec 22.'
    )
    await w.get('[data-testid="btn-project-item-yes"]').trigger('click')
    await w.get('[data-testid="btn-project-item-no"]').trigger('click')

    expect(w.emitted('answer')).toEqual([[true], [false]])
  })

  it('names the file that asks for a change, which need not be the one the date came from', async () => {
    const date = boardItem({
      kind: 'date',
      sourceFile: { id: 7, name: 'invite.ics' },
      proposedChange: { title: 'Dinner' },
      proposedChangeFile: { id: 8, name: 'update.ics' },
    })
    const w = row(date)
    const asks = w.get('[data-testid="btn-project-item-change-file"]')

    expect(asks.text()).toBe('From “update.ics”')
    await asks.trigger('click')
    expect(w.emitted('openFile')).toEqual([[8]])

    // Under the heading that names it, and for a change from a chat, there is nothing to say.
    for (const other of [
      row(date, { underSource: true }),
      row({ ...date, proposedChangeFile: null }),
    ]) {
      expect(other.find('[data-testid="btn-project-item-change-file"]').exists()).toBe(false)
    }
  })

  it('words a proposed "done" and a change it has no words for', () => {
    const proposal = '[data-testid="text-project-item-proposal"]'
    expect(
      row(boardItem({ proposedChange: { state: 'done' } }))
        .get(proposal)
        .text()
    ).toContain('Proposed: mark as done.')
    expect(
      row(boardItem({ kind: 'date', proposedChange: { state: 'dropped' } }))
        .get(proposal)
        .text()
    ).toContain('Proposed: remove, the date was cancelled.')
    expect(
      row(boardItem({ proposedChange: { contact: 'x' } }))
        .get(proposal)
        .text()
    ).toContain('A change is proposed.')
  })

  it('shows a date with its day and its time, and nothing to tick', () => {
    const w = row(
      boardItem({
        kind: 'date',
        title: 'Notary',
        allDay: false,
        startAt: new Date(2026, 11, 24, 10, 0).toISOString(),
        endAt: new Date(2026, 11, 24, 11, 0).toISOString(),
        contact: 'Dr. Weiss',
      })
    )

    expect(w.find(TICK).exists()).toBe(false)
    expect(w.get('[data-testid="text-project-item-day"]').text()).toBe('Thu, Dec 24')
    expect(w.text()).toContain('10:00 AM–11:00 AM · Dr. Weiss')
  })

  it('names the year of a day in another year', () => {
    const w = row(boardItem({ kind: 'date', startAt: '2027-01-07' }))

    expect(w.get('[data-testid="text-project-item-day"]').text()).toBe('Thu, Jan 7, 2027')
  })

  it('says when a date takes the whole day, runs over days or repeats', () => {
    const day = { kind: 'date' as const, startAt: '2026-12-24' }
    expect(row(boardItem(day)).text()).toContain('All day')
    expect(row(boardItem({ ...day, endAt: '2026-12-26' })).text()).toContain('until Sat, Dec 26')
    expect(row(boardItem({ ...day, rrule: 'FREQ=WEEKLY' })).text()).toContain('Every week')
  })

  it('shows a repeating date at its next time, not at its first', () => {
    const w = row(
      boardItem({
        kind: 'date',
        allDay: false,
        startAt: new Date(2026, 11, 2, 18, 0).toISOString(),
        endAt: new Date(2026, 11, 2, 19, 0).toISOString(),
        rrule: 'FREQ=WEEKLY',
      })
    )

    expect(w.get('[data-testid="text-project-item-day"]').text()).toBe('Wed, Dec 23')
    expect(w.text()).toContain('06:00 PM–07:00 PM · Every week')
  })

  it('marks a proposed date as one to confirm', () => {
    const w = row(boardItem({ kind: 'date', startAt: '2026-12-24', state: 'proposed' }))
    expect(w.text()).toContain('To confirm')
    expect(w.find('[data-testid="btn-project-item-add"]').exists()).toBe(true)
  })

  it('shows a cost with its amount and a decision with its day, neither to tick', () => {
    const cost = row(boardItem({ kind: 'cost', title: 'Tiles', amount: '80.00' as never }), {
      currency: 'EUR',
    })
    expect(cost.get('[data-testid="text-project-item-amount"]').text()).toBe('€80.00')
    const other = row(
      boardItem({ kind: 'cost', title: 'Licence', amount: '500.00' as never, currency: 'USD' }),
      { currency: 'EUR' }
    )
    expect(other.get('[data-testid="text-project-item-amount"]').text()).toBe('$500.00')
    expect(cost.find(TICK).exists()).toBe(false)
    expect(cost.text()).not.toContain('Paid')

    const decision = row(boardItem({ kind: 'decision', state: 'done', title: 'Oak' }))
    expect(decision.find(TICK).exists()).toBe(false)
    expect(decision.find('[data-testid="text-project-item-amount"]').exists()).toBe(false)
    expect(decision.text()).toContain('Dec 1')
  })

  it('shows where a date takes place', () => {
    const w = row(boardItem({ kind: 'date', startAt: '2026-12-24', place: 'Room 1' }))
    expect(w.text()).toContain('All day · Room 1')
  })

  it('shows a place and a contact that say the same, also after the date changed', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
    const same = { kind: 'date', place: 'Gasthaus Krone', contact: 'Gasthaus Krone' } as const
    const w = row(boardItem({ ...same, startAt: '2026-12-24', state: 'proposed' }))
    expect(w.text()).toContain('All day · Gasthaus Krone · Gasthaus Krone · To confirm')

    await w.setProps({
      item: boardItem({ ...same, startAt: '2026-12-24', endAt: '2026-12-26' }),
    })
    expect(w.text()).toContain(' · Gasthaus Krone · Gasthaus Krone')
    expect(warn.mock.calls.flat().join(' ')).not.toContain('Duplicate keys')
    warn.mockRestore()
  })

  it('shows a date of a server that names no place', () => {
    const old = boardItem({ kind: 'date', startAt: '2026-12-24' })
    delete old.place
    expect(row(old).text()).toContain('All day')
  })

  it('offers a date as a calendar file in its menu', async () => {
    const w = row(boardItem({ kind: 'date', startAt: '2026-12-24' }), { downloadable: true })
    expect(w.get(MENU).attributes('aria-label')).toContain('Buy a rake')
    await w.get(MENU).trigger('click')
    const entry = w.get('[data-testid="btn-project-item-download"]')
    expect(entry.text()).toBe('Download as calendar file')
    const hint = w.get('[data-testid="text-project-item-download-hint"]')
    expect(hint.text()).toBe('With its title, time, place, details and contact.')
    expect(entry.attributes('aria-describedby')).toBe(hint.attributes('id'))
    await entry.trigger('click')

    expect(w.emitted('download')).toHaveLength(1)
    expect(w.find('[data-testid="btn-project-item-download"]').exists()).toBe(false)
  })

  it('offers no calendar file for a task, a proposal, or while they are off', () => {
    const date = { kind: 'date', startAt: '2026-12-24' } as const
    expect(row(boardItem(), { downloadable: true }).find(MENU).exists()).toBe(false)
    expect(
      row(boardItem({ ...date, state: 'proposed' }), { downloadable: true })
        .find(MENU)
        .exists()
    ).toBe(false)
    expect(row(boardItem(date)).find(MENU).exists()).toBe(false)
  })

  it('takes no click while the item waits for the server', () => {
    const w = row(boardItem(), { busy: true })
    expect(w.get(TICK).attributes('disabled')).toBeDefined()
    expect(w.get('[data-testid="btn-project-item-remove"]').attributes('disabled')).toBeDefined()
  })
})
