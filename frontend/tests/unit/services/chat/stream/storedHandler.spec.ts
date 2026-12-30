import { describe, expect, it } from 'vitest'
import { createMemberStreamHandler } from '@/services/chat/stream/streamUpdateHandler'
import { endsTurn } from '@/services/chat/stream/turnEnd'
import { ownPeople } from '@/utils/messagePeople'
import { assistantMessage, fakeMemberTurn } from './fakeTurn'

describe('message_stored', () => {
  it('ends the turn without an answer and marks the message as said to the others', () => {
    const turn = fakeMemberTurn()
    const said = assistantMessage({
      id: 'q',
      role: 'user',
      isStreaming: undefined,
      people: ownPeople('user', 1, 4242),
    })
    turn.history.messages.unshift(said)

    createMemberStreamHandler(turn)({ status: 'message_stored', messageId: 77 } as never)

    expect(said).toMatchObject({ backendMessageId: 77, people: { amongPeople: true } })
    expect(turn.history.removeMessage).toHaveBeenCalledWith('assistant-1')
    expect(turn.smoother.cancel).toHaveBeenCalled()
    expect(turn.chats.clearLocalTurnFinished).toHaveBeenCalledWith(42)
    expect(turn.outcome.saidToOthers).toHaveBeenCalledTimes(1)
    expect(turn.outcome.answerLater).not.toHaveBeenCalled()
    expect(turn.run.noteTerminal).toHaveBeenCalledTimes(1)
    expect(turn.run.release).toHaveBeenCalledTimes(1)
  })

  it('is one of the events that end a stream', () => {
    expect(endsTurn('message_stored')).toBe(true)
  })
})
