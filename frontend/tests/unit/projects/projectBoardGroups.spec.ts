import { describe, expect, it } from 'vitest'
import {
  boardOccurrence,
  boardTime,
  groupDates,
  groupTasks,
  repeatRhythm,
} from '@/utils/projectBoardGroups'
import { boardItem } from './fixtures'

/** Monday 21 December 2026, 14:00 local time. */
const NOW = new Date(2026, 11, 21, 14, 0)

function task(id: string, overrides = {}) {
  return boardItem({ id, title: id, ...overrides })
}

function date(id: string, overrides = {}) {
  return boardItem({ id, title: id, kind: 'date', ...overrides })
}

function shape(groups: ReturnType<typeof groupTasks>) {
  return groups.map((group) => [group.key, group.items.map((item) => item.id)])
}

describe('board time', () => {
  it('keeps a calendar day on that day in every zone', () => {
    const day = boardTime('2026-12-24')
    expect([day?.getFullYear(), day?.getMonth(), day?.getDate(), day?.getHours()]).toEqual([
      2026, 11, 24, 0,
    ])
  })

  it('has no time for nothing or nonsense', () => {
    expect(boardTime(null)).toBeNull()
    expect(boardTime('soon')).toBeNull()
  })
})

describe('tasks in groups', () => {
  const items = [
    task('later', { dueAt: '2026-12-28' }),
    task('no-day'),
    task('late', { dueAt: '2026-12-20' }),
    task('today', { dueAt: '2026-12-21' }),
    task('in-six-days', { dueAt: '2026-12-27' }),
    task('finished', { state: 'done', dueAt: '2026-12-01' }),
    task('gone', { state: 'dropped' }),
    date('a-date', { startAt: '2026-12-22' }),
  ]

  it('sorts open tasks by their day and puts what is done last', () => {
    expect(shape(groupTasks(items, 'all', NOW))).toEqual([
      ['overdue', ['late']],
      ['week', ['today', 'in-six-days']],
      ['later', ['later']],
      ['noDate', ['no-day']],
      ['done', ['finished']],
    ])
  })

  it('shows only the open ones, or only what is done', () => {
    expect(groupTasks(items, 'open', NOW).map((group) => group.key)).toEqual([
      'overdue',
      'week',
      'later',
      'noDate',
    ])
    expect(shape(groupTasks(items, 'done', NOW))).toEqual([['done', ['finished']]])
  })

  it('calls a day overdue once it is over, and a time of day once it has passed', () => {
    const timed = [
      task('this-morning', { allDay: false, dueAt: new Date(2026, 11, 21, 9, 0).toISOString() }),
      task('this-evening', { allDay: false, dueAt: new Date(2026, 11, 21, 18, 0).toISOString() }),
    ]
    expect(shape(groupTasks(timed, 'open', NOW))).toEqual([
      ['overdue', ['this-morning']],
      ['week', ['this-evening']],
    ])
  })

  it('keeps a task that waits for a yes where its day puts it', () => {
    const proposed = [task('maybe', { state: 'proposed', dueAt: '2026-12-23' })]
    expect(shape(groupTasks(proposed, 'open', NOW))).toEqual([['week', ['maybe']]])
  })

  it('keeps the order of a plan among tasks of one day', () => {
    const plan = [
      task('second', { dueAt: '2026-12-22', sort: 2 }),
      task('first', { dueAt: '2026-12-22', sort: 1 }),
    ]
    expect(shape(groupTasks(plan, 'open', NOW))).toEqual([['week', ['first', 'second']]])
  })

  it('has no group without a task', () => {
    expect(groupTasks([], 'all', NOW)).toEqual([])
  })
})

describe('dates in groups', () => {
  const items = [
    date('january', { startAt: '2027-01-15' }),
    date('thursday', { startAt: new Date(2026, 11, 24, 10, 0).toISOString(), allDay: false }),
    date('yesterday', { startAt: '2026-12-20' }),
    date('november', { startAt: '2026-11-03' }),
    date('running', { startAt: '2026-12-19', endAt: '2026-12-22' }),
    date('weekly', { startAt: '2026-11-02', rrule: 'FREQ=WEEKLY;BYDAY=MO' }),
    date('daily', { startAt: '2026-10-01', rrule: 'FREQ=DAILY' }),
    date('monthly', { startAt: '2026-10-28', rrule: 'FREQ=MONTHLY' }),
    date('ended', { startAt: '2026-11-04', rrule: 'FREQ=WEEKLY;COUNT=2' }),
    date('late-december', { startAt: '2026-12-30' }),
    date('gone', { startAt: '2026-12-25', state: 'dropped' }),
    task('a-task', { dueAt: '2026-12-22' }),
  ]

  it('lists what comes: what repeats by its next time, the next seven days, then month by month', () => {
    expect(shape(groupDates(items, 'upcoming', NOW))).toEqual([
      ['repeating', ['weekly', 'daily', 'monthly']],
      ['week', ['running', 'thursday']],
      ['2026-12', ['late-december']],
      ['2027-01', ['january']],
    ])
  })

  it('lists what is over month by month, the latest first, a rule that has ended at its last time', () => {
    expect(shape(groupDates(items, 'past', NOW))).toEqual([
      ['2026-12', ['yesterday']],
      ['2026-11', ['ended', 'november']],
    ])
  })

  it('says when a date takes place: a repeating one the next time', () => {
    const at = (id: string) =>
      boardOccurrence(
        items.find((item) => item.id === id)!,
        NOW
      )
    expect(at('monthly')?.start).toEqual(new Date(2026, 11, 28))
    expect(at('ended')).toMatchObject({ start: new Date(2026, 10, 11), over: true })
    expect(at('january')?.start).toEqual(new Date(2027, 0, 15))
    expect(boardOccurrence(date('open-end'), NOW)).toBeNull()
  })

  it('gives a month group its month', () => {
    const [group] = groupDates(items, 'past', NOW)
    expect([group.kind, group.month?.getFullYear(), group.month?.getMonth()]).toEqual([
      'month',
      2026,
      11,
    ])
  })

  it('leaves out a date without a start', () => {
    expect(groupDates([date('open-end')], 'upcoming', NOW)).toEqual([])
  })
})

describe('how often a date repeats', () => {
  it('reads the rhythm from the rule', () => {
    expect(repeatRhythm('FREQ=WEEKLY;BYDAY=MO')).toBe('weekly')
    expect(repeatRhythm('INTERVAL=2;FREQ=YEARLY')).toBe('yearly')
    expect(repeatRhythm('FREQ=DAILY')).toBe('daily')
    expect(repeatRhythm('FREQ=MONTHLY')).toBe('monthly')
  })

  it('names no rhythm it does not know', () => {
    expect(repeatRhythm(null)).toBeNull()
    expect(repeatRhythm('FREQ=HOURLY')).toBeNull()
  })
})
