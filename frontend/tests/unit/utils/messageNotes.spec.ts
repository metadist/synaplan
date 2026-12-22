import { describe, expect, it } from 'vitest'
import { adoptNotes, markProjectFull, noteFields } from '@/utils/messageNotes'
import { mapApiMessageRow, reconcileLocalMessage } from '@/utils/messageMapper'
import type { Message } from '@/stores/history'

const message = (overrides: Partial<Message> = {}): Message =>
  ({
    id: 'm1',
    role: 'user',
    parts: [{ type: 'text', content: 'Here is the contract.' }],
    timestamp: new Date('2026-12-08T10:00:00Z'),
    ...overrides,
  }) as Message

describe('message notes', () => {
  it('keeps the project-full mark of a stored row, for the person and for the answer', () => {
    expect(noteFields('user', { projectFull: true }).projectFull).toBe(true)
    expect(noteFields('assistant', { projectFull: true }).projectFull).toBe(true)
  })

  it('leaves a row without the mark silent', () => {
    expect(noteFields('user', {}).projectFull).toBeUndefined()
    expect(noteFields('user', { projectFull: false }).projectFull).toBeUndefined()
    expect(noteFields('user', { projectFull: null }).projectFull).toBeUndefined()
  })

  it('keeps a failed voice reply on the answer only, and only a known reason', () => {
    expect(noteFields('assistant', { voiceReplyFailed: 'rate_limited' }).voiceReplyFailed).toBe(
      'rate_limited'
    )
    expect(
      noteFields('user', { voiceReplyFailed: 'rate_limited' }).voiceReplyFailed
    ).toBeUndefined()
    expect(
      noteFields('assistant', { voiceReplyFailed: 'nonsense' }).voiceReplyFailed
    ).toBeUndefined()
  })

  it('carries the notes of the stored message onto the streamed one', () => {
    const local = message({ role: 'assistant' })

    adoptNotes(local, { projectFull: true, voiceReplyFailed: 'provider_error' })

    expect(local.projectFull).toBe(true)
    expect(local.voiceReplyFailed).toBe('provider_error')
  })

  it('does not take a note away that the stream already set', () => {
    const local = message({ role: 'assistant', projectFull: true, voiceReplyFailed: 'empty_text' })

    adoptNotes(local, {})

    expect(local.projectFull).toBe(true)
    expect(local.voiceReplyFailed).toBe('empty_text')
  })

  it('marks the message of the person that the running answer replies to', () => {
    const earlier = message({ id: 'u0' })
    const asked = message({ id: 'u1' })
    const answer = message({ id: 'a1', role: 'assistant' })

    markProjectFull([earlier, message({ id: 'a0', role: 'assistant' }), asked, answer], 'a1')

    expect(asked.projectFull).toBe(true)
    expect(earlier.projectFull).toBeUndefined()
    expect(answer.projectFull).toBeUndefined()
  })

  it('marks nothing when the answer is unknown or has no question before it', () => {
    const answer = message({ id: 'a1', role: 'assistant' })
    const other = message({ id: 'u1' })

    markProjectFull([answer, other], 'a1')
    markProjectFull([other], 'missing')

    expect(answer.projectFull).toBeUndefined()
    expect(other.projectFull).toBeUndefined()
  })
})

describe('the cut-off mark in the message mapper', () => {
  const row = (direction: string, truncated?: boolean) =>
    mapApiMessageRow({ id: 9, direction, text: 'Half an', timestamp: 1765540000, truncated })

  it('survives a reload on the answer only', () => {
    expect(row('OUT', true).truncated).toBe(true)
    expect(row('OUT', false).truncated).toBeUndefined()
    expect(row('OUT').truncated).toBeUndefined()
    expect(row('IN', true).truncated).toBeUndefined()
  })

  it('does not come back from a row read before the answer was finished', () => {
    const local = message({ id: 'a1', role: 'assistant', backendMessageId: 9, truncated: false })

    reconcileLocalMessage(local, row('OUT', true))

    expect(local.truncated).toBe(false)
  })
})

describe('the project-full mark in the message mapper', () => {
  it('reaches the message from a stored row of the person', () => {
    const mapped = mapApiMessageRow({
      id: 5,
      direction: 'IN',
      text: 'Here is the contract.',
      timestamp: 1765540000,
      projectFull: true,
    })

    expect(mapped.projectFull).toBe(true)
  })

  it('stays off a row that does not carry it', () => {
    const mapped = mapApiMessageRow({
      id: 5,
      direction: 'IN',
      text: 'Here is the contract.',
      timestamp: 1765540000,
      projectFull: false,
    })

    expect(mapped.projectFull).toBeUndefined()
  })

  it('reaches the streamed answer when the stored answer carries it', () => {
    const local = message({ id: 'a1', role: 'assistant', backendMessageId: 9 })
    const persisted = mapApiMessageRow({
      id: 9,
      direction: 'OUT',
      text: 'Here is the memo.',
      timestamp: 1765540000,
      projectFull: true,
    })

    reconcileLocalMessage(local, persisted)

    expect(local.projectFull).toBe(true)
  })
})
