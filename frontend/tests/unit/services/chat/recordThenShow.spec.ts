import { describe, expect, it, vi } from 'vitest'
import { recordThenShow } from '@/services/chat/recordThenShow'

describe('recordThenShow', () => {
  const stores = (open = true) => ({
    shared: { askedAgain: new Set([8]), isOpen: () => open },
    history: { loadMessages: vi.fn(async () => undefined) },
  })

  it('hides the second question until the chat was read with the new version', async () => {
    const all = stores()
    const seen: string[] = []
    all.history.loadMessages.mockImplementation(async () => {
      seen.push(`read ${all.shared.askedAgain.has(8)}`)
    })
    await recordThenShow(all as never, { trackId: 8, chatId: 5 }, async () => {
      seen.push('record')
    })
    expect(seen).toEqual(['record', 'read true'])
    expect(all.shared.askedAgain.size).toBe(0)
  })

  it('reads nothing for another turn or a chat that was left', async () => {
    const other = stores()
    await recordThenShow(other as never, { trackId: 9, chatId: 5 }, async () => undefined)
    expect(other.history.loadMessages).not.toHaveBeenCalled()
    const left = stores(false)
    await recordThenShow(left as never, { trackId: 8, chatId: 5 }, async () => undefined)
    expect(left.history.loadMessages).not.toHaveBeenCalled()
    expect(left.shared.askedAgain.size).toBe(0)
  })
})
