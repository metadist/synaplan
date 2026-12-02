import { computed, ref, watch, type ComputedRef } from 'vue'
import { useHistoryStore } from '@/stores/history'
import type { LiveStageMediaItem } from '@/utils/liveStageMedia'

/**
 * Whether the phone shows the chat under the raised circle during a live
 * conversation. It appears with the first answer of this conversation, so a
 * fresh call starts with the circle alone. A picture or video on the stage
 * takes the place of the chat. `onShown` runs each time the chat comes into
 * view, for the caller to bring the newest message on screen.
 */
export function useLiveStageChat(
  isLive: () => boolean,
  media: ComputedRef<LiveStageMediaItem[]>,
  onShown: () => void
): ComputedRef<boolean> {
  const history = useHistoryStore()
  const before = ref<ReadonlySet<string>>(new Set())

  watch(
    isLive,
    (live) => {
      if (live) before.value = new Set(history.messages.map((message) => message.id))
    },
    { immediate: true }
  )

  const shown = computed(
    () =>
      isLive() &&
      media.value.length === 0 &&
      history.messages.some(
        (message) => message.role === 'assistant' && !before.value.has(message.id)
      )
  )
  watch(shown, (visible) => {
    if (visible) onShown()
  })
  return shown
}
