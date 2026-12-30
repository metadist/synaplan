/**
 * A message to the other people in the chat. The server has stored it and
 * closes its stream: the AI was not asked, so no answer comes.
 */
import { questionOfTurn } from '@/utils/messagePeople'
import type { MemberTurn, StreamHandlers, StreamStatusHandler } from '../streamTurn'

const messageStored: StreamStatusHandler<MemberTurn> = (data, turn) => {
  turn.smoother.cancel()
  turn.voice.stop()
  turn.status.clear()
  turn.history.removeMessage(turn.messageId)
  const said = questionOfTurn(turn.history.messages, turn.run.trackId())
  if (said?.people) {
    said.people = { ...said.people, amongPeople: true }
    said.backendMessageId = data.messageId
  }
  const chatId = turn.chats.streamingChatId()
  if (chatId) {
    turn.chats.clearLocalTurnFinished(chatId)
  }
  turn.outcome.saidToOthers()
  turn.run.release()
}

export const storedHandlers: StreamHandlers<MemberTurn> = {
  message_stored: messageStored,
}
