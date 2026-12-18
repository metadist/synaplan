import { ref } from 'vue'

import { useHistoryStore } from '@/stores/history'
import type { StreamUpdatePayload } from '@/types/chatStream'
import {
  cloneTimelineModel,
  cloneTimelineSteps,
  createTimelineState,
  ingestTimelineEvent,
  type TimelineState,
} from '@/utils/processingTimeline'

/**
 * Ordered record of the running turn's pipeline steps. `processingStatus`
 * keeps only the latest phase; this keeps all of them so the bubble can show
 * what is done, what is running and for how long (`ProcessingTimeline`).
 */
export function useProcessingTimeline() {
  const historyStore = useHistoryStore()
  const timeline = ref<TimelineState>(createTimelineState())

  const ingest = (data: StreamUpdatePayload): void => {
    ingestTimelineEvent(timeline.value, data)
    const message = historyStore.messages.find((m) => m.isStreaming && m.role === 'assistant')
    if (!message) return
    // Clone so the next turn's empty timeline cannot wipe this message's summary.
    message.processingSteps = cloneTimelineSteps(timeline.value.steps)
    message.processingModel = cloneTimelineModel(timeline.value.model)
  }

  return { timeline, ingest }
}
