import { describe, expect, it, vi } from 'vitest'
import { applyControlMessage, type LiveVoiceSocketHandlers } from '@/services/liveVoice/audio'
import { dropTakenBackTurn } from '@/services/liveVoice/takenBack'

function transcripts(frame: object): [string, string, boolean][] {
  const seen: [string, string, boolean][] = []
  const handlers = new Proxy(
    {
      onTranscript: (role: string, text: string, final: boolean) => seen.push([role, text, final]),
    },
    { get: (target, name) => Reflect.get(target, name) ?? (() => undefined) }
  ) as unknown as LiveVoiceSocketHandlers
  applyControlMessage(JSON.stringify(frame), handlers)
  return seen
}

describe('a bridge sentence the sidecar takes back', () => {
  it('reaches the chat as an empty final turn', () => {
    expect(transcripts({ type: 'transcript', role: 'assistant', text: '', final: true })).toEqual([
      ['assistant', '', true],
    ])
  })

  it('ignores an empty piece that is not final', () => {
    expect(transcripts({ type: 'transcript', role: 'assistant', text: '', final: false })).toEqual(
      []
    )
  })

  it('removes the open bubble of that speaker', () => {
    const open: { user?: string; assistant?: string } = { user: 'u1', assistant: 'a1' }
    const remove = vi.fn()

    expect(dropTakenBackTurn(open, 'assistant', '', remove)).toBe(true)
    expect(remove).toHaveBeenCalledWith('a1')
    expect(open).toEqual({ user: 'u1' })
  })

  it('shows nothing when no bubble is open', () => {
    const remove = vi.fn()

    expect(dropTakenBackTurn({}, 'assistant', ' ', remove)).toBe(true)
    expect(remove).not.toHaveBeenCalled()
  })

  it('leaves a turn with words alone', () => {
    const open = { assistant: 'a1' }
    const remove = vi.fn()

    expect(dropTakenBackTurn(open, 'assistant', 'Berlin.', remove)).toBe(false)
    expect(remove).not.toHaveBeenCalled()
    expect(open).toEqual({ assistant: 'a1' })
  })

  it('passes on whether Synaplan gave the answer', () => {
    const seen: boolean[] = []
    const handlers = new Proxy(
      {
        onTranscript: (_role: string, _text: string, _final: boolean, answer: boolean) =>
          seen.push(answer),
      },
      { get: (target, name) => Reflect.get(target, name) ?? (() => undefined) }
    ) as unknown as LiveVoiceSocketHandlers

    const frame = { type: 'transcript', role: 'assistant', text: 'Berlin.', final: true }
    applyControlMessage(JSON.stringify(frame), handlers)
    applyControlMessage(JSON.stringify({ ...frame, answer: true }), handlers)

    expect(seen).toEqual([false, true])
  })
})
