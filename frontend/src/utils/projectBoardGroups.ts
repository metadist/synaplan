import type { BoardItem } from '@/services/api/projectBoardApi'
import { occurrenceOf, type Occurrence } from './projectBoardRepeat'

export type TaskFilter = 'all' | 'open' | 'done'
export type DateFilter = 'upcoming' | 'past'

export type BoardGroupKind =
  'overdue' | 'week' | 'later' | 'noDate' | 'done' | 'repeating' | 'month'

export interface BoardGroup {
  /** Unique in one list */
  key: string
  kind: BoardGroupKind
  /** The first day of the month, for a `month` group */
  month?: Date
  items: BoardItem[]
}

const CALENDAR_DAY = /^(\d{4})-(\d{2})-(\d{2})$/
/** "Next 7 days" is today and the six days after it. */
const WEEK_DAYS = 7

/** The moment a stored time means here; a calendar day is that day's start in every zone. */
export function boardTime(value: string | null): Date | null {
  if (!value) return null
  const day = CALENDAR_DAY.exec(value)
  const date = day ? new Date(Number(day[1]), Number(day[2]) - 1, Number(day[3])) : new Date(value)
  return Number.isNaN(date.getTime()) ? null : date
}

function startOfDay(date: Date): Date {
  return new Date(date.getFullYear(), date.getMonth(), date.getDate())
}

function addDays(date: Date, days: number): Date {
  return new Date(date.getFullYear(), date.getMonth(), date.getDate() + days)
}

/** Earlier first; an item without a time comes last, then the plan's order, then the older one. */
function byTime(time: (item: BoardItem) => Date | null) {
  return (a: BoardItem, b: BoardItem): number => {
    const at = time(a)?.getTime() ?? Number.POSITIVE_INFINITY
    const bt = time(b)?.getTime() ?? Number.POSITIVE_INFINITY
    if (at !== bt) return at - bt
    const order = (a.sort ?? Number.MAX_SAFE_INTEGER) - (b.sort ?? Number.MAX_SAFE_INTEGER)
    return order !== 0 ? order : a.createdAt.localeCompare(b.createdAt)
  }
}

function filled(groups: BoardGroup[]): BoardGroup[] {
  return groups.filter((group) => group.items.length > 0)
}

/**
 * The tasks of a board as the Tasks tab lists them: overdue, the next seven
 * days, later, without a day, and what is done. A task that waits for a yes
 * stands where its day puts it.
 */
export function groupTasks(items: BoardItem[], filter: TaskFilter, now: Date): BoardGroup[] {
  const today = startOfDay(now)
  const weekEnd = addDays(today, WEEK_DAYS)
  const due = (item: BoardItem) => boardTime(item.dueAt)
  const tasks = items.filter((item) => item.kind === 'task' && item.state !== 'dropped')
  const open = tasks.filter((item) => item.state !== 'done').sort(byTime(due))
  const done = tasks
    .filter((item) => item.state === 'done')
    .sort((a, b) => b.updatedAt.localeCompare(a.updatedAt))

  const groups: BoardGroup[] = [
    { key: 'overdue', kind: 'overdue', items: [] },
    { key: 'week', kind: 'week', items: [] },
    { key: 'later', kind: 'later', items: [] },
    { key: 'noDate', kind: 'noDate', items: [] },
  ]
  for (const item of open) {
    const at = due(item)
    // A day is overdue once it is over; a time of day once it has passed.
    const late = at !== null && (item.allDay ? at < today : at < now)
    const index = at === null ? 3 : late ? 0 : at < weekEnd ? 1 : 2
    groups[index].items.push(item)
  }

  if (filter === 'done') return filled([{ key: 'done', kind: 'done', items: done }])
  if (filter === 'open') return filled(groups)
  return filled([...groups, { key: 'done', kind: 'done', items: done }])
}

/**
 * When a date of the board takes place, seen from `now`: a single date at
 * its start, a repeating one at its next occurrence. Null without a start.
 */
export function boardOccurrence(item: BoardItem, now: Date): Occurrence | null {
  const start = boardTime(item.startAt)
  return start ? occurrenceOf(start, boardTime(item.endAt), item.rrule, now) : null
}

function monthKey(date: Date): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`
}

function byMonth(items: BoardItem[], start: (item: BoardItem) => Date): BoardGroup[] {
  const groups = new Map<string, BoardGroup>()
  for (const item of items) {
    const at = start(item)
    const key = monthKey(at)
    const group = groups.get(key) ?? {
      key,
      kind: 'month' as const,
      month: new Date(at.getFullYear(), at.getMonth(), 1),
      items: [],
    }
    group.items.push(item)
    groups.set(key, group)
  }
  return [...groups.values()]
}

/**
 * The dates of a board as the Calendar tab lists them. Upcoming: what
 * repeats, by its next occurrence, the next seven days, then month by
 * month. Past: month by month, the latest first. A date that still runs
 * today is upcoming; a repeating one is past once its rule has ended, and
 * stands at its last occurrence.
 */
export function groupDates(items: BoardItem[], filter: DateFilter, now: Date): BoardGroup[] {
  const weekEnd = addDays(startOfDay(now), WEEK_DAYS)
  const takes = new Map<string, Occurrence>()
  for (const item of items) {
    const at = item.kind === 'date' && item.state !== 'dropped' ? boardOccurrence(item, now) : null
    if (at) takes.set(item.id, at)
  }
  const dates = items.filter((item) => takes.has(item.id))
  const start = (item: BoardItem) => (takes.get(item.id) as Occurrence).start
  const over = (item: BoardItem) => (takes.get(item.id) as Occurrence).over

  if (filter === 'past') {
    return byMonth(
      dates.filter(over).sort((a, b) => byTime(start)(b, a)),
      start
    )
  }

  const coming = dates.filter((item) => !over(item)).sort(byTime(start))
  const once = coming.filter((item) => !item.rrule)
  return filled([
    { key: 'repeating', kind: 'repeating', items: coming.filter((item) => item.rrule) },
    { key: 'week', kind: 'week', items: once.filter((item) => start(item) < weekEnd) },
    ...byMonth(
      once.filter((item) => start(item) >= weekEnd),
      start
    ),
  ])
}

/** How often a date repeats, from its rule; null when the rule names no known rhythm. */
export function repeatRhythm(
  rrule: string | null
): 'daily' | 'weekly' | 'monthly' | 'yearly' | null {
  const freq = /(?:^|;)FREQ=([A-Z]+)/.exec(rrule ?? '')?.[1]
  if (freq === 'DAILY') return 'daily'
  if (freq === 'WEEKLY') return 'weekly'
  if (freq === 'MONTHLY') return 'monthly'
  if (freq === 'YEARLY') return 'yearly'
  return null
}
