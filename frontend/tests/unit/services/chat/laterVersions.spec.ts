import { describe, expect, it, vi } from 'vitest'
import { recordThenShow, settledVersions } from '@/services/chat/laterVersions'
import type { Message } from '@/stores/history'
import { ownPeople } from '@/utils/messagePeople'

const ANA = 1
const BEN = 2
const versions = new Map([[8, { kind: 'edit' as const, previousId: 3, waits: true }]])
const row = (role: 'user' | 'assistant', who: number, over: Partial<Message> = {}): Message => ({
  id: 'x',
  role,
  parts: [],
  timestamp: new Date(0),
  backendMessageId: role === 'user' ? 20 : 21,
  people: ownPeople(role, who, 8),
  ...over,
})

describe('settledVersions', () => {
  it('waits for the finished answer of the reader', () => {
    expect(settledVersions(versions, [row('user', ANA)], ANA)).toEqual([])
    expect(settledVersions(versions, [row('assistant', BEN)], ANA)).toEqual([])
    expect(settledVersions(versions, [row('assistant', ANA, { isStreaming: true })], ANA)).toEqual(
      []
    )
    expect(settledVersions(versions, [row('user', ANA), row('assistant', ANA)], ANA)).toEqual([
      { kind: 'edit', previousId: 3, waits: true, trackId: 8, answerId: 21 },
    ])
  })

  it.each(['unanswered', 'stopped'] as const)('gives up when the question is %s', (state) => {
    const question = row('user', ANA)
    question.people = { ...question.people!, [state]: true }
    expect(settledVersions(versions, [question], ANA)).toMatchObject([{ answerId: null }])
  })

  it('leaves a version alone that this page records itself', () => {
    const own = new Map([[8, { kind: 'again' as const, previousId: 3, waits: false }]])
    expect(settledVersions(own, [row('assistant', ANA)], ANA)).toEqual([])
  })
})

describe('recordThenShow', () => {
  const stores = (open = true) => ({
    shared: { versions: new Map(versions), isOpen: () => open },
    history: { loadMessages: vi.fn(async () => undefined) },
  })

  it('hides the second question until the chat was read with the new version', async () => {
    const all = stores()
    const seen: string[] = []
    all.history.loadMessages.mockImplementation(async () => {
      seen.push(`read ${all.shared.versions.has(8)}`)
    })
    await recordThenShow(all as never, { trackId: 8, chatId: 5 }, async () => {
      seen.push(`record ${all.shared.versions.get(8)?.waits}`)
    })
    expect(seen).toEqual(['record false', 'read true'])
    expect(all.shared.versions.size).toBe(0)
  })

  it('reads nothing for another turn or a chat that was left', async () => {
    const other = stores()
    await recordThenShow(other as never, { trackId: 9, chatId: 5 }, async () => undefined)
    expect(other.history.loadMessages).not.toHaveBeenCalled()
    const left = stores(false)
    await recordThenShow(left as never, { trackId: 8, chatId: 5 }, async () => undefined)
    expect(left.history.loadMessages).not.toHaveBeenCalled()
    expect(left.shared.versions.size).toBe(0)
  })
})
