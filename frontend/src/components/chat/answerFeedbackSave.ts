import { deleteMemory as deleteMemoryApi } from '@/services/api/userMemoriesApi'
import { deleteFeedback as deleteFeedbackApi } from '@/services/api/userFeedbackApi'
import { submitFalsePositive, submitPositiveFeedback } from '@/services/api/feedbackApi'
import type { Contradiction } from '@/services/api/feedbackApi'
import { useMemoriesStore } from '@/stores/userMemories'
import { useFeedbackStore } from '@/stores/userFeedback'

export type FeedbackClassification = 'memory' | 'feedback'

export interface FeedbackText {
  summary: string
  correction: string
}

export interface FeedbackSave {
  classification: FeedbackClassification
  messageId: number | null
  itemsToDelete?: Contradiction[]
  /** From the preview's search: used when the contradiction check found no memory. */
  relatedMemoryIds?: number[]
}

/**
 * Deletes each id through the API, best effort, and returns the ids that
 * were deleted. Raw API calls avoid the store's loading state per item.
 */
async function deleteEach(ids: number[], remove: (id: number) => Promise<unknown>) {
  const deleted: number[] = []
  for (const id of ids) {
    try {
      await remove(id)
      deleted.push(id)
    } catch {
      // Best effort: go on with the rest.
    }
  }
  return deleted
}

function dropMemories(ids: number[]): void {
  if (ids.length === 0) return
  const memories = useMemoriesStore()
  const gone = new Set(ids)
  memories.memories = memories.memories.filter((m) => !gone.has(m.id))
}

function dropFeedbacks(ids: number[]): void {
  if (ids.length === 0) return
  const feedbacks = useFeedbackStore()
  const gone = new Set(ids)
  feedbacks.feedbacks = feedbacks.feedbacks.filter((f) => !gone.has(f.id))
}

/** Deletes contradicted memories and feedback, then syncs both stores once. */
export async function deleteContradictedItems(contradictions: Contradiction[]): Promise<void> {
  const memoryIds = contradictions.filter((c) => c.type === 'memory').map((c) => c.id)
  const feedbackIds = contradictions.filter((c) => c.type !== 'memory').map((c) => c.id)
  dropMemories(await deleteEach(memoryIds, deleteMemoryApi))
  dropFeedbacks(await deleteEach(feedbackIds, deleteFeedbackApi))
}

/**
 * A memory correction never becomes feedback: it updates the first target
 * memory and deletes the rest, deletes them all without a correction, or
 * adds the correction as a new memory when no memory was found.
 */
async function saveMemoryCorrection(text: FeedbackText, save: FeedbackSave): Promise<void> {
  const memories = useMemoriesStore()
  const contradicted = (save.itemsToDelete ?? []).filter((c) => c.type === 'memory')
  const targetIds =
    contradicted.length > 0 ? contradicted.map((c) => c.id) : [...(save.relatedMemoryIds ?? [])]
  const hasCorrection = text.correction.trim().length > 0

  if (targetIds.length > 0 && hasCorrection) {
    await memories.editMemory(targetIds[0], { value: text.correction }, { silent: true })
    dropMemories(await deleteEach(targetIds.slice(1), deleteMemoryApi))
  } else if (targetIds.length > 0) {
    dropMemories(await deleteEach(targetIds, deleteMemoryApi))
  } else if (hasCorrection) {
    await memories.addMemory(
      { value: text.correction, category: 'user_correction', key: 'correction' },
      { silent: true }
    )
  }

  const feedbackIds = (save.itemsToDelete ?? []).filter((c) => c.type !== 'memory').map((c) => c.id)
  dropFeedbacks(await deleteEach(feedbackIds, deleteFeedbackApi))
}

/** Saves a "not correct" answer as a memory change or as feedback. */
export async function saveAnswerFeedback(text: FeedbackText, save: FeedbackSave): Promise<void> {
  if (save.classification === 'memory') {
    await saveMemoryCorrection(text, save)
    return
  }

  const messageId = save.messageId ?? undefined
  const saves: Promise<void>[] = []
  if (text.summary) {
    saves.push(submitFalsePositive({ summary: text.summary, messageId }))
  }
  if (text.correction) {
    saves.push(submitPositiveFeedback({ text: text.correction, messageId }))
  }
  await Promise.all(saves)

  if (save.itemsToDelete && save.itemsToDelete.length > 0) {
    await deleteContradictedItems(save.itemsToDelete)
  }
}
