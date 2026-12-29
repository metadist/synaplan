import type { Message, TaskCardKind, TaskCardState } from '@/stores/history'
import { isTaskCardKind, isTaskCardState } from '@/stores/taskCard'
import { cardTraceFrom, type CardTraceWire } from '@/utils/cardTrace'
import { personOf, type PeopledMessage } from '@/utils/messagePeople'
import { stripStoredAdminDiagnostics } from '@/utils/storedAdminDiagnostics'

/** In-progress turn payload from GET /chats/{id}/messages (#1142 / #1343). */
export interface ApiInProgressTurn {
  reply_node: string
  /** The message this turn answers. */
  questionId?: number
  cards: Array<
    {
      nodeId: string
      capability: string
      kind: string
      state: string
      text?: string | null
      url?: string | null
      error?: string | null
      query?: string | null
      resultsCount?: number | null
      type?: string | null
    } & CardTraceWire
  >
}

/** Stable client id for the synthesized in-progress assistant bubble (#1142). */
export const IN_PROGRESS_TURN_ID = 'in-progress-turn'

/**
 * Issue #1142 / #1343: build a provisional assistant message from the
 * in-progress turn payload so that reloading (or returning to) a chat while a
 * multi-task turn is still running shows the running/completed task cards —
 * including settled text/url/error — instead of only the bare user prompt. The
 * real assistant message replaces this on the next reload once the turn
 * completes and its OUT row exists.
 *
 * The bubble carries a fixed synthetic id (never `backend-*`), so it can't
 * collide with a persisted row and is ignored by the reconcile path (which
 * keys on `backendMessageId`). In a chat several people write in it belongs to
 * whoever asked `question`.
 */
export function mapInProgressTurn(turn: ApiInProgressTurn, question?: PeopledMessage): Message {
  const cards = turn.cards.map((c) => ({
    nodeId: c.nodeId,
    capability: c.capability,
    kind: isTaskCardKind(c.kind) ? c.kind : ('text' as TaskCardKind),
    state: isTaskCardState(c.state) ? c.state : ('running' as TaskCardState),
    text: typeof c.text === 'string' ? c.text : '',
    ...(typeof c.url === 'string' && c.url ? { url: c.url } : {}),
    ...(typeof c.error === 'string' && c.error
      ? { error: stripStoredAdminDiagnostics(c.error) }
      : {}),
    ...(typeof c.query === 'string' && c.query ? { query: c.query } : {}),
    ...(typeof c.resultsCount === 'number' && c.resultsCount > 0
      ? { resultsCount: c.resultsCount }
      : {}),
    ...(typeof c.type === 'string' && c.type ? { mediaType: c.type } : {}),
    ...cardTraceFrom(c),
  }))

  return {
    id: IN_PROGRESS_TURN_ID,
    role: 'assistant',
    parts: [{ type: 'text', content: '' }],
    timestamp: new Date(),
    isStreaming: true,
    modelLabel: 'AI',
    wasMultitask: true,
    ...(question?.people && {
      people: {
        ...question.people,
        authorId: null,
        replyTo: personOf(question.people),
        waiting: false,
      },
    }),
    taskPlan: {
      active: true,
      replyNode: turn.reply_node,
      cards,
    },
  }
}
