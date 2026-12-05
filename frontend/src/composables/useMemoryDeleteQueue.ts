import { ref, shallowRef, type Ref, type ShallowRef } from 'vue'
import type { UserMemory } from '@/services/api/userMemoriesApi'

export interface MemoryDeleteQueue {
  isOpen: Ref<boolean>
  /** The memory the open dialog asks about. */
  current: ShallowRef<UserMemory | null>
  /** Ask about this memory now, or after the questions already open. */
  ask: (memory: UserMemory) => void
  /** Keep the memory and move on to the next question. */
  keep: () => void
  /** Delete the memory and move on to the next question. */
  remove: (memory: UserMemory) => Promise<void>
}

/**
 * Delete questions for memories, one dialog at a time.
 *
 * A memory is deleted only when the person clicks Delete. Closing the dialog,
 * or leaving it open, keeps the memory: a request to forget something, from
 * the person or from the model, is a question, never a countdown.
 */
export function useMemoryDeleteQueue(
  deleteMemory: (id: number) => Promise<unknown>
): MemoryDeleteQueue {
  const isOpen = ref(false)
  const current = shallowRef<UserMemory | null>(null)
  const waiting: UserMemory[] = []

  const ask = (memory: UserMemory): void => {
    if (isOpen.value) {
      waiting.push(memory)
      return
    }
    current.value = memory
    isOpen.value = true
  }

  const keep = (): void => {
    isOpen.value = false
    current.value = null
    const next = waiting.shift()
    if (next) ask(next)
  }

  const remove = async (memory: UserMemory): Promise<void> => {
    try {
      await deleteMemory(memory.id)
    } catch {
      // The memories store already shows the error.
    } finally {
      keep()
    }
  }

  return { isOpen, current, ask, keep, remove }
}
