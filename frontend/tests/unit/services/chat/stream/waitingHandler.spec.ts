import { describe, expect, it, vi } from 'vitest'
import { waitingHandlers } from '@/services/chat/stream/handlers/waiting'
import { createMemberStreamHandler } from '@/services/chat/stream/streamUpdateHandler'
import { endsTurn } from '@/services/chat/stream/turnEnd'
import type { Message } from '@/stores/history'
import { ownPeople } from '@/utils/messagePeople'
import { assistantMessage, fakeMemberTurn } from './fakeTurn'

const question = (over: Partial<Message> = {}): Message =>
  assistantMessage({
    id: 'q',
    role: 'user',
    isStreaming: undefined,
    people: ownPeople('user', 1, 4242),
    ...over,
  })

describe('message_waiting', () => {
  it('ends the turn on this page and marks the question', () => {
    const turn = fakeMemberTurn()
    const own = question()
    const other = question({ id: 'other', people: ownPeople('user', 2, 9) })
    turn.history.messages.unshift(own, other)
    const stopVoice = vi.spyOn(turn.voice, 'stop')

    waitingHandlers.message_waiting?.({ status: 'message_waiting', messageId: 77 } as never, turn)

    expect(own).toMatchObject({ backendMessageId: 77, people: { waiting: true } })
    expect(other.people?.waiting).toBe(false)
    expect(turn.history.removeMessage).toHaveBeenCalledWith('assistant-1')
    expect(turn.smoother.cancel).toHaveBeenCalled()
    expect(stopVoice).toHaveBeenCalled()
    expect(turn.chats.clearLocalTurnFinished).toHaveBeenCalledWith(42)
    expect(turn.outcome.answerLater).toHaveBeenCalledTimes(1)
    expect(turn.run.release).toHaveBeenCalledTimes(1)
  })

  it('is one of the events that end a stream', () => {
    expect(['complete', 'error', 'message_waiting'].every(endsTurn)).toBe(true)
    expect(endsTurn('data')).toBe(false)
    expect(endsTurn(undefined)).toBe(false)
  })

  it('is told to the run the page follows', () => {
    const turn = fakeMemberTurn()
    createMemberStreamHandler(turn)({ status: 'message_waiting', messageId: 77 } as never)
    expect(turn.run.noteTerminal).toHaveBeenCalledTimes(1)
    expect(turn.outcome.answerLater).toHaveBeenCalledTimes(1)
  })
})
