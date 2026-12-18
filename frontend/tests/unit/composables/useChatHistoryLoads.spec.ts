import { describe, expect, it } from 'vitest'
import { createChatHistoryLoads } from '@/composables/useChatHistoryLoads'

describe('createChatHistoryLoads', () => {
  it('hands out a skip once, and a release takes it back', () => {
    const loads = createChatHistoryLoads()
    expect(loads.takeSkip()).toBe(false)
    loads.skip.skipNext()
    expect(loads.takeSkip()).toBe(true)
    expect(loads.takeSkip()).toBe(false)
    loads.skip.skipNext()
    loads.skip.release()
    expect(loads.takeSkip()).toBe(false)
  })

  it('keeps the loaded chat and the boot state', () => {
    const loads = createChatHistoryLoads()
    expect(loads.loadedChat.get()).toBeNull()
    loads.loadedChat.set(7)
    expect(loads.loadedChat.get()).toBe(7)
    expect(loads.bootSettled()).toBe(false)
    loads.settleBoot()
    expect(loads.bootSettled()).toBe(true)
  })

  it('shows a watcher load while it runs, and a newer one wins over an older', async () => {
    const loads = createChatHistoryLoads()
    let finishFirst = () => {}
    const first = new Promise<void>((resolve) => (finishFirst = resolve))
    const firstTracked = loads.trackWatcherLoad(3, first)
    expect(loads.watcherLoad()?.chatId).toBe(3)
    let finishSecond = () => {}
    const second = new Promise<void>((resolve) => (finishSecond = resolve))
    const secondTracked = loads.trackWatcherLoad(4, second)
    expect(loads.watcherLoad()?.chatId).toBe(4)
    finishFirst()
    await firstTracked
    expect(loads.watcherLoad()?.chatId).toBe(4)
    finishSecond()
    await secondTracked
    expect(loads.watcherLoad()).toBeNull()
  })

  it('clears a failed watcher load and passes the failure on', async () => {
    const loads = createChatHistoryLoads()
    await expect(loads.trackWatcherLoad(3, Promise.reject(new Error('down')))).rejects.toThrow(
      'down'
    )
    expect(loads.watcherLoad()).toBeNull()
  })
})
