import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'

import { useProcessingTimeline } from '@/composables/useProcessingTimeline'
import { useHistoryStore, type Message } from '@/stores/history'
import type { StreamUpdatePayload } from '@/types/chatStream'

vi.mock('@/services/api/httpClient', () => ({
  httpClient: vi.fn(),
  getConfigSync: () => ({ features: {} }),
}))

describe('useProcessingTimeline', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('copies the steps onto the streaming answer, not by reference', () => {
    const history = useHistoryStore()
    history.messages = [
      { id: 'a1', role: 'assistant', isStreaming: true, parts: [] } as unknown as Message,
    ]
    const { timeline, ingest } = useProcessingTimeline()

    ingest({ status: 'classifying', message: 'Sorting' } as StreamUpdatePayload)

    const message = history.messages[0]
    expect(timeline.value.steps.length).toBeGreaterThan(0)
    expect(message.processingSteps).toEqual(timeline.value.steps)
    expect(message.processingSteps).not.toBe(timeline.value.steps)
  })

  it('records the step even when no answer is streaming', () => {
    const { timeline, ingest } = useProcessingTimeline()
    ingest({ status: 'classifying', message: 'Sorting' } as StreamUpdatePayload)
    expect(timeline.value.steps.length).toBeGreaterThan(0)
  })
})
