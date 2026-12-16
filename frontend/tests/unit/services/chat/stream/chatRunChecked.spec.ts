import { describe, expect, it } from 'vitest'
import { applyCheckedAnswer } from '@/services/chat/stream/handlers/chatRun'
import { fakeTurn } from './fakeTurn'

const shown = 'Kagan works at Paris-Sud [NobelPrize.org](https://www.nobelprize.org/).'
const changed = 'Kagan won the prize [NobelPrize.org](https://www.nobelprize.org/).'

function checked(replaced: unknown): Record<string, unknown> {
  return { event: 'run.checked', run_id: 'run-1', unlinked: 1, replaced }
}

describe('applyCheckedAnswer', () => {
  it('swaps the streamed answer for the changed one and keeps what came before it', () => {
    const turn = fakeTurn()
    turn.text.content = `<think></think>Searching first.\n\n${shown}\n`

    applyCheckedAnswer(checked({ from: `${shown}\n`, to: changed }), turn)

    expect(turn.text.content).toBe(`<think></think>Searching first.\n\n${changed}\n`)
    expect(turn.smoother.replace).toHaveBeenLastCalledWith(turn.text.content)
  })

  it('replaces the last copy when the answer repeats an earlier line', () => {
    const turn = fakeTurn()
    turn.text.content = `${shown}\n\n${shown}`

    applyCheckedAnswer(checked({ from: shown, to: changed }), turn)

    expect(turn.text.content).toBe(`${shown}\n\n${changed}`)
  })

  it('leaves the bubble alone for a check without a correction or with text it does not hold', () => {
    const turn = fakeTurn()
    turn.text.content = shown

    applyCheckedAnswer({ event: 'run.checked', unlinked: 0 }, turn)
    applyCheckedAnswer(checked({ from: 'Something else.', to: changed }), turn)
    applyCheckedAnswer(checked({ from: shown, to: '   ' }), turn)
    applyCheckedAnswer(checked({ from: shown, to: 42 }), turn)
    applyCheckedAnswer(checked('not an object'), turn)
    applyCheckedAnswer({ event: 'step', replaced: { from: shown, to: changed } }, turn)

    expect(turn.text.content).toBe(shown)
    expect(turn.smoother.replace).not.toHaveBeenCalled()
  })
})
