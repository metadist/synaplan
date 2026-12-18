import { describe, expect, it, vi } from 'vitest'
import { shallowMount } from '@vue/test-utils'
import { reactive } from 'vue'

import ChatDialogs from '@/components/chat/ChatDialogs.vue'
import type { ChatGates } from '@/composables/useChatGates'

const memories = reactive({
  suggestions: [],
  dismiss: vi.fn(),
  discard: vi.fn(),
  edit: vi.fn(),
  editDialogOpen: false,
  editingMemory: null,
  categories: [],
  closeEdit: vi.fn(),
  saveEdit: vi.fn(),
  saveEasy: vi.fn(),
  deleteDialogOpen: true,
  deleting: null,
  keep: vi.fn(),
  remove: vi.fn(),
})
const feedback = reactive({
  open: false,
  segments: [],
  fullText: '',
  step: 'select',
  summaryOptions: [],
  correctionOptions: [],
  contradictionOpen: false,
  contradictions: [],
  pending: null,
  submitting: false,
  close: vi.fn(),
  save: vi.fn(),
  closeContradiction: vi.fn(),
  resolveContradiction: vi.fn(),
})
const report = reactive({ open: true, submitting: false, close: vi.fn(), submit: vi.fn() })

const mountDialogs = (reportKind: 'ai_output' | 'shared_content') =>
  shallowMount(ChatDialogs, {
    props: {
      gates: {} as ChatGates,
      memories: memories as never,
      feedback: feedback as never,
      report: report as never,
      reportKind,
    },
  })

describe('ChatDialogs', () => {
  it('reports with the kind the chat decides', () => {
    const modal = mountDialogs('shared_content').findComponent({ name: 'ReportContentModal' })
    expect(modal.props('isOpen')).toBe(true)
    expect(modal.props('kind')).toBe('shared_content')
  })

  it('acts through the state the chat hands in', async () => {
    const wrapper = mountDialogs('ai_output')
    const remove = wrapper.findComponent({ name: 'MemoryDeleteDialog' })
    expect(remove.props('isOpen')).toBe(true)
    await remove.vm.$emit('confirm')
    expect(memories.remove).toHaveBeenCalled()

    await wrapper.findComponent({ name: 'ReportContentModal' }).vm.$emit('close')
    expect(report.close).toHaveBeenCalled()
  })

  it('opens the contradiction step empty until feedback is pending', async () => {
    const wrapper = mountDialogs('ai_output')
    const contradiction = wrapper.findComponent({ name: 'ContradictionModal' })
    expect(contradiction.props('newStatementSummary')).toBe('')
    expect(contradiction.props('newStatementCorrection')).toBe('')
    expect(contradiction.props('classification')).toBe('feedback')

    const resolution = { action: 'save', itemsToDelete: [] }
    await contradiction.vm.$emit('resolve', resolution)
    expect(feedback.resolveContradiction).toHaveBeenCalledWith(resolution)

    const correction = { summary: 'Paris', correction: 'The capital is Paris' }
    await wrapper.findComponent({ name: 'FalsePositiveModal' }).vm.$emit('save', correction)
    expect(feedback.save).toHaveBeenCalledWith(correction)
  })
})
