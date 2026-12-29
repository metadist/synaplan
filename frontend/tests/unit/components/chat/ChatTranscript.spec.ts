import { beforeEach, describe, expect, it, vi } from 'vitest'
import { shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { computed, ref } from 'vue'

import ChatTranscript from '@/components/chat/ChatTranscript.vue'
import { useHistoryStore } from '@/stores/history'

vi.mock('@/services/api/httpClient', () => ({
  httpClient: vi.fn(),
  getConfigSync: () => ({ features: {} }),
}))

function mountTranscript() {
  const turns = {
    rewrites: { regenerate: vi.fn(), again: vi.fn(), retry: vi.fn() },
    controls: { cancelTask: vi.fn(), continueResponse: vi.fn() },
    timeline: ref({ steps: [], model: null, nextId: 0 }),
    isStreaming: ref(false),
    run: { resumeIfAny: vi.fn() },
    recordVersion: vi.fn(),
    session: { processingStatus: ref(''), processingMetadata: ref({}) },
  }
  const answers = {
    approvals: { byMessage: {}, approve: vi.fn() },
    feedback: { openFor: vi.fn() },
    report: { openFor: vi.fn() },
    memories: { openOnMemoriesPage: vi.fn() },
    mediaJobs: { onUpdate: vi.fn(), onCompleted: vi.fn() },
  }
  const wrapper = shallowMount(ChatTranscript, {
    props: {
      turns: turns as never,
      answers: answers as never,
      pinned: { agentId: ref(null), starterPrompts: ref([]) } as never,
      emptyLanding: { title: computed(() => 'Hello'), hint: computed(() => '') } as never,
      liveRows: null,
      landing: true,
      showSelfAwareHint: false,
      runChatId: 4,
      isGuest: false,
      canRewrite: true,
      callActive: false,
      foreignMemory: false,
      busy: false,
    },
    global: { mocks: { $t: (key: string) => key } },
  })
  return { wrapper, turns, answers }
}

beforeEach(() => {
  setActivePinia(createPinia())
})

describe('ChatTranscript', () => {
  it('shows the empty state for a chat without messages and passes a picked prompt up', () => {
    const { wrapper } = mountTranscript()
    const empty = wrapper.findComponent({ name: 'ChatEmptyState' })
    expect(empty.exists()).toBe(true)
    empty.vm.$emit('pick', 'Plan a trip')
    expect(wrapper.emitted('pick')).toEqual([['Plan a trip']])
  })

  it('hands the list actions to the turns and the answer actions', async () => {
    const { wrapper, turns, answers } = mountTranscript()
    useHistoryStore().messages = [
      { id: '1', role: 'user', content: 'Hi', timestamp: new Date() },
    ] as never
    await wrapper.vm.$nextTick()
    expect(wrapper.findComponent({ name: 'ChatEmptyState' }).exists()).toBe(false)
    const list = wrapper.findComponent({ name: 'ChatMessageList' })
    list.vm.$emit('continue', { id: '2' })
    list.vm.$emit('cancel-task', 7)
    list.vm.$emit('report', { id: '2' })
    expect(turns.controls.continueResponse).toHaveBeenCalledWith({ id: '2' })
    expect(turns.controls.cancelTask).toHaveBeenCalledWith(7)
    expect(answers.report.openFor).toHaveBeenCalledWith({ id: '2' })
  })
})
