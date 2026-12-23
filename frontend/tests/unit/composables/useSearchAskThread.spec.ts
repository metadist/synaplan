import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'

import { useSearchAskThread } from '@/composables/useSearchAskThread'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'

vi.mock('@/services/api/httpClient', () => ({
  httpClient: vi.fn(),
  getConfigSync: () => ({ features: {} }),
}))

describe('useSearchAskThread', () => {
  const load = { skipNext: vi.fn(), release: vi.fn() }

  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
  })

  it('keeps an incognito question in the open conversation', async () => {
    useIncognitoStore().active = true
    const chats = useChatsStore()
    const create = vi.spyOn(chats, 'findOrCreateEmptyChat')

    expect(await useSearchAskThread(load)()).toBe(true)
    expect(create).not.toHaveBeenCalled()
    expect(load.skipNext).not.toHaveBeenCalled()
  })

  it('opens an empty chat and loads it itself, skipping the watcher load', async () => {
    const chats = useChatsStore()
    chats.activeChatId = 4
    vi.spyOn(chats, 'findOrCreateEmptyChat').mockResolvedValue({ id: 9 } as never)
    const loadMessages = vi.spyOn(useHistoryStore(), 'loadMessages').mockResolvedValue()

    expect(await useSearchAskThread(load)()).toBe(true)
    expect(load.skipNext).toHaveBeenCalled()
    expect(load.release).not.toHaveBeenCalled()
    expect(loadMessages).toHaveBeenCalledWith(9)
  })

  it('releases the skip when the chat stays the same', async () => {
    const chats = useChatsStore()
    chats.activeChatId = 9
    vi.spyOn(chats, 'findOrCreateEmptyChat').mockResolvedValue({ id: 9 } as never)
    vi.spyOn(useHistoryStore(), 'loadMessages').mockResolvedValue()

    expect(await useSearchAskThread(load)()).toBe(true)
    expect(load.release).toHaveBeenCalled()
  })

  it('reports no thread when no chat can be opened', async () => {
    vi.spyOn(useChatsStore(), 'findOrCreateEmptyChat').mockResolvedValue(null)
    const loadMessages = vi.spyOn(useHistoryStore(), 'loadMessages')

    expect(await useSearchAskThread(load)()).toBe(false)
    expect(load.release).toHaveBeenCalled()
    expect(loadMessages).not.toHaveBeenCalled()
  })

  it('releases the skip and reports no thread when opening the chat fails', async () => {
    vi.spyOn(useChatsStore(), 'findOrCreateEmptyChat').mockRejectedValue(new Error('offline'))

    expect(await useSearchAskThread(load)()).toBe(false)
    expect(load.release).toHaveBeenCalled()
  })

  it('releases the skip when the new thread cannot be loaded', async () => {
    const chats = useChatsStore()
    chats.activeChatId = 4
    vi.spyOn(chats, 'findOrCreateEmptyChat').mockResolvedValue({ id: 9 } as never)
    vi.spyOn(useHistoryStore(), 'loadMessages').mockRejectedValue(new Error('offline'))

    expect(await useSearchAskThread(load)()).toBe(false)
    expect(load.release).toHaveBeenCalled()
  })
})
