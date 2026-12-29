import { describe, expect, it } from 'vitest'
import {
  hasAnswer,
  isOwnTurn,
  ownPeople,
  peopleFields,
  questionBefore,
  questionOfTurn,
  type MessagePeople,
} from '@/utils/messagePeople'

const ANA = 1
const BEN = 2

type Row = { id: string; role: string; people?: MessagePeople }
const asked = (id: string, who: number, turn: number): Row => ({
  id,
  role: 'user',
  people: ownPeople('user', who, turn),
})
const answered = (id: string, who: number, turn: number): Row => ({
  id,
  role: 'assistant',
  people: ownPeople('assistant', who, turn),
})

describe('peopleFields', () => {
  it('leaves a message of an ordinary chat without people', () => {
    expect(peopleFields({})).toEqual({})
    expect(peopleFields({ authorId: null, replyTo: null, waiting: false })).toEqual({})
  })

  it('takes over who wrote it and what became of it', () => {
    expect(peopleFields({ authorId: BEN, trackId: 7, waiting: true })).toEqual({
      people: {
        authorId: BEN,
        replyTo: null,
        trackId: 7,
        waiting: true,
        unanswered: false,
        stopped: false,
      },
    })
  })
})

describe('isOwnTurn', () => {
  it('takes every message of an ordinary chat for the reader’s own', () => {
    expect(isOwnTurn({}, ANA)).toBe(true)
    expect(isOwnTurn({}, null)).toBe(true)
  })

  it('goes by the person who asked, on the question and on its answer', () => {
    expect(isOwnTurn(asked('q', BEN, 1), BEN)).toBe(true)
    expect(isOwnTurn(answered('a', BEN, 1), BEN)).toBe(true)
    expect(isOwnTurn(asked('q', BEN, 1), ANA)).toBe(false)
    expect(isOwnTurn(answered('a', BEN, 1), ANA)).toBe(false)
    expect(isOwnTurn(answered('a', BEN, 1), null)).toBe(false)
  })
})

describe('the question of an answer', () => {
  it('is the message before it in an ordinary chat', () => {
    const rows: Row[] = [
      { id: 'q1', role: 'user' },
      { id: 'a1', role: 'assistant' },
      { id: 'q2', role: 'user' },
      { id: 'a2', role: 'assistant' },
    ]
    expect(questionBefore(rows, 3)?.id).toBe('q2')
    expect(questionBefore(rows, 1)?.id).toBe('q1')
    expect(questionBefore(rows, 0)).toBeNull()
    expect(questionBefore(rows, -1)).toBeNull()
  })

  it('is the one of its own turn when others wrote in between', () => {
    const rows = [
      asked('ana-1', ANA, 1),
      asked('ben', BEN, 2),
      asked('ana-2', ANA, 3),
      answered('to-ana', ANA, 1),
    ]
    expect(questionBefore(rows, 3)?.id).toBe('ana-1')
  })

  it('is the last one of that person when the turn is not known, never somebody else’s', () => {
    const answer = answered('to-ana', ANA, 1)
    answer.people!.trackId = null
    expect(questionBefore([asked('ana', ANA, 9), asked('ben', BEN, 2), answer], 2)?.id).toBe('ana')
    expect(questionBefore([asked('ben', BEN, 2), answer], 1)).toBeNull()
  })
})

describe('questionOfTurn', () => {
  it('is the last question of an ordinary chat', () => {
    expect(
      questionOfTurn(
        [
          { role: 'user', id: 1 },
          { role: 'assistant', id: 2 },
        ] as never,
        5
      )
    ).toEqual({ role: 'user', id: 1 })
  })

  it('passes over what others wrote meanwhile', () => {
    const rows = [asked('ana', ANA, 1), asked('ben', BEN, 2)]
    expect(questionOfTurn(rows, 1)?.id).toBe('ana')
    expect(questionOfTurn(rows, 3)).toBeUndefined()
  })
})

describe('hasAnswer', () => {
  it('knows the answer of the same person and turn only', () => {
    const question = asked('ana', ANA, 1)
    expect(hasAnswer([question, answered('a', ANA, 1)], question)).toBe(true)
    expect(hasAnswer([question, answered('b', BEN, 1)], question)).toBe(false)
    expect(hasAnswer([question, answered('c', ANA, 2)], question)).toBe(false)
  })
})
