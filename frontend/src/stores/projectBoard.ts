import { defineStore } from 'pinia'
import { ref } from 'vue'
import { ApiError } from '@/services/api/httpClient'
import type { ProjectItem } from '@/services/api/projectsApi'
import {
  projectBoardApi,
  type BoardAnswer,
  type BoardAnswerResult,
  type BoardChange,
  type BoardItem,
  type BoardItemChange,
  type BoardUndoResult,
} from '@/services/api/projectBoardApi'

const NOT_CONFIGURED = 'feature_not_configured'

function isBoardOff(error: ApiError): boolean {
  return error.status === 404 && (error.code === NOT_CONFIGURED || error.message === NOT_CONFIGURED)
}

/**
 * Items that these changes touched moved on: under the other answers that
 * name them they show as they are now, "Undo" there no longer fits, and a
 * proposal they made for such an item is asked under the newer answer only.
 */
function movedOn(
  all: Record<number, BoardChange[]>,
  changes: BoardChange[],
  others: (messageId: number) => boolean
): Record<number, BoardChange[]> {
  const now = new Map(changes.map((change) => [change.item.id, change.item]))
  // A newer proposal for an item replaces the one an older answer made.
  const proposedAgain = new Set(
    changes.filter((change) => change.action === 'suggested').map((change) => change.item.id)
  )
  return Object.fromEntries(
    Object.entries(all).map(([answer, list]) => [
      answer,
      others(Number(answer))
        ? list
            .filter((change) => change.action !== 'suggested' || !proposedAgain.has(change.item.id))
            .map((change) => {
              const item = now.get(change.item.id)
              return item ? { ...change, item, canUndo: false } : change
            })
        : list,
    ])
  )
}

/** An item changed: under every answer that names it, it shows as it is now. */
function shownAsNow(
  all: Record<number, BoardChange[]>,
  item: BoardItem
): Record<number, BoardChange[]> {
  return Object.fromEntries(
    Object.entries(all).map(([answer, changes]) => [
      answer,
      changes.map((change) =>
        change.item.id === item.id ? { ...change, item, canUndo: false } : change
      ),
    ])
  )
}

/**
 * Asks for the changes of single answers; calls of the same tick share one
 * request per project, in pages the server accepts.
 */
function inOneRequest(
  read: (projectId: string, messageIds: number[]) => Promise<void>
): (projectId: string, messageId: number) => void {
  const waiting = new Map<string, Set<number>>()
  let scheduled = false
  return (projectId, messageId) => {
    const ids = waiting.get(projectId) ?? new Set<number>()
    ids.add(messageId)
    waiting.set(projectId, ids)
    if (scheduled) return
    scheduled = true
    queueMicrotask(() => {
      scheduled = false
      const batches = [...waiting.entries()]
      waiting.clear()
      for (const [project, wanted] of batches) {
        const all = [...wanted]
        for (let at = 0; at < all.length; at += PAGE) void read(project, all.slice(at, at + PAGE))
      }
    })
  }
}

/** Events about one answer that arrive within this time are read together. */
const SETTLE_MS = 300

/** The server reads at most this many answers in one call. */
const PAGE = 100

/** What a project says of itself; missing from a server that is older than the app. */
type Says = Pick<ProjectItem, 'board' | 'calendarFiles'> | undefined

/**
 * Whether the project board is on for the signed-in person. The project
 * list says so each time it is read; off until then. The same holds for
 * dates as calendar files. A project of somebody else goes by its owner, so
 * wherever a project is at hand it is asked itself.
 */
export const useProjectBoardSwitch = defineStore('projectBoardSwitch', () => {
  const on = ref(false)
  const calendarFiles = ref(false)

  function take(list: { board: boolean; calendarFiles: boolean }): void {
    on.value = list.board
    calendarFiles.value = list.calendarFiles
  }

  function onIn(project: Says): boolean {
    return project?.board ?? on.value
  }

  function calendarFilesIn(project: Says): boolean {
    return project?.calendarFiles ?? calendarFiles.value
  }

  return { on, calendarFiles, take, onIn, calendarFilesIn }
})

/**
 * What the AI wrote on a project's board after each answer, for the line
 * under it. Answers ask for their changes one by one; the store reads them
 * in one call per project.
 */
export const useProjectBoardStore = defineStore('projectBoard', () => {
  const byAnswer = ref<Record<number, BoardChange[]>>({})
  /** The projects without a board: nothing is asked of them again. */
  const off = ref(new Set<string>())
  /** Counts up when an answer's line changed the board: lists of items read again. */
  const revision = ref(0)

  const settling = new Map<string, number>()

  function changesOf(messageId: number): BoardChange[] {
    return byAnswer.value[messageId] ?? []
  }

  async function read(projectId: string, messageIds: number[]): Promise<void> {
    if (off.value.has(projectId) || messageIds.length === 0) return
    try {
      const answers = await projectBoardApi.changes(projectId, messageIds)
      const next = { ...byAnswer.value }
      for (const id of messageIds) delete next[id]
      for (const answer of answers) next[answer.messageId] = answer.changes
      byAnswer.value = answers.reduce(
        (all, answer) => movedOn(all, answer.changes, (other) => other < answer.messageId),
        next
      )
    } catch (error) {
      // The line is an extra: an answer without it is still the answer.
      // A project that is gone answers 404 too: only the switch turns the line off.
      if (error instanceof ApiError && isBoardOff(error)) {
        off.value = new Set(off.value).add(projectId)
      }
    }
  }

  const ask = inOneRequest(read)

  /** Ask for one answer's changes. */
  function load(projectId: string, messageId: number): void {
    if (!off.value.has(projectId)) ask(projectId, messageId)
  }

  /**
   * The server says an answer changed the board, or a file that was read
   * (then there is no answer). It says so once per item, a few milliseconds
   * apart: they are read in one call.
   */
  function changed(projectId: string, messageId: number | null): void {
    const key = `${projectId}:${messageId ?? 'file'}`
    window.clearTimeout(settling.get(key))
    settling.set(
      key,
      window.setTimeout(() => {
        settling.delete(key)
        if (messageId !== null) load(projectId, messageId)
        revision.value++
      }, SETTLE_MS)
    )
  }

  async function undo(projectId: string, messageId: number): Promise<BoardUndoResult> {
    const result = await projectBoardApi.undo(projectId, messageId)
    const changes = result.answers[0]?.changes ?? []
    byAnswer.value = movedOn(
      { ...byAnswer.value, [messageId]: changes },
      changes,
      (other) => other !== messageId
    )
    revision.value++
    return result
  }

  /** The board's own page changed an item; it keeps its list itself. */
  async function change(
    projectId: string,
    itemId: string,
    to: BoardItemChange
  ): Promise<BoardItem> {
    const item = await projectBoardApi.decide(projectId, itemId, to)
    byAnswer.value = shownAsNow(byAnswer.value, item)
    return item
  }

  /** The board's own page answered several proposals at once, or took that back. */
  async function answerAll(
    projectId: string,
    itemIds: string[],
    answer: BoardAnswer
  ): Promise<BoardAnswerResult> {
    const result = await projectBoardApi.answer(projectId, itemIds, answer)
    byAnswer.value = result.items.reduce(shownAsNow, byAnswer.value)
    return result
  }

  /** The person answered a proposal under an answer: the item is theirs now. */
  async function decide(projectId: string, itemId: string, to: BoardItemChange): Promise<void> {
    await change(projectId, itemId, to)
    revision.value++
  }

  return { byAnswer, off, revision, changesOf, load, changed, undo, decide, change, answerAll }
})
