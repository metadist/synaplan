import { computed, watch, type ComputedRef } from 'vue'
import { useHistoryStore } from '@/stores/history'
import { clearLiveAnswers, liveAnswerIds, liveTypedIds } from '@/services/liveVoice/answers'
import type { LiveStageMediaItem } from '@/utils/liveStageMedia'

/**
 * Whether the phone shows the chat under the raised circle during a live
 * conversation. It appears with the first answer Synaplan gave in this
 * conversation. A reply the voice gives on its own, such as a greeting, is
 * heard and kept in the chat, but the circle stays alone for it. A picture or
 * video on the stage takes the place of the chat. `onShown` runs each time
 * the chat comes into view, for the caller to bring the newest message on
 * screen.
 *
 * `rows` are the messages the phone shows then: the latest answer from
 * Synaplan, and the message the person typed into the call when it is the
 * question to that answer or still waits for one, so a typed message is seen
 * the moment it is sent. What the caller said aloud, the voice's own replies
 * and the earlier chat stay out of the call screen and are all there again
 * when the call ends.
 */
export interface LiveStageChat {
  shown: ComputedRef<boolean>
  answerId: ComputedRef<string | null>
  rows: ComputedRef<ReadonlySet<string> | null>
}

export function useLiveStageChat(
  isLive: () => boolean,
  media: ComputedRef<LiveStageMediaItem[]>,
  onShown: () => void
): LiveStageChat {
  const history = useHistoryStore()

  watch(
    isLive,
    (live) => {
      if (live) clearLiveAnswers()
    },
    { immediate: true }
  )

  const answerId = computed(() => {
    if (!isLive() || media.value.length > 0) return null
    const answer = [...history.messages]
      .reverse()
      .find((message) => message.role === 'assistant' && liveAnswerIds.value.has(message.id))
    return answer?.id ?? null
  })
  const rows = computed(() => {
    if (!isLive() || media.value.length > 0) return null
    let answer = -1
    let earlierAnswer = -1
    let typed = -1
    history.messages.forEach((message, index) => {
      if (message.role === 'assistant' && liveAnswerIds.value.has(message.id)) {
        earlierAnswer = answer
        answer = index
      } else if (message.role === 'user' && liveTypedIds.value.has(message.id)) {
        typed = index
      }
    })
    const ids = new Set<string>()
    // A typed message that waits for its answer stands alone; the answer to
    // an older question is not its answer.
    if (answer >= 0 && typed < answer) ids.add(history.messages[answer].id)
    if (typed > earlierAnswer) ids.add(history.messages[typed].id)
    return ids.size > 0 ? ids : null
  })
  const shown = computed(() => rows.value !== null)
  watch(shown, (visible) => {
    if (visible) onShown()
  })
  return { shown, answerId, rows }
}
