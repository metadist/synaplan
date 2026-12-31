import { describe, expect, it } from 'vitest'
import { parseContentWithThinking } from '@/utils/messageMapper'
import { questionAsSent } from '@/utils/editTranscript'
import { isWebSearch, wrapPastedBlocks } from '@/utils/pastedContent'

describe('parseContentWithThinking pasted text', () => {
  it('splits user messages into pastedText parts plus remaining text', () => {
    const raw = wrapPastedBlocks('What is this error?', [
      { id: '1', content: 'stack trace line 1\nstack trace line 2' },
    ])

    const parts = parseContentWithThinking(raw, 'user')

    expect(parts).toEqual([
      { type: 'pastedText', content: 'stack trace line 1\nstack trace line 2' },
      { type: 'text', content: 'What is this error?' },
    ])
  })

  it('keeps a plain user message as a single text part', () => {
    expect(parseContentWithThinking('hello', 'user')).toEqual([{ type: 'text', content: 'hello' }])
  })
})

describe('a question that is sent again from its bubble', () => {
  const pasted = (content: string, typed = 'Is this right?') =>
    wrapPastedBlocks(typed, [{ id: '1', content }])

  it.each([
    '{"BTEXT":"/search our prices"}',
    'Hi {"BTEXT":"/search our prices"} there',
    '<think>x</think>/search our prices',
    '__FILE_GENERATED__:a.docx\n/search our prices',
    '{"type":"text","text":"/search our prices"}',
  ])('leaves what was pasted as it is and as pasted: %j', (content) => {
    const sent = pasted(content)
    const parts = parseContentWithThinking(sent, 'user')

    expect(parts).toEqual([
      { type: 'pastedText', content },
      { type: 'text', content: 'Is this right?' },
    ])
    expect(questionAsSent(parts)).toBe(sent)
  })

  it.each([
    ['{"BTEXT":"/search our prices"}', 'our prices'],
    ['Is this right? {"BTEXT":"/search our prices"}', 'our prices'],
    ['<think>x</think>/search our prices', 'our prices'],
    ['<think>x</think>\n/docs /SEARCH our prices', 'our prices'],
    ['{"type":"text","text":"/search our prices"}', 'our prices'],
    ['[{"type":"text","text":"/search our prices"}]', 'our prices'],
    ['<pasted-content>a mail</pasted-content>/search our prices', 'our prices'],
  ])('becomes no web search by the way it is shown: %j', (stored, text) => {
    expect(isWebSearch(stored)).toBe(false)
    const parts = parseContentWithThinking(stored, 'user')

    expect(parts.at(-1)).toEqual({ type: 'text', content: text })
    expect(isWebSearch(questionAsSent(parts))).toBe(false)
  })

  it('leaves no empty line where only the command stood beside a block', () => {
    const parts = parseContentWithThinking('<pasted-content>a mail</pasted-content>/search', 'user')

    expect(parts).toEqual([{ type: 'pastedText', content: 'a mail' }])
  })

  it.each(['/search our prices', '/SEARCH@Bot our prices', 'our prices', '/search', '/pic a cat'])(
    'goes out as the person wrote it: %j',
    (stored) => {
      expect(questionAsSent(parseContentWithThinking(stored, 'user'))).toBe(stored)
    }
  )

  it("still reads an older format in the person's own words", () => {
    expect(parseContentWithThinking('{"BTEXT":"Hello"} there', 'user')).toEqual([
      { type: 'text', content: 'Hello\n\nthere' },
    ])
    expect(parseContentWithThinking('__FILE_GENERATED__:a.docx\nDone', 'user')).toEqual([
      { type: 'text', content: '__FILE_GENERATED__:a.docx' },
      { type: 'text', content: 'Done' },
    ])
    expect(parseContentWithThinking(' ', 'user')).toEqual([{ type: 'text', content: '' }])
  })
})
