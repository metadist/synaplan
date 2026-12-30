import { describe, expect, it } from 'vitest'
import { notePeople, type StreamCanvas, type TurnContext } from '@/components/chat/chatStreamTurns'
import type { StreamTurnOptions } from '@/components/chat/chatStreamTurns'
import type { Message } from '@/stores/history'
import { ownPeople } from '@/utils/messagePeople'

/** Whether the answer of a new turn is held back until the server starts it. */
function heldBack(text: string, options?: StreamTurnOptions, others = [{ userId: 2 }]): boolean {
  const messages = [
    { id: 'q', role: 'user' },
    { id: 'a', role: 'assistant' },
  ] as Message[]
  const ctx = {
    history: { messages },
    shared: {
      active: true,
      readerId: 1,
      others,
      peopleOfNewTurn: (role: 'user' | 'assistant', trackId: number) => ownPeople(role, 1, trackId),
    },
  } as unknown as TurnContext
  notePeople(ctx, { messageId: 'a' } as StreamCanvas, 9, { text, options })
  return messages[1].people?.unasked === true
}

describe('notePeople', () => {
  it('holds an answer back when nobody called the AI', () => {
    expect(heldBack('See you on Monday')).toBe(true)
  })

  it.each<[string, string, StreamTurnOptions | undefined]>([
    ['its handle', '@AI when?', undefined],
    ['a reply', 'And in oak?', { quotedMessageId: 4 }],
    ['a tool', 'oak price', { asksAi: true }],
    ['a new wording', 'And in oak?', { linkVersion: { kind: 'edit', previousId: 4 } }],
  ])('announces it at once for %s', (_what, text, options) => {
    expect(heldBack(text, options)).toBe(false)
  })

  it('announces it at once while nobody else writes', () => {
    expect(heldBack('See you on Monday', undefined, [])).toBe(false)
  })
})
