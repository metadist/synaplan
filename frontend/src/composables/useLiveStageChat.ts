import { computed, ref, watch, type ComputedRef } from 'vue'
import { useHistoryStore } from '@/stores/history'
import type { LiveStageMediaItem } from '@/utils/liveStageMedia'

/**
 * Whether the phone shows the chat under the raised circle during a live
 * conversation. It appears with the first answer of this conversation, so a
 * fresh call starts with the circle alone. A picture or video on the stage
 * takes the place of the chat. `onShown` runs each time the chat comes into
 * view, for the caller to bring the newest message on screen.
 *
 * `answerId` is the one message the phone shows then: the latest answer of
 * this conversation. What the caller said and the earlier chat stay out of
 * the call screen and are all there again when the call ends.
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
  const before = ref<ReadonlySet<string>>(new Set())

  watch(
    isLive,
    (live) => {
      if (live) before.value = new Set(history.messages.map((message) => message.id))
    },
    { immediate: true }
  )

  const answerId = computed(() => {
    if (!isLive() || media.value.length > 0) return null
    const answer = [...history.messages]
      .reverse()
      .find((message) => message.role === 'assistant' && !before.value.has(message.id))
    return answer?.id ?? null
  })
  const shown = computed(() => answerId.value !== null)
  watch(shown, (visible) => {
    if (visible) onShown()
  })
  return { shown, answerId }
}
