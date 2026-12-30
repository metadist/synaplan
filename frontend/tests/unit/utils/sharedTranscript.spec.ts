import { describe, expect, it } from 'vitest'
import type { Message } from '@/stores/history'
import { IN_PROGRESS_TURN_ID } from '@/utils/inProgressTurn'
import { ownPeople } from '@/utils/messagePeople'
import { mergeSharedTranscript } from '@/utils/sharedTranscript'
import { heldBeyond, withOlderRows } from '@/utils/transcriptMerge'

const ANA = 1
const BEN = 2
const at = (second: number) => new Date(Date.UTC(2026, 11, 29, 10, 0, second))

function row(
  id: number | string,
  role: 'user' | 'assistant',
  who: number,
  turn: number,
  second: number,
  over: Partial<Message> = {}
): Message {
  return {
    id: typeof id === 'number' ? `backend-${id}` : id,
    role,
    parts: [{ type: 'text', content: `text ${turn}` }],
    timestamp: at(second),
    people: ownPeople(role, who, turn),
    ...(typeof id === 'number' ? { backendMessageId: id } : {}),
    ...over,
  }
}

const merge = (loaded: Message[], current: Message[], fresh: string[] = []) =>
  mergeSharedTranscript(loaded, current, new Set(fresh), ANA)
const ids = (rows: Message[]) => rows.map((message) => message.id)

describe('mergeSharedTranscript', () => {
  it('shows what others wrote above and below the own turn, in the order of the server', () => {
    const own = row('q', 'user', ANA, 1, 2)
    const live = row('a', 'assistant', ANA, 1, 3, { isStreaming: true })
    const merged = merge(
      [row(10, 'user', BEN, 7, 1), row(11, 'user', ANA, 1, 2), row(12, 'user', BEN, 8, 4)],
      [own, live]
    )
    expect(ids(merged)).toEqual(['backend-10', 'q', 'backend-12', 'a'])
    expect(merged[3]).toBe(live)
    expect(merged[1].backendMessageId).toBe(11)
  })

  it('drops the old version of an edited first message, and keeps rows from further up', () => {
    const shown = [row(10, 'user', BEN, 7, 1), row(11, 'user', ANA, 1, 2)]
    const loaded = [row(11, 'user', ANA, 1, 2), row(12, 'user', BEN, 8, 4)]
    const whole = mergeSharedTranscript(loaded, shown, new Set(), ANA, true)
    expect(ids(whole)).toEqual(['backend-11', 'backend-12'])
    expect(ids(merge(loaded, shown))).toEqual(['backend-10', 'backend-11', 'backend-12'])
  })

  it('puts the stream in place of the row it already has', () => {
    const live = row('a', 'assistant', ANA, 1, 3, { isStreaming: true, backendMessageId: 12 })
    const merged = merge([row(11, 'user', ANA, 1, 2), row(12, 'assistant', ANA, 1, 3)], [live])
    expect(ids(merged)).toEqual(['backend-11', 'a'])
    expect(merged[1]).toBe(live)
  })

  it('takes over the stored answer and keeps the id and the steps of the page', () => {
    const local = row('a', 'assistant', ANA, 1, 3, { processingSteps: [] })
    const [merged] = merge(
      [row(12, 'assistant', ANA, 1, 3, { parts: [{ type: 'text', content: 'stored' }] })],
      [local]
    )
    expect(merged).toMatchObject({ id: 'a', backendMessageId: 12, processingSteps: [] })
    expect(merged.parts[0].content).toBe('stored')
  })

  it('never takes somebody else’s message for the own one, even with the same words', () => {
    const merged = merge([row(10, 'user', BEN, 1, 2)], [row('q', 'user', ANA, 1, 2)])
    expect(ids(merged)).toEqual(['backend-10', 'q'])
  })

  it('knows a question that was written while one person wrote here', () => {
    const local = row('q', 'user', ANA, 1, 2, { people: undefined })
    expect(ids(merge([row(11, 'user', ANA, 1, 3)], [local]))).toEqual(['q'])
    const later = row(11, 'user', ANA, 1, 2, { timestamp: at(600) })
    expect(merge([later], [local])).toHaveLength(2)
  })

  it('keeps a message that failed where it was written', () => {
    const failed = row('q', 'user', ANA, 5, 2, { status: 'failed' })
    const merged = merge([row(10, 'user', BEN, 7, 1), row(12, 'user', BEN, 8, 9)], [failed])
    expect(ids(merged)).toEqual(['backend-10', 'q', 'backend-12'])
  })

  it('drops what the server no longer lists, but nothing the page added meanwhile', () => {
    const gone = row(10, 'user', BEN, 7, 1)
    const torn = row('a', 'assistant', ANA, 5, 3)
    expect(merge([], [gone, torn])).toEqual([])
    expect(ids(merge([], [gone, torn], ['a']))).toEqual(['a'])
  })

  it('shows the cards of a turn once', () => {
    const cards = row(IN_PROGRESS_TURN_ID, 'assistant', ANA, 1, 3, { isStreaming: true })
    const live = row('a', 'assistant', ANA, 1, 3, { isStreaming: true })
    expect(ids(merge([cards], [live]))).toEqual(['a'])
    expect(ids(merge([cards], []))).toEqual([IN_PROGRESS_TURN_ID])
  })

  it('keeps an answer dimmed that is being replaced', () => {
    const [merged] = merge(
      [row(12, 'assistant', ANA, 1, 3)],
      [row(12, 'assistant', ANA, 1, 3, { isSuperseded: true })]
    )
    expect(merged.isSuperseded).toBe(true)
  })

  it('leaves the messages further up in place, unless there is a gap', () => {
    const shown = [row(1, 'user', BEN, 1, 1), row(2, 'user', BEN, 2, 2), row(3, 'user', BEN, 3, 3)]
    const next = [row(3, 'user', BEN, 3, 3), row(4, 'user', BEN, 4, 4)]
    const merged = merge(next, shown)
    expect(ids(merged)).toEqual(['backend-1', 'backend-2', 'backend-3', 'backend-4'])
    expect(heldBeyond(2, merged, 0, next)).toBe(4)
    expect(ids(merge([row(9, 'user', BEN, 9, 9)], shown))).toEqual(['backend-9'])
    expect(heldBeyond(2, next, 0, next)).toBeNull()
  })

  it('loads an older page without repeating a row', () => {
    const shown = [row(3, 'user', BEN, 3, 3)]
    const older = [row(2, 'user', BEN, 2, 2), row(3, 'user', BEN, 3, 3)]
    expect(ids(withOlderRows(older, shown))).toEqual(['backend-2', 'backend-3'])
  })
})
