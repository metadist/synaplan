import { describe, expect, it } from 'vitest'
import { continuationHandlers } from '@/services/chat/stream/handlers/continuation'
import { assistantMessage, fakeContinueTurn } from './fakeTurn'

/**
 * A cut-off answer may stop inside a word. The server takes the last word off
 * and the rest writes it again; the first chunk says so, and the bubble does
 * the same before it appends.
 */
function continued(shown: string) {
  const turn = fakeContinueTurn(assistantMessage())
  turn.text.content = shown
  return turn
}

describe('the seam of a continued answer', () => {
  it('replaces the unfinished last word with the rest', () => {
    const turn = continued('into blades and arrow')

    continuationHandlers.data(
      { status: 'data', chunk: 'arrowheads,', seam: { dropped: 'arrow', space: ' ' } },
      turn
    )
    continuationHandlers.data({ status: 'data', chunk: ' and more.' }, turn)

    expect(turn.text.content).toBe('into blades and arrowheads, and more.')
    expect(turn.smoother.replace).toHaveBeenCalledWith('into blades and arrowheads,')
    expect(turn.smoother.push).toHaveBeenLastCalledWith('into blades and arrowheads, and more.')
  })

  it('puts back the line break a bubble shows the answer without', () => {
    const turn = continued('## Roman glass')

    continuationHandlers.data(
      { status: 'data', chunk: 'Glassblowing.', seam: { dropped: '', space: '\n\n' } },
      turn
    )

    expect(turn.text.content).toBe('## Roman glass\n\nGlassblowing.')
  })

  it('appends to an answer that keeps its last word', () => {
    const turn = continued('Few')

    continuationHandlers.data(
      { status: 'data', chunk: ' inventions.', seam: { dropped: '', space: '' } },
      turn
    )

    expect(turn.text.content).toBe('Few inventions.')
  })

  it('leaves the text alone when the bubble does not end in the word taken off', () => {
    const turn = continued('into blades')

    continuationHandlers.data(
      { status: 'data', chunk: 'arrowheads', seam: { dropped: 'arrow', space: ' ' } },
      turn
    )

    expect(turn.text.content).toBe('into blades arrowheads')
  })
})
