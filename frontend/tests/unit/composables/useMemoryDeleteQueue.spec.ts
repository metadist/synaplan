import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { useMemoryDeleteQueue } from '@/composables/useMemoryDeleteQueue'
import type { UserMemory } from '@/services/api/userMemoriesApi'

const memory = (id: number): UserMemory => ({
  id,
  category: 'travel',
  key: `city_${id}`,
  value: `Porto ${id}`,
  source: 'auto_detected',
  messageId: 501,
  created: 1,
  updated: 1,
})

describe('useMemoryDeleteQueue', () => {
  const deleteMemory = vi.fn<(id: number) => Promise<unknown>>()

  beforeEach(() => {
    vi.useFakeTimers()
    deleteMemory.mockReset()
    deleteMemory.mockResolvedValue(undefined)
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('never deletes while the question is only open', async () => {
    const queue = useMemoryDeleteQueue(deleteMemory)

    queue.ask(memory(1))
    await vi.advanceTimersByTimeAsync(10 * 60_000)

    expect(deleteMemory).not.toHaveBeenCalled()
    expect(queue.isOpen.value).toBe(true)
    expect(queue.current.value?.id).toBe(1)
  })

  it('deletes the memory only on Delete, then closes', async () => {
    const queue = useMemoryDeleteQueue(deleteMemory)

    queue.ask(memory(1))
    await queue.remove(memory(1))

    expect(deleteMemory).toHaveBeenCalledExactlyOnceWith(1)
    expect(queue.isOpen.value).toBe(false)
    expect(queue.current.value).toBeNull()
  })

  it('keeps the memory on Keep', () => {
    const queue = useMemoryDeleteQueue(deleteMemory)

    queue.ask(memory(1))
    queue.keep()

    expect(deleteMemory).not.toHaveBeenCalled()
    expect(queue.isOpen.value).toBe(false)
  })

  it('asks one question at a time, in order, and each answer applies to its own memory', async () => {
    const queue = useMemoryDeleteQueue(deleteMemory)

    queue.ask(memory(1))
    queue.ask(memory(2))
    queue.ask(memory(3))
    expect(queue.current.value?.id).toBe(1)

    queue.keep()
    expect(queue.current.value?.id).toBe(2)

    await queue.remove(memory(2))
    expect(queue.current.value?.id).toBe(3)
    await vi.advanceTimersByTimeAsync(10 * 60_000)

    expect(deleteMemory).toHaveBeenCalledExactlyOnceWith(2)
    expect(queue.isOpen.value).toBe(true)
  })

  it('closes the dialog when the only delete fails', async () => {
    deleteMemory.mockRejectedValueOnce(new Error('offline'))
    const queue = useMemoryDeleteQueue(deleteMemory)

    queue.ask(memory(1))
    await queue.remove(memory(1))

    expect(queue.isOpen.value).toBe(false)
    expect(queue.current.value).toBeNull()
  })

  it('moves on to the next question when the delete fails', async () => {
    deleteMemory.mockRejectedValueOnce(new Error('offline'))
    const queue = useMemoryDeleteQueue(deleteMemory)

    queue.ask(memory(1))
    queue.ask(memory(2))
    await queue.remove(memory(1))
    await flushPromises()

    expect(queue.isOpen.value).toBe(true)
    expect(queue.current.value?.id).toBe(2)
  })
})
