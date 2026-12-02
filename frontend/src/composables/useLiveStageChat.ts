import { computed, watch, type ComputedRef } from 'vue'
import { useHistoryStore } from '@/stores/history'
import { clearLiveAnswers, liveAnswerIds } from '@/services/liveVoice/answers'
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
 * `answerId` is the one message the phone shows then: the latest answer from
 * Synaplan. What the caller said, the voice's own replies and the earlier
 * chat stay out of the call screen and are all there again when the call
 * ends.
 */
export interface LiveStageChat {
  shown: ComputedRef<boolean>
  answerId: ComputedRef<string | null>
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
  const shown = computed(() => answerId.value !== null)
  watch(shown, (visible) => {
    if (visible) onShown()
  })
  return { shown, answerId }
}
