import { describe, expect, it } from 'vitest'
import { notePeople, type StreamCanvas, type TurnContext } from '@/components/chat/chatStreamTurns'
import type { StreamTurnOptions } from '@/components/chat/chatStreamTurns'
import type { Message } from '@/stores/history'
import { ownPeople } from '@/utils/messagePeople'

/** Whether the answer of a new turn is held back until the server starts it. */
function heldBack(
  text: string,
  options?: StreamTurnOptions,
  others = [{ userId: 2, name: 'Ki Nguyen' }],
  earlier?: Partial<Message>
): boolean {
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
  if (earlier) messages.unshift({ id: 'e', backendMessageId: 4, ...earlier } as Message)
  notePeople(ctx, { messageId: 'a' } as StreamCanvas, 9, { text, options })
  return messages.at(-1)?.people?.unasked === true
}

describe('notePeople', () => {
  it('holds an answer back when nobody called the AI', () => {
    expect(heldBack('See you on Monday')).toBe(true)
    expect(heldBack('@Ki Nguyen are you coming?')).toBe(true)
  })

  it.each<[string, string, StreamTurnOptions | undefined]>([
    ['its handle', '@AI when?', undefined],
    ['a reply', 'And in oak?', { quotedMessageId: 4 }],
    ['a tool', 'oak price', { asksAi: true }],
    ['a new wording', 'And in oak?', { linkVersion: { kind: 'edit', previousId: 4 } }],
  ])('announces it at once for %s', (_what, text, options) => {
    expect(heldBack(text, options)).toBe(false)
  })

  it('holds it back for a reply to a person and a new wording of what was said to them', () => {
    const said = {
      role: 'user',
      people: { ...ownPeople('user', 1, 3), amongPeople: true },
    } as const
    const others = [{ userId: 2, name: 'Ben' }]
    expect(heldBack('Sure?', { quotedMessageId: 4 }, others, said)).toBe(true)
    const link = { kind: 'edit', previousId: 4 } as const
    expect(heldBack('Tuesday', { linkVersion: link }, others, said)).toBe(true)
    expect(heldBack('Sure?', { quotedMessageId: 4 }, others, { role: 'assistant' })).toBe(false)
  })

  it('announces it at once while nobody else writes', () => {
    expect(heldBack('See you on Monday', undefined, [])).toBe(false)
  })
})
