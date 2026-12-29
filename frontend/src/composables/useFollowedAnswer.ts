import { reactive } from 'vue'
import { useI18n } from 'vue-i18n'
import type { AnswerInTheMaking } from '@/services/api/sharedChatApi'
import { paintStreamedAnswer } from '@/services/chat/stream/streamedAnswer'
import type { ProcessingIndicator } from '@/services/chat/stream/streamTurn'
import type { Message } from '@/stores/history'
import { useSharedChatStore } from '@/stores/sharedChat'
import { createSmoothStream, type SmoothStream } from '@/utils/smoothStream'

/** How long the words of one piece take to appear. */
const FLOW_MS = 700

/** The status line belongs to the person who asked: nothing of it shows here. */
const SILENT: ProcessingIndicator = {
  set: () => {},
  clear: () => {},
  current: () => '',
  metadata: () => ({}),
}

/**
 * The words of an answer somebody else is getting, piece by piece: which part
 * of it is here already, and the bubble it is painted into.
 */
export function useFollowedAnswer() {
  const { t } = useI18n()
  const shared = useSharedChatStore()

  let cursor: { turn: string; seq: number } | null = null
  let text = ''
  let bubble: Message | null = null
  let smoother: SmoothStream | null = null

  function drop(): void {
    smoother?.cancel()
    smoother = null
    bubble = null
    cursor = null
    text = ''
    shared.answer = null
  }

  function publish(answer: AnswerInTheMaking): void {
    if (!bubble) return
    shared.answer = {
      turn: answer.turn,
      questionId: answer.questionId,
      messageId: answer.messageId,
      replyTo: answer.replyTo,
      paused: answer.paused,
      parts: bubble.parts,
      startedAt: bubble.timestamp,
    }
  }

  function begin(answer: AnswerInTheMaking): void {
    drop()
    // Its parts keep their identity while they grow, so they have to be reactive.
    const target = reactive<Message>({
      id: `read-along-${answer.turn}`,
      role: 'assistant',
      parts: [],
      timestamp: new Date(),
    })
    bubble = target
    smoother = createSmoothStream({
      // Somebody who joins in the middle has what was said so far at once.
      initialShown: answer.text,
      // The next piece comes in a moment: the words flow until then.
      catchUpMs: FLOW_MS,
      onRender: (shown) => paint(target, shown),
    })
    paintStreamedAnswer(target, answer.text, SILENT, t)
  }

  function paint(target: Message, shown: string): void {
    if (bubble !== target) return
    paintStreamedAnswer(target, shown, SILENT, t)
    if (shared.answer) shared.answer = { ...shared.answer, parts: [...target.parts] }
  }

  /** One look at the server: `null` when nobody else is being answered. */
  function take(answer: AnswerInTheMaking | null): void {
    if (answer === null || answer.mine) {
      drop()
      return
    }
    const goesOn = cursor?.turn === answer.turn && answer.from === cursor.seq && bubble !== null
    if (goesOn) {
      text += answer.text
      if (answer.text !== '') smoother?.push(text)
    } else {
      begin(answer)
      text = answer.text
    }
    cursor = { turn: answer.turn, seq: answer.seq }
    publish(answer)
  }

  return { take, drop, cursor: () => cursor }
}
