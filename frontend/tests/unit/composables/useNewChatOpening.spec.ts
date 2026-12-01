import { describe, expect, it, vi } from 'vitest'
import { newChatOpening, openNewChat } from '@/composables/useNewChatOpening'

describe('openNewChat', () => {
  it('is opening until New Chat is done, ignores a second click meanwhile, and lets go on failure', async () => {
    let finish!: () => void
    const first = vi.fn(
      () =>
        new Promise<void>((resolve) => {
          finish = resolve
        })
    )
    const second = vi.fn(async () => {})

    const opening = openNewChat(first)
    expect(newChatOpening.value).toBe(true)
    await openNewChat(second)
    expect(second).not.toHaveBeenCalled()

    finish()
    await opening
    expect(newChatOpening.value).toBe(false)

    await expect(
      openNewChat(async () => {
        throw new Error('offline')
      })
    ).rejects.toThrow('offline')
    expect(newChatOpening.value).toBe(false)
  })
})
