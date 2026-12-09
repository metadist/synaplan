import { describe, expect, it } from 'vitest'
import { hasAnswerContent } from '@/services/chat/stoppedAnswer'

describe('what a stopped answer keeps', () => {
  it('keeps an answer that wrote a word', () => {
    expect(hasAnswerContent([{ type: 'text', content: 'Half an' }])).toBe(true)
  })

  it('keeps an answer that made something other than text', () => {
    expect(hasAnswerContent([{ type: 'code', content: 'echo 1' }])).toBe(true)
  })

  it('has nothing to keep when no word was written', () => {
    expect(hasAnswerContent([])).toBe(false)
    expect(hasAnswerContent([{ type: 'text', content: '  \n' }])).toBe(false)
  })

  it('does not keep a thought with no answer under it', () => {
    expect(
      hasAnswerContent([
        { type: 'thinking', content: 'Let me see' },
        { type: 'text', content: '' },
      ])
    ).toBe(false)
  })
})
