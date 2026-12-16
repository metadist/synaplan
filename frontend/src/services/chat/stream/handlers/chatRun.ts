/**
 * A turn the chat loop took over reports its run in `chat_run` frames: the
 * plan, each step and tool, and how it ended. They feed the run card of the
 * answer being written. A run of an incognito turn is read through the tab's
 * session, and a run of a guest's turn through the guest's session.
 */
import { useChatRunsStore } from '@/stores/chatRuns'
import { useGuestStore } from '@/stores/guest'
import type {
  GuestTurn,
  MemberTurn,
  StreamHandlers,
  StreamStatusHandler,
  StreamTurn,
} from '../streamTurn'

/**
 * The run took links off statements its pages do not back after the stream
 * had shown its answer: the bubble swaps the shown answer for the changed one.
 * An answer the bubble does not hold as sent is left as it is.
 */
export function applyCheckedAnswer(metadata: Record<string, unknown>, turn: StreamTurn): void {
  if (metadata.event !== 'run.checked') return
  const replaced = metadata.replaced
  if (typeof replaced !== 'object' || replaced === null) return
  const { from, to } = replaced as { from?: unknown; to?: unknown }
  if (typeof from !== 'string' || typeof to !== 'string') return
  const shown = from.trim()
  if (shown === '' || to.trim() === '') return
  const at = turn.text.content.lastIndexOf(shown)
  if (at < 0) return
  turn.text.content =
    turn.text.content.slice(0, at) + to.trim() + turn.text.content.slice(at + shown.length)
  turn.smoother.replace(turn.text.content)
}

const chatRun: StreamStatusHandler<MemberTurn> = (data, turn) => {
  if (data.metadata === undefined) return
  applyCheckedAnswer(data.metadata, turn)
  useChatRunsStore().ingestStream(turn.messageId, turn.chatId, data.metadata, turn.incognito)
}

const guestChatRun: StreamStatusHandler<GuestTurn> = (data, turn) => {
  if (data.metadata === undefined) return
  applyCheckedAnswer(data.metadata, turn)
  const chatId = useGuestStore().chatId ?? undefined
  useChatRunsStore().ingestStream(turn.messageId, chatId, data.metadata, false)
}

export const chatRunHandlers: StreamHandlers<MemberTurn> = {
  chat_run: chatRun,
}

export const guestChatRunHandlers: StreamHandlers<GuestTurn> = {
  chat_run: guestChatRun,
}
