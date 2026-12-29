import { describe, expect, it } from 'vitest'
import type { Message } from '@/stores/history'
import type { FollowedAnswer } from '@/stores/sharedChat'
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
})

describe('withoutRepeatedQuestions', () => {
  const askedAgain = new Set([8])
  const copy = message(20, 'user', ANA, 8)

  it('hides the second copy of the own question only', () => {
    const others = message(21, 'user', BEN, 8)
    expect(withoutRepeatedQuestions([copy, others], askedAgain, ANA)).toEqual([others])
    expect(withoutRepeatedQuestions([copy], new Set(), ANA)).toEqual([copy])
  })

  it.each(['waiting', 'unanswered', 'stopped'] as const)('shows it while it is %s', (state) => {
    const row = { ...copy, people: { ...copy.people!, [state]: true } }
    expect(withoutRepeatedQuestions([row], askedAgain, ANA)).toEqual([row])
  })
})
