import type { BoardItem } from '@/services/api/projectBoardApi'
import { boardOccurrence, groupDates, groupTasks } from './projectBoardGroups'

/** How many tasks and dates the overview names; the rest is on their tabs. */
export const OVERVIEW_NEXT = 3

export interface ProjectOverview {
  /** What the AI proposed and a person has not answered yet, the oldest first */
  toConfirm: BoardItem[]
  /** The open tasks that come first on the Tasks tab */
  nextTasks: BoardItem[]
  /** Those of `nextTasks` whose day is over */
  overdue: Set<string>
  openTasks: number
  doneTasks: number
  /** The dates that take place next, a repeating one by its next occurrence */
  nextDates: BoardItem[]
  costs: BoardItem[]
  /** The latest first */
  decisions: BoardItem[]
  /** Nothing to show: no task, date, cost or decision, done or not */
  empty: boolean
}

/** A proposed item, or an item with a proposed change: it waits for a yes or no. */
function waits(item: BoardItem): boolean {
  return item.state === 'proposed' || item.proposedChange != null
}

const oldestFirst = (a: BoardItem, b: BoardItem): number => a.createdAt.localeCompare(b.createdAt)

/**
 * What the Overview tab shows of a board, read from the same list as the
 * Tasks and Calendar tabs and in their order. An item that waits for an
 * answer stands under "To confirm" only. Notes are not part of it: they
 * belong to the project's memory.
 */
export function overviewOf(items: BoardItem[], now: Date): ProjectOverview {
  const shown = items.filter((item) => item.state !== 'dropped' && item.kind !== 'note')
  const settled = shown.filter((item) => !waits(item))
  const tasks = shown.filter((item) => item.kind === 'task')

  const taskGroups = groupTasks(settled, 'open', now)
  const openInOrder = taskGroups.flatMap((group) => group.items)
  const overdue = new Set(
    taskGroups
      .filter((group) => group.kind === 'overdue')
      .flatMap((group) => group.items.map((item) => item.id))
  )

  const next = (item: BoardItem) => boardOccurrence(item, now)?.start.getTime() ?? 0
  // One list by time: the groups keep what repeats apart, the overview does not.
  const comingDates = groupDates(settled, 'upcoming', now)
    .flatMap((group) => group.items)
    .map((item, index) => ({ item, index, at: next(item) }))
    .sort((a, b) => a.at - b.at || a.index - b.index)
    .map(({ item }) => item)

  return {
    toConfirm: shown.filter(waits).sort(oldestFirst),
    nextTasks: openInOrder.slice(0, OVERVIEW_NEXT),
    overdue,
    openTasks: tasks.filter((item) => item.state === 'open').length,
    doneTasks: tasks.filter((item) => item.state === 'done').length,
    nextDates: comingDates.slice(0, OVERVIEW_NEXT),
    costs: settled.filter((item) => item.kind === 'cost').sort(oldestFirst),
    decisions: settled
      .filter((item) => item.kind === 'decision')
      .reverse()
      .sort((a, b) => oldestFirst(b, a)),
    empty: shown.length === 0,
  }
}
