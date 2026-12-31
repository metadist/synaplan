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
  /** Nothing to show: no task, date, cost or decision, done or not, and nothing to answer */
  empty: boolean
}

/** A proposed item, or an item with a proposed change: it waits for a yes or no. */
function waits(item: BoardItem): boolean {
  return item.state === 'proposed' || item.proposedChange != null
}

const oldestFirst = (a: BoardItem, b: BoardItem): number => a.createdAt.localeCompare(b.createdAt)

/** Proposals that came from the same place, under one heading. */
export interface ProposalSource {
  key: string
  /** The file they were read from; null for everything else */
  file: { id: number; name: string } | null
  /**
   * `hiddenFile`: a file of the project the reader cannot see, so no word about it.
   * `pasted`: a text or a file inside a chat, so not the person's own words
   */
  from: 'file' | 'goneFile' | 'hiddenFile' | 'pasted' | 'chat'
  items: BoardItem[]
}

/**
 * What waits for an answer, by where it came from: one group per file, one
 * for the files that left the project, one for what others wrote in a text
 * or a file inside a chat, one for the chats themselves. A change to an
 * item that is on the board already goes by what proposed the change, a
 * calendar file or a chat, wherever the item came from. Groups and items keep their order.
 */
export function proposalSources(items: BoardItem[]): ProposalSource[] {
  const groups = new Map<string, ProposalSource>()
  for (const item of items) {
    const isNew = item.state === 'proposed'
    const fromFile = isNew ? item.sourceKind === 'file' : item.proposedChangeFileGone
    const file = isNew ? (fromFile ? item.sourceFile : null) : (item.proposedChangeFile ?? null)
    const outside = isNew && !item.sourceFileGone ? 'pasted' : 'goneFile'
    const hidden = isNew ? item.sourceFileHidden : item.proposedChangeFileHidden
    const from = file ? 'file' : hidden ? 'hiddenFile' : fromFile ? outside : 'chat'
    const key = file ? `file-${file.id}` : from
    const group = groups.get(key)
    if (group) group.items.push(item)
    else groups.set(key, { key, file, from, items: [item] })
  }
  return [...groups.values()]
}

/**
 * What a yes to all of these does: it adds what is new, or it removes what
 * was cancelled. Anything else, a mix included, is suggestions accepted.
 */
export function yesToAll(items: BoardItem[]): 'add' | 'remove' | 'accept' {
  if (items.every((item) => item.state === 'proposed')) return 'add'
  const removes = (item: BoardItem) =>
    item.state !== 'proposed' && item.proposedChange?.state === 'dropped'
  return items.every(removes) ? 'remove' : 'accept'
}

/**
 * What the Overview tab shows of a board, read from the same list as the
 * Tasks and Calendar tabs and in their order. An item that waits for an
 * answer stands under "To confirm" only. A note is there while it waits for
 * one; after that it belongs to the project's memory.
 */
export function overviewOf(items: BoardItem[], now: Date): ProjectOverview {
  const toConfirm = items.filter((item) => item.state !== 'dropped' && waits(item))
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
    toConfirm: toConfirm.sort(oldestFirst),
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
    empty: shown.length === 0 && toConfirm.length === 0,
  }
}
