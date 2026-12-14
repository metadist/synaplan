/**
 * A turn the chat loop took over reports its run in `chat_run` frames: the
 * plan, each step and tool, and how it ended. They feed the run card of the
 * answer being written. Signed-in turns only: a guest turn never runs on the
 * loop. A run of an incognito turn is read through the tab's session.
 */
import { useChatRunsStore } from '@/stores/chatRuns'
import type { MemberTurn, StreamHandlers, StreamStatusHandler } from '../streamTurn'

const chatRun: StreamStatusHandler<MemberTurn> = (data, turn) => {
  if (data.metadata === undefined) return
  useChatRunsStore().ingestStream(turn.messageId, turn.chatId, data.metadata, turn.incognito)
}

export const chatRunHandlers: StreamHandlers<MemberTurn> = {
  chat_run: chatRun,
}
