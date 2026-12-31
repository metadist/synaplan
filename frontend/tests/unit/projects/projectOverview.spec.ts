import { describe, expect, it } from 'vitest'
import { overviewOf, proposalSources } from '@/utils/projectOverview'
import { boardAmountText, proposedChangeText } from '@/utils/projectBoardText'
import { boardItem } from './fixtures'

const NOW = new Date(2026, 11, 21, 14, 0)
const id = (n: number) => `00000000-0000-4000-8000-${String(n).padStart(12, '0')}`
const titles = (items: Array<{ title: string }>) => items.map((item) => item.title)

describe('what the Overview shows of a board', () => {
  it('is empty without a task, date, cost or decision', () => {
    expect(overviewOf([], NOW).empty).toBe(true)
    const noteOnly = [boardItem({ kind: 'note', title: 'The gate code is 4711' })]
    expect(overviewOf(noteOnly, NOW).empty).toBe(true)
    const waiting = [boardItem({ kind: 'note', state: 'proposed' })]
    expect(overviewOf(waiting, NOW).empty).toBe(false)
    const dropped = [boardItem({ state: 'dropped' })]
    expect(overviewOf(dropped, NOW).empty).toBe(true)
  })

  it('says neither gone nor pasted of a file the reader cannot see', () => {
    const groups = proposalSources([
      boardItem({ id: 'a', state: 'proposed', sourceKind: 'file', sourceFileHidden: true }),
      boardItem({ id: 'b', proposedChange: { title: 'x' }, proposedChangeFileHidden: true }),
    ])
    expect(groups.map((group) => [group.from, group.items.length])).toEqual([['hiddenFile', 2]])
  })

  it('sorts what waits by file, by files that are gone, by pasted text and by the chats', () => {
    const offer = { id: 7, name: 'Offer.pdf' }
    const read = { state: 'proposed', sourceKind: 'file' } as const
    const groups = proposalSources([
      boardItem({ id: 'a', ...read, sourceFile: offer }),
      boardItem({ id: 'b', ...read, sourceFileGone: true }),
      boardItem({ id: 'f', ...read }),
      boardItem({ id: 'c', state: 'proposed' }),
      // On the board since long: the change was proposed in a chat.
      boardItem({ id: 'd', sourceKind: 'file', sourceFile: offer, proposedChange: { title: 'x' } }),
      boardItem({ id: 'e', ...read, sourceFile: offer }),
      // The same, but a calendar file proposed it, and one that has left the project.
      boardItem({ id: 'g', proposedChange: { title: 'x' }, proposedChangeFile: offer }),
      boardItem({ id: 'h', proposedChange: { title: 'x' }, proposedChangeFileGone: true }),
    ])
    expect(groups.map((group) => [group.key, group.items.map((item) => item.id)])).toEqual([
      ['file-7', ['a', 'e', 'g']],
      ['goneFile', ['b', 'h']],
      ['pasted', ['f']],
      ['chat', ['c', 'd']],
    ])
  })

  it('takes a change as one from a chat when the server does not name what proposed it', () => {
    const old = boardItem({ id: 'a', proposedChange: { title: 'x' } })
    delete old.proposedChangeFile
    delete old.proposedChangeFileGone
    expect(proposalSources([old])).toEqual([
      { key: 'chat', file: null, from: 'chat', items: [old] },
    ])
  })

  it('is not empty when everything is done', () => {
    const view = overviewOf([boardItem({ state: 'done' })], NOW)
    expect(view.empty).toBe(false)
    expect(view.nextTasks).toEqual([])
    expect([view.doneTasks, view.openTasks]).toEqual([1, 0])
  })

  it('names the three open tasks the Tasks tab lists first, the overdue one marked', () => {
    const view = overviewOf(
      [
        boardItem({ id: id(1), title: 'No day' }),
        boardItem({ id: id(2), title: 'Later', dueAt: '2027-02-01', allDay: true }),
        boardItem({ id: id(3), title: 'This week', dueAt: '2026-12-23', allDay: true }),
        boardItem({ id: id(4), title: 'Late', dueAt: '2026-12-18', allDay: true }),
        boardItem({ id: id(5), title: 'Done', state: 'done' }),
      ],
      NOW
    )
    expect(titles(view.nextTasks)).toEqual(['Late', 'This week', 'Later'])
    expect([...view.overdue]).toEqual([id(4)])
    expect([view.openTasks, view.doneTasks]).toEqual([4, 1])
  })

  it('names the dates that take place next, a repeating one by its next time, and no past one', () => {
    const date = (n: number, title: string, startAt: string, rrule: string | null = null) =>
      boardItem({ id: id(n), kind: 'date', title, startAt, rrule })
    const view = overviewOf(
      [
        date(1, 'Yoga', '2026-12-01', 'FREQ=WEEKLY'),
        date(2, 'Notary', '2026-12-23'),
        date(3, 'Gone', '2026-12-01'),
        date(4, 'Course', '2026-11-05', 'FREQ=WEEKLY;COUNT=3'),
        date(5, 'Rent', '2026-01-30', 'FREQ=MONTHLY'),
        date(6, 'Handover', '2026-12-28'),
      ],
      NOW
    )
    // Yoga comes on Tuesday the 22nd, before the notary; the rent on the 30th is the fourth.
    expect(titles(view.nextDates)).toEqual(['Yoga', 'Notary', 'Handover'])
  })

  it('keeps what waits for an answer under "to confirm" only, the oldest first', () => {
    const view = overviewOf(
      [
        boardItem({
          id: id(1),
          title: 'Proposed task',
          state: 'proposed',
          createdAt: '2026-12-03T09:00:00+00:00',
        }),
        boardItem({
          id: id(2),
          title: 'Changed task',
          proposedChange: { dueAt: '2026-12-24' } as never,
          createdAt: '2026-12-02T09:00:00+00:00',
        }),
        boardItem({
          id: id(3),
          kind: 'cost',
          title: 'Proposed cost',
          state: 'proposed',
          amount: '10.00' as never,
        }),
        boardItem({ id: id(4), kind: 'note', title: 'Proposed note', state: 'proposed' }),
        boardItem({ id: id(5), title: 'Plain task' }),
      ],
      NOW
    )
    expect(titles(view.toConfirm)).toEqual([
      'Proposed cost',
      'Proposed note',
      'Changed task',
      'Proposed task',
    ])
    expect(titles(view.nextTasks)).toEqual(['Plain task'])
    expect(view.costs).toEqual([])
    expect(view.openTasks).toBe(2)
  })

  it('lists costs in the order they came and decisions the latest first', () => {
    const view = overviewOf(
      [
        boardItem({
          id: id(1),
          kind: 'cost',
          title: 'Deposit',
          state: 'done',
          createdAt: '2026-12-01T09:00:00+00:00',
        }),
        boardItem({
          id: id(2),
          kind: 'cost',
          title: 'Tiles',
          createdAt: '2026-12-02T09:00:00+00:00',
        }),
        boardItem({
          id: id(3),
          kind: 'decision',
          title: 'Oak',
          state: 'done',
          createdAt: '2026-12-01T09:00:00+00:00',
        }),
        boardItem({
          id: id(4),
          kind: 'decision',
          title: 'Steinwerk',
          state: 'done',
          createdAt: '2026-12-05T09:00:00+00:00',
        }),
      ],
      NOW
    )
    expect(titles(view.costs)).toEqual(['Deposit', 'Tiles'])
    expect(titles(view.decisions)).toEqual(['Steinwerk', 'Oak'])
  })

  it('puts the decision that came later in the list first when two share a second', () => {
    const view = overviewOf(
      [
        boardItem({ id: id(1), kind: 'decision', title: 'First', state: 'done' }),
        boardItem({ id: id(2), kind: 'decision', title: 'Second', state: 'done' }),
      ],
      NOW
    )
    expect(titles(view.decisions)).toEqual(['Second', 'First'])
  })
})

describe('the amount of a cost', () => {
  it('is written in the currency of the project', () => {
    expect(boardAmountText('1200.50', 'EUR', 'en')).toBe('€1,200.50')
    expect(boardAmountText('1200.5', 'EUR', 'de').replace(/\s/g, ' ')).toBe('1.200,50 €')
  })

  it('keeps its cents in a currency that is written without them: nothing is rounded', () => {
    expect(boardAmountText('2560', 'JPY', 'en')).toBe('¥2,560')
    expect(boardAmountText('2560.50', 'JPY', 'en')).toBe('¥2,560.50')
    expect(boardAmountText('2560.50', 'KRW', 'en')).toBe('₩2,560.50')
    expect(boardAmountText('2560.5', 'KWD', 'en').replace(/\s/g, ' ')).toBe('KWD 2,560.500')
  })

  it('is the plain number without a currency, or with one the browser does not know', () => {
    expect(boardAmountText('80', null, 'en')).toBe('80.00')
    expect(boardAmountText('80', 'not a code', 'en')).toBe('80.00')
  })

  it('is nothing without an amount', () => {
    expect(boardAmountText(null, 'EUR', 'en')).toBe('')
    expect(boardAmountText('abc', 'EUR', 'en')).toBe('')
  })
})

describe('a proposed change in a few words', () => {
  const day = (date: Date) => `${date.getDate()}.${date.getMonth() + 1}.`
  const clock = (date: Date) => `${date.getHours()}:00`
  const repeats = (rhythm: string) => `repeats ${rhythm}`
  const gone = (what: string) => `no ${what}`

  it('names the new place after the new day', () => {
    expect(
      proposedChangeText({ startAt: '2027-01-14', place: 'Room 2' }, day, clock, repeats, gone)
    ).toBe('14.1., Room 2')
  })

  it('names the day once when the date ends on it', () => {
    const startAt = '2027-01-15T18:00:00Z'
    const from = clock(new Date(startAt))
    const text = (endAt: string) =>
      proposedChangeText({ startAt, endAt }, day, clock, repeats, gone)

    expect(text('2027-01-15T19:00:00Z')).toBe(
      `15.1., ${from}–${clock(new Date('2027-01-15T19:00:00Z'))}`
    )
    expect(text('2027-01-17T18:00:00Z')).toBe(`15.1., ${from}, 17.1., ${from}`)
  })

  it('names a new rhythm, and says when a date repeats no longer', () => {
    const text = (rrule: string | null) => proposedChangeText({ rrule }, day, clock, repeats, gone)

    expect(text('FREQ=WEEKLY')).toBe('repeats weekly')
    expect(text(null)).toBe('no rhythm')
  })

  it('says that a place is taken away, after the new day', () => {
    const text = (fields: Record<string, unknown>) =>
      proposedChangeText(fields, day, clock, repeats, gone)

    expect(text({ place: null })).toBe('no place')
    expect(text({ startAt: '2027-01-14', place: null, rrule: null })).toBe(
      '14.1., no place, no rhythm'
    )
    // A field that is not part of the change is not called gone.
    expect(text({ title: 'Kick-off' })).toBe('Kick-off')
  })
})
