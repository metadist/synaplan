import { describe, expect, it } from 'vitest'
import type { Message } from '@/stores/history'
import { quoteOfAnswer } from '@/utils/quoteOfAnswer'

const answer = (...texts: string[]): Message => ({
  id: 'a',
  role: 'assistant',
  parts: texts.map((content) => ({ type: 'text', content })),
  timestamp: new Date(0),
  backendMessageId: 12,
})

describe('quoteOfAnswer', () => {
  it('quotes the first words without their markup and names the answer', () => {
    const text = '<think>hm</think>## Loans\n\n- **Bank A** is [cheapest](https://a.example)\n'
    expect(quoteOfAnswer(answer(text), 'an answer')).toEqual({
      text: 'Loans Bank A is cheapest',
      messageId: 12,
      role: 'assistant',
    })
  })

  it('cuts a long answer', () => {
    const { text } = quoteOfAnswer(answer('word '.repeat(200)), 'an answer')
    expect(text).toHaveLength(200)
    expect(text.endsWith('…')).toBe(true)
  })

  it('calls an answer without words by the fallback', () => {
    expect(quoteOfAnswer(answer(), 'an answer').text).toBe('an answer')
  })
})
