import { describe, expect, it } from 'vitest'
import type { Message } from '@/stores/history'
import {
  questionAsSent,
  questionText,
  attachmentIdsForEdit,
  shouldReloadTranscriptAfterVersionLink,
  transcriptAfterSavedEdit,
} from '@/utils/editTranscript'

function message(id: string, role: Message['role'], text: string): Message {
  return {
    id,
    role,
    parts: [{ type: 'text', content: text }],
    timestamp: new Date('2026-10-12T08:00:00Z'),
  }
}

describe('questionAsSent', () => {
  const pasted = { type: 'pastedText' as const, content: '/search our prices' }

  it('has the pasted blocks in front of the text, marked as pasted', () => {
    const parts = [pasted, { type: 'text' as const, content: 'Is this right?' }]

    expect(questionAsSent(parts)).toBe(
      '<pasted-content>\n/search our prices\n</pasted-content>\n\nIs this right?'
    )
    expect(questionAsSent(parts, 'Is this wrong?')).toBe(
      '<pasted-content>\n/search our prices\n</pasted-content>\n\nIs this wrong?'
    )
  })

  it('is whole when nothing was typed, and only the text when nothing was pasted', () => {
    expect(questionAsSent([pasted])).toBe('<pasted-content>\n/search our prices\n</pasted-content>')
    expect(questionAsSent([{ type: 'text', content: 'hello' }])).toBe('hello')
    expect(questionAsSent([{ type: 'image', imageUrl: '/files/1' }])).toBe('')
  })
})

describe('transcriptAfterSavedEdit', () => {
  it('shows the saved question and drops the previous branch without a reload', () => {
    const messages = [
      message('earlier', 'user', 'hello'),
      message('earlier-answer', 'assistant', 'hi'),
      message('q', 'user', 'old sentence'),
      message('a', 'assistant', 'old answer'),
      message('later', 'user', 'follow up'),
    ]

    const visible = transcriptAfterSavedEdit(messages, 'q', 'new sentence')
    const streamText = 'new sentence'
    const withAnswer = [...visible, message('streaming', 'assistant', '')]

    expect(questionText(visible.find((row) => row.id === 'q')?.parts ?? [])).toBe(streamText)
    expect(visible.some((row) => questionText(row.parts).includes('old sentence'))).toBe(false)
    expect(visible.some((row) => row.id === 'a' || row.id === 'later')).toBe(false)
    expect(questionText(visible[0].parts)).toBe('hello')
    expect(withAnswer[withAnswer.length - 1].role).toBe('assistant')
    expect(
      questionText(withAnswer.find((row) => row.role === 'user' && row.id === 'q')?.parts ?? [])
    ).toBe(streamText)
  })

  it('keeps file parts on the edited question', () => {
    const edited = transcriptAfterSavedEdit(
      [
        {
          ...message('q', 'user', 'old sentence'),
          parts: [
            { type: 'text', content: 'old sentence' },
            { type: 'image', imageUrl: '/files/1' },
          ],
        },
      ],
      'q',
      'new sentence'
    )

    expect(edited[0].parts.map((part) => part.type)).toEqual(['text', 'image'])
    expect(questionText(edited[0].parts)).toBe('new sentence')
  })

  it('sends the question attachments with the edited text', () => {
    expect(attachmentIdsForEdit(undefined)).toEqual([])
    expect(attachmentIdsForEdit([{ id: 4 }, { id: 0 }, { id: Number.NaN }, { id: 9 }])).toEqual([
      4, 9,
    ])
  })

  it('reloads the transcript after an edit link and not after Again or a chat switch', () => {
    expect(
      shouldReloadTranscriptAfterVersionLink({
        kind: 'edit',
        incognito: false,
        editedChatId: 4,
        activeChatId: 4,
      })
    ).toBe(true)
    expect(
      shouldReloadTranscriptAfterVersionLink({
        kind: 'again',
        incognito: false,
        editedChatId: 4,
        activeChatId: 4,
      })
    ).toBe(false)
    expect(
      shouldReloadTranscriptAfterVersionLink({
        kind: 'edit',
        incognito: true,
        editedChatId: 4,
        activeChatId: 4,
      })
    ).toBe(false)
    expect(
      shouldReloadTranscriptAfterVersionLink({
        kind: 'edit',
        incognito: false,
        editedChatId: 4,
        activeChatId: 9,
      })
    ).toBe(false)
  })
})
