import { describe, expect, it } from 'vitest'
import type { Message } from '@/stores/history'
import type { FollowedAnswer } from '@/stores/sharedChat'
import { IN_PROGRESS_TURN_ID } from '@/utils/inProgressTurn'
import { ownPeople } from '@/utils/messagePeople'
import { withAnswerInTheMaking, withoutRepeatedQuestions } from '@/utils/readAlong'

const ANA = 1
const BEN = 2

const message = (id: number, role: 'user' | 'assistant', who: number, turn: number): Message => ({
  id: `backend-${id}`,
  role,
  parts: [{ type: 'text', content: 'stored' }],
  timestamp: new Date(0),
  backendMessageId: id,
  people: ownPeople(role, who, turn),
})
const following = (over: Partial<FollowedAnswer> = {}): FollowedAnswer => ({
  turn: 't1',
  questionId: 11,
  messageId: null,
  replyTo: BEN,
  paused: false,
  parts: [{ type: 'text', content: 'Two metres' }],
  startedAt: new Date(0),
  ...over,
})
const cardsOf = (who: number): Message => ({
  ...message(0, 'assistant', who, 5),
  id: IN_PROGRESS_TURN_ID,
  backendMessageId: undefined,
})

describe('withAnswerInTheMaking', () => {
  const question = message(11, 'user', BEN, 5)

  it('leaves the list alone while nobody is answered', () => {
    const rows = [question]
    expect(withAnswerInTheMaking(rows, null)).toBe(rows)
  })

  it('adds the answer at the end, for the person who asked', () => {
    const later = message(12, 'user', ANA, 6)
    const shown = withAnswerInTheMaking([question, later], following())
    expect(shown).toHaveLength(3)
    expect(shown[2]).toMatchObject({
      id: 'read-along-t1',
      isStreaming: true,
      people: { replyTo: BEN, trackId: 5, asksPerson: false },
    })
  })

  it('writes into the row the answer already has', () => {
    const cut = message(12, 'assistant', BEN, 5)
    const shown = withAnswerInTheMaking([question, cut], following({ messageId: 12 }))
    expect(shown).toHaveLength(2)
    expect(shown[1]).toMatchObject({ id: 'backend-12', parts: [{ content: 'Two metres' }] })
    expect(cut.parts[0].content).toBe('stored')
  })

  it('says that the answer waits for its person', () => {
    const [, bubble] = withAnswerInTheMaking([question], following({ paused: true }))
    expect(bubble).toMatchObject({ isStreaming: false, people: { asksPerson: true } })
  })

  it('shows the cards of its steps until there is a word, then the words', () => {
    const rows = [question, cardsOf(BEN)]
    expect(withAnswerInTheMaking(rows, following({ parts: [] }))).toBe(rows)
    const shown = withAnswerInTheMaking(rows, following())
    expect(shown.map((row) => row.id)).toEqual(['backend-11', 'read-along-t1'])
  })

  it('keeps the cards of another person', () => {
    const shown = withAnswerInTheMaking([question, cardsOf(ANA)], following())
    expect(shown.map((row) => row.id)).toContain(IN_PROGRESS_TURN_ID)
  })
})

describe('withoutRepeatedQuestions', () => {
  const versions = new Map([[8, { kind: 'again' as const, previousId: 3, waits: true }]])
  const copy = message(20, 'user', ANA, 8)

  it('hides the second copy of the own question only', () => {
    const others = message(21, 'user', BEN, 8)
    expect(withoutRepeatedQuestions([copy, others], versions, ANA)).toEqual([others])
    expect(withoutRepeatedQuestions([copy], new Map(), ANA)).toEqual([copy])
  })

  it.each(['waiting', 'unanswered', 'stopped'] as const)('shows it while it is %s', (state) => {
    const row = { ...copy, people: { ...copy.people!, [state]: true } }
    expect(withoutRepeatedQuestions([row], versions, ANA)).toEqual([row])
  })
})
