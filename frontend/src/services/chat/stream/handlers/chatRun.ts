/**
 * A turn the chat loop took over reports its run in `chat_run` frames: the
 * plan, each step and tool, and how it ended. They feed the run card of the
 * answer being written. A run of an incognito turn is read through the tab's
 * session, and a run of a guest's turn through the guest's session.
 */
import { useChatRunsStore } from '@/stores/chatRuns'
import { useGuestStore } from '@/stores/guest'
import type { GuestTurn, MemberTurn, StreamHandlers, StreamStatusHandler } from '../streamTurn'

const chatRun: StreamStatusHandler<MemberTurn> = (data, turn) => {
  if (data.metadata === undefined) return
  useChatRunsStore().ingestStream(turn.messageId, turn.chatId, data.metadata, turn.incognito)
}

const guestChatRun: StreamStatusHandler<GuestTurn> = (data, turn) => {
  if (data.metadata === undefined) return
  const chatId = useGuestStore().chatId ?? undefined
  useChatRunsStore().ingestStream(turn.messageId, chatId, data.metadata, false)
}

export const chatRunHandlers: StreamHandlers<MemberTurn> = {
  chat_run: chatRun,
}

export const guestChatRunHandlers: StreamHandlers<GuestTurn> = {
  chat_run: guestChatRun,
}
