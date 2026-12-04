import { ref } from 'vue'

/**
 * The chat messages of the running live conversation that hold an answer
 * from Synaplan. A reply the voice gives on its own, such as a greeting, is
 * not one of them, so the call screen keeps the circle alone for it.
 */
export const liveAnswerIds = ref<ReadonlySet<string>>(new Set())

export function noteLiveAnswer(id: string): void {
  if (!liveAnswerIds.value.has(id)) liveAnswerIds.value = new Set([...liveAnswerIds.value, id])
}

/** The messages the person typed into the running live conversation. */
export const liveTypedIds = ref<ReadonlySet<string>>(new Set())

export function noteLiveTyped(id: string): void {
  if (!liveTypedIds.value.has(id)) liveTypedIds.value = new Set([...liveTypedIds.value, id])
}

export function clearLiveAnswers(): void {
  if (liveAnswerIds.value.size > 0) liveAnswerIds.value = new Set()
  if (liveTypedIds.value.size > 0) liveTypedIds.value = new Set()
}
