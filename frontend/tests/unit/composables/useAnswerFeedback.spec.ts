import { defineComponent } from 'vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { i18n } from '@/i18n'
import { useAnswerFeedback } from '@/composables/useAnswerFeedback'
import { useMemoriesStore } from '@/stores/userMemories'
import type { Message } from '@/stores/history'
import type { Contradiction } from '@/services/api/feedbackApi'

const api = vi.hoisted(() => ({
  previewFalsePositive: vi.fn(),
  submitFalsePositive: vi.fn(),
  submitPositiveFeedback: vi.fn(),
  regenerateCorrection: vi.fn(),
  checkContradictionsBatch: vi.fn(),
  deleteMemory: vi.fn(),
  deleteFeedback: vi.fn(),
  success: vi.fn(),
  error: vi.fn(),
}))

vi.mock('@/services/api/feedbackApi', () => ({
  previewFalsePositive: api.previewFalsePositive,
  submitFalsePositive: api.submitFalsePositive,
  submitPositiveFeedback: api.submitPositiveFeedback,
  regenerateCorrection: api.regenerateCorrection,
  checkContradictionsBatch: api.checkContradictionsBatch,
}))
vi.mock('@/services/api/userMemoriesApi', () => ({ deleteMemory: api.deleteMemory }))
vi.mock('@/services/api/userFeedbackApi', () => ({ deleteFeedback: api.deleteFeedback }))
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: api.success, error: api.error }),
}))

const chat = [
  { role: 'user', parts: [{ type: 'text', content: ' Where is the notary? ' }] },
  { role: 'assistant', backendMessageId: 41, parts: [{ type: 'text', content: 'Berlin' }] },
  { role: 'user', parts: [{ type: 'text', content: 'And the bank?' }] },
  { role: 'assistant', backendMessageId: 42, parts: [{ type: 'text', content: 'Hamburg' }] },
] as unknown as Message[]

const contradiction = (id: number, type: Contradiction['type']): Contradiction =>
  ({ id, type }) as Contradiction

function mountFeedback() {
  let feedback!: ReturnType<typeof useAnswerFeedback>
  mount(
    defineComponent({
      setup() {
        feedback = useAnswerFeedback(() => chat)
        return () => null
      },
    })
  )
  return feedback
}

describe('useAnswerFeedback', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    Object.values(api).forEach((fn) => fn.mockReset())
    api.checkContradictionsBatch.mockResolvedValue({ hasContradictions: false, contradictions: [] })
    api.submitFalsePositive.mockResolvedValue(undefined)
    api.submitPositiveFeedback.mockResolvedValue(undefined)
    api.deleteMemory.mockResolvedValue(undefined)
    api.deleteFeedback.mockResolvedValue(undefined)
  })

  it('splits the answer into parts and finds the question it answered', () => {
    const feedback = mountFeedback()
    feedback.openFor('First part.\n\n\nSecond part.', 42)

    expect(feedback.open.value).toBe(true)
    expect(feedback.segments.value).toEqual(['First part.', 'Second part.'])
    expect(feedback.userMessage.value).toBe('And the bank?')
    expect(feedback.step.value).toBe('select')
  })

  it('saves feedback for the answer and closes', async () => {
    const feedback = mountFeedback()
    feedback.openFor('Hamburg', 42)
    await feedback.save({ summary: ' Wrong city ', correction: 'Bremen' })

    expect(api.submitFalsePositive).toHaveBeenCalledWith({ summary: 'Wrong city', messageId: 42 })
    expect(api.submitPositiveFeedback).toHaveBeenCalledWith({ text: 'Bremen', messageId: 42 })
    expect(api.success).toHaveBeenCalledWith(i18n.global.t('feedback.falsePositive.success'))
    expect(feedback.open.value).toBe(false)
  })

  it('saves nothing when both fields are empty', async () => {
    const feedback = mountFeedback()
    feedback.openFor('Hamburg', 42)
    await feedback.save({ summary: ' ', correction: '' })

    expect(api.checkContradictionsBatch).not.toHaveBeenCalled()
    expect(feedback.open.value).toBe(true)
  })

  it('deletes the related memories when a memory is wrong and there is no correction', async () => {
    api.previewFalsePositive.mockResolvedValue({
      classification: 'memory',
      summaryOptions: ['s'],
      correctionOptions: [],
      relatedMemoryIds: [7, 8],
    })
    const feedback = mountFeedback()
    feedback.openFor('Hamburg', 42)
    await feedback.preview('Hamburg')
    await feedback.save({ summary: 'Lives in Hamburg', correction: '' })

    expect(api.deleteMemory.mock.calls).toEqual([[7], [8]])
    expect(api.submitFalsePositive).not.toHaveBeenCalled()
    expect(api.success).toHaveBeenCalledWith(i18n.global.t('feedback.falsePositive.memoryDeleted'))
  })

  it('asks about contradicted items first, then updates the first memory and deletes the rest', async () => {
    api.previewFalsePositive.mockResolvedValue({
      classification: 'memory',
      summaryOptions: [],
      correctionOptions: [],
    })
    const contradictions = [
      contradiction(3, 'memory'),
      contradiction(4, 'memory'),
      contradiction(9, 'false_positive'),
    ]
    api.checkContradictionsBatch.mockResolvedValue({ hasContradictions: true, contradictions })
    const memories = useMemoriesStore()
    const edit = vi.spyOn(memories, 'editMemory').mockResolvedValue(undefined as never)

    const feedback = mountFeedback()
    feedback.openFor('Hamburg', 42)
    await feedback.preview('Hamburg')
    await feedback.save({ summary: 'Lives in Hamburg', correction: 'Lives in Bremen' })

    expect(feedback.open.value).toBe(false)
    expect(feedback.contradictionOpen.value).toBe(true)
    expect(feedback.pending.value?.classification).toBe('memory')

    await feedback.resolveContradiction({ action: 'save', itemsToDelete: contradictions })
    await flushPromises()

    expect(edit).toHaveBeenCalledWith(3, { value: 'Lives in Bremen' }, { silent: true })
    expect(api.deleteMemory.mock.calls).toEqual([[4]])
    expect(api.deleteFeedback.mock.calls).toEqual([[9]])
    expect(api.success).toHaveBeenCalledWith(i18n.global.t('feedback.falsePositive.memoryUpdated'))
    expect(feedback.contradictionOpen.value).toBe(false)
  })

  it('keeps the answer id for a feedback save after the contradiction dialog', async () => {
    api.checkContradictionsBatch.mockResolvedValue({
      hasContradictions: true,
      contradictions: [contradiction(5, 'false_positive')],
    })
    const feedback = mountFeedback()
    feedback.openFor('Hamburg', 42)
    await feedback.save({ summary: 'Wrong city', correction: 'Bremen' })
    await feedback.resolveContradiction({
      action: 'save',
      itemsToDelete: [contradiction(5, 'false_positive')],
    })

    expect(api.submitFalsePositive).toHaveBeenCalledWith({ summary: 'Wrong city', messageId: 42 })
    expect(api.submitPositiveFeedback).toHaveBeenCalledWith({ text: 'Bremen', messageId: 42 })
    expect(api.deleteFeedback.mock.calls).toEqual([[5]])
  })

  it('drops a preview that arrives after the dialog was opened for another answer', async () => {
    let answer!: (value: unknown) => void
    api.previewFalsePositive.mockReturnValue(new Promise((resolve) => (answer = resolve)))
    const feedback = mountFeedback()
    feedback.openFor('Berlin', 41)
    const late = feedback.preview('Berlin')
    feedback.close()
    feedback.openFor('Hamburg', 42)

    expect(feedback.previewLoading.value).toBe(false)
    answer({ classification: 'memory', summaryOptions: ['old'], correctionOptions: [] })
    await late

    expect(feedback.step.value).toBe('select')
    expect(feedback.classification.value).toBe('feedback')
    expect(feedback.summaryOptions.value).toEqual([])
  })

  it('opens no contradiction dialog when the dialog was closed during the check', async () => {
    let answer!: (value: unknown) => void
    api.checkContradictionsBatch.mockReturnValue(new Promise((resolve) => (answer = resolve)))
    const feedback = mountFeedback()
    feedback.openFor('Hamburg', 42)
    const saving = feedback.save({ summary: 'Wrong', correction: '' })
    feedback.close()
    answer({ hasContradictions: true, contradictions: [contradiction(3, 'false_positive')] })
    await saving

    expect(feedback.contradictionOpen.value).toBe(false)
    expect(feedback.submitting.value).toBe(false)
  })

  it('saves nothing when the contradiction dialog is cancelled', async () => {
    api.checkContradictionsBatch.mockResolvedValue({
      hasContradictions: true,
      contradictions: [contradiction(3, 'false_positive')],
    })
    const feedback = mountFeedback()
    feedback.openFor('Hamburg', 42)
    await feedback.save({ summary: 'Wrong', correction: '' })
    await feedback.resolveContradiction({ action: 'cancel', itemsToDelete: [] })

    expect(api.submitFalsePositive).not.toHaveBeenCalled()
    expect(api.deleteFeedback).not.toHaveBeenCalled()
    expect(feedback.pending.value).toBeNull()
  })

  it('puts a new correction on top of the options', async () => {
    api.regenerateCorrection.mockResolvedValue({ correction: 'Newer' })
    const feedback = mountFeedback()
    feedback.correctionOptions.value = ['Older']
    await feedback.regenerate({ summary: 'Wrong city', correction: 'Older' })

    expect(api.regenerateCorrection).toHaveBeenCalledWith({
      falseClaim: 'Wrong city',
      oldCorrection: 'Older',
    })
    expect(feedback.correctionOptions.value).toEqual(['Newer', 'Older'])
  })
})
