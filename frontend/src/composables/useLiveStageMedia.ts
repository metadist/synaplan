import { computed, ref, watch, type ComputedRef } from 'vue'
import { useHistoryStore } from '@/stores/history'
import { liveStageMedia, type LiveStageMediaItem } from '@/utils/liveStageMedia'

/**
 * The pictures and videos made during the running live conversation. What
 * the chat already held when the conversation started does not count.
 */
export function useLiveStageMedia(isLive: () => boolean): ComputedRef<LiveStageMediaItem[]> {
  const history = useHistoryStore()
  const before = ref<ReadonlySet<string>>(new Set())

  watch(
    isLive,
    (live) => {
      if (live) before.value = new Set(history.messages.map((message) => message.id))
    },
    { immediate: true }
  )

  return computed(() => (isLive() ? liveStageMedia(history.messages, before.value) : []))
}
