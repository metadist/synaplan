/**
 * A message that has to wait. In a chat several people write in, one answer
 * comes after the other: the server has stored the message and closes its
 * stream, and a worker answers it when its turn comes. The page picks that
 * answer up like one it lost in a reload.
 */
import { questionOfTurn } from '@/utils/messagePeople'
import type { MemberTurn, StreamHandlers, StreamStatusHandler } from '../streamTurn'

const messageWaiting: StreamStatusHandler<MemberTurn> = (data, turn) => {
  turn.smoother.cancel()
  turn.voice.stop()
  turn.status.clear()
  turn.history.removeMessage(turn.messageId)
  const question = questionOfTurn(turn.history.messages, turn.run.trackId())
  if (question?.people) {
    question.people = { ...question.people, waiting: true }
    question.backendMessageId = data.messageId
  }
  const chatId = turn.chats.streamingChatId()
  if (chatId) {
    turn.chats.clearLocalTurnFinished(chatId)
  }
  turn.outcome.answerLater()
  turn.run.release()
}

export const waitingHandlers: StreamHandlers<MemberTurn> = {
  message_waiting: messageWaiting,
}
