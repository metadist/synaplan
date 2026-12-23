import { beforeEach, describe, expect, it, vi } from 'vitest'

const http = vi.hoisted(() => ({ httpClient: vi.fn() }))
vi.mock('@/services/api/httpClient', () => http)

const chats = vi.hoisted(() => ({
  chats: [] as { id: number; title: string }[],
  applyChatTitle: vi.fn(),
}))
vi.mock('@/stores/chats', () => ({
  useChatsStore: () => chats,
  isDefaultChatTitle: (title: string) => title === 'New Chat',
}))

import { readTitleAfterRun, titlesReadAfterRun } from '@/services/chat/titleAfterRun'

describe('readTitleAfterRun', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    http.httpClient.mockReset()
    chats.applyChatTitle.mockReset()
    chats.chats = [{ id: 7, title: 'New Chat' }]
    titlesReadAfterRun.value = 0
  })

  it('reads the title the server gave an unnamed chat', async () => {
    http.httpClient.mockResolvedValue({ chat: { title: 'Moving to Hamburg' } })

    await readTitleAfterRun(7)

    expect(http.httpClient).toHaveBeenCalledWith('/api/v1/chats/7')
    expect(chats.applyChatTitle).toHaveBeenCalledWith(7, 'Moving to Hamburg')
    expect(titlesReadAfterRun.value).toBe(1)
  })

  it('reads again while the title is still being written, then gives up', async () => {
    http.httpClient
      .mockResolvedValueOnce({ chat: { title: 'New Chat' } })
      .mockResolvedValueOnce({ chat: { title: 'Kitchen plan' } })

    const read = readTitleAfterRun(7)
    await vi.advanceTimersByTimeAsync(2000)
    await read

    expect(http.httpClient).toHaveBeenCalledTimes(2)
    expect(chats.applyChatTitle).toHaveBeenCalledWith(7, 'Kitchen plan')

    http.httpClient.mockReset()
    http.httpClient.mockResolvedValue({ chat: { title: 'New Chat' } })
    chats.applyChatTitle.mockReset()
    const unnamed = readTitleAfterRun(7)
    await vi.advanceTimersByTimeAsync(7000)
    await unnamed

    expect(http.httpClient).toHaveBeenCalledTimes(3)
    expect(chats.applyChatTitle).not.toHaveBeenCalled()
  })

  it('asks nothing for a chat that has its title', async () => {
    chats.chats = [{ id: 7, title: 'Kitchen plan' }]

    await readTitleAfterRun(7)

    expect(http.httpClient).not.toHaveBeenCalled()
  })

  it('reads a chat the list does not hold, such as a project chat', async () => {
    chats.chats = []
    http.httpClient.mockResolvedValue({ chat: { title: 'Wedding in June' } })

    await readTitleAfterRun(9)

    expect(chats.applyChatTitle).toHaveBeenCalledWith(9, 'Wedding in June')
    expect(titlesReadAfterRun.value).toBe(1)
  })

  it('leaves the chat as it is when the read fails', async () => {
    http.httpClient.mockRejectedValue(new Error('offline'))

    await expect(readTitleAfterRun(7)).resolves.toBeUndefined()
    expect(chats.applyChatTitle).not.toHaveBeenCalled()
  })
})
