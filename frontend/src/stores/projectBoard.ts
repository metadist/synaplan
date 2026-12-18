import { defineStore } from 'pinia'
import { ref } from 'vue'
import { ApiError } from '@/services/api/httpClient'
import {
  projectBoardApi,
  type BoardChange,
  type BoardDecision,
  type BoardUndoResult,
} from '@/services/api/projectBoardApi'

const NOT_CONFIGURED = 'feature_not_configured'

function isBoardOff(error: ApiError): boolean {
  return error.status === 404 && (error.code === NOT_CONFIGURED || error.message === NOT_CONFIGURED)
}

/** The server reads at most this many answers in one call. */
const PAGE = 100

/**
 * What the AI wrote on a project's board after each answer, for the line
 * under it. Answers ask for their changes one by one; the store reads them
 * in one call per project.
 */
export const useProjectBoardStore = defineStore('projectBoard', () => {
  const byAnswer = ref<Record<number, BoardChange[]>>({})
  /** The board is off for this person: nothing is asked again. */
  const off = ref(false)

  const waiting = new Map<string, Set<number>>()
  let scheduled = false

  function changesOf(messageId: number): BoardChange[] {
    return byAnswer.value[messageId] ?? []
  }

  async function read(projectId: string, messageIds: number[]): Promise<void> {
    if (off.value || messageIds.length === 0) return
    try {
      const answers = await projectBoardApi.changes(projectId, messageIds)
      const next = { ...byAnswer.value }
      for (const id of messageIds) delete next[id]
      for (const answer of answers) next[answer.messageId] = answer.changes
      byAnswer.value = next
    } catch (error) {
      // The line is an extra: an answer without it is still the answer.
      // A project that is gone answers 404 too: only the switch turns the line off.
      if (error instanceof ApiError && isBoardOff(error)) off.value = true
    }
  }

  /** Ask for one answer's changes; calls of the same tick share one request. */
  function load(projectId: string, messageId: number): void {
    if (off.value) return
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

  async function undo(projectId: string, messageId: number): Promise<BoardUndoResult> {
    const result = await projectBoardApi.undo(projectId, messageId)
    byAnswer.value = { ...byAnswer.value, [messageId]: result.answers[0]?.changes ?? [] }
    return result
  }

  /** The person answered a proposal: the item is theirs now, under every answer that names it. */
  async function decide(projectId: string, itemId: string, decision: BoardDecision): Promise<void> {
    const item = await projectBoardApi.decide(projectId, itemId, decision)
    byAnswer.value = Object.fromEntries(
      Object.entries(byAnswer.value).map(([answer, changes]) => [
        answer,
        changes.map((change) =>
          change.item.id === itemId ? { ...change, item, canUndo: false } : change
        ),
      ])
    )
  }

  return { byAnswer, off, changesOf, load, undo, decide }
})
