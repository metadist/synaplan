import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import PlannerModelCard from '@/components/config/PlannerModelCard.vue'
import type { AIModel } from '@/types/ai-models'

const { getModels, getPlannerModel, savePlannerModel } = vi.hoisted(() => ({
  getModels: vi.fn(),
  getPlannerModel: vi.fn(),
  savePlannerModel: vi.fn(),
}))

const notify = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }))

vi.mock('@/services/api/configApi', () => ({
  getModels,
  getPlannerModel,
  savePlannerModel,
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => notify,
}))

const mountOptions = { global: { stubs: { ServiceIcon: true, ModelCostBadge: true } } }

const chatModels: AIModel[] = [
  {
    id: 12,
    service: 'groq',
    name: 'GPT OSS 120B',
    tag: 'chat',
    providerId: 'openai/gpt-oss-120b',
    quality: 1,
    rating: 1,
    priceIn: 0,
    priceOut: 0,
    description: null,
    isSystemModel: false,
    features: [],
  },
  {
    id: 53,
    service: 'anthropic',
    name: 'Claude Sonnet',
    tag: 'chat',
    providerId: 'claude-sonnet-5',
    quality: 1,
    rating: 1,
    priceIn: 0,
    priceOut: 0,
    description: null,
    isSystemModel: false,
    features: [],
  },
]

describe('PlannerModelCard', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    getModels.mockResolvedValue({ success: true, models: { CHAT: chatModels }, providers: [] })
    savePlannerModel.mockResolvedValue({
      success: true,
      modelId: 12,
      readingModelId: 12,
      checkingModelId: 53,
    })
  })

  it('starts collapsed, expands on click, and shows all 3 slots when research is enabled', async () => {
    getPlannerModel.mockResolvedValue({
      success: true,
      modelId: null,
      fallbackModelId: 12,
      researchEnabled: true,
      readingModelId: null,
      checkingModelId: null,
    })

    const wrapper = mount(PlannerModelCard, mountOptions)
    await flushPromises()

    expect(wrapper.get('[data-testid="badge-agent-models-summary"]').text()).toBe('All automatic')
    expect(wrapper.get('[data-testid="btn-toggle-agent-models"]').attributes('aria-expanded')).toBe(
      'false'
    )

    await wrapper.get('[data-testid="btn-toggle-agent-models"]').trigger('click')
    expect(wrapper.get('[data-testid="btn-toggle-agent-models"]').attributes('aria-expanded')).toBe(
      'true'
    )
    expect(wrapper.find('[data-testid="select-planner-model"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="select-research-reading-model"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="select-research-checking-model"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="text-research-lead-note"]').text()).toContain(
      'always use the model selected in your chat'
    )

    const reading = wrapper.get('[data-testid="select-research-reading-model"]')
    expect(reading.text()).toContain('Auto (use Sorting model)')
    await reading.trigger('click')
    expect(reading.attributes('aria-expanded')).toBe('true')
    const options = wrapper.findAll('[data-testid="btn-select-research-reading-model-option"]')
    expect(options.map((option) => option.text())).toEqual([
      expect.stringContaining('GPT OSS 120B'),
      expect.stringContaining('Claude Sonnet'),
    ])
    await options[0].trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="menu-select-research-reading-model"]').exists()).toBe(false)
    expect(reading.text()).toContain('GPT OSS 120B')

    expect(savePlannerModel).toHaveBeenCalledWith({ readingModelId: 12 })
    expect(wrapper.get('[data-testid="badge-agent-models-summary"]').text()).toBe('1 custom')
  })

  it('filters a long model list and resets a slot to automatic', async () => {
    const many: AIModel[] = Array.from({ length: 7 }, (_, index) => ({
      ...chatModels[0],
      id: 100 + index,
      name: `Model ${index}`,
      service: index === 4 ? 'mistral' : 'groq',
    }))
    getModels.mockResolvedValue({ success: true, models: { CHAT: many }, providers: [] })
    getPlannerModel.mockResolvedValue({
      success: true,
      modelId: 104,
      fallbackModelId: 12,
      researchEnabled: false,
      readingModelId: null,
      checkingModelId: null,
    })
    savePlannerModel.mockResolvedValue({ success: true, modelId: null })

    const wrapper = mount(PlannerModelCard, { ...mountOptions, attachTo: document.body })
    await flushPromises()
    await wrapper.get('[data-testid="btn-toggle-agent-models"]').trigger('click')
    await wrapper.get('[data-testid="select-planner-model"]').trigger('click')

    const filter = wrapper.get('[data-testid="input-select-planner-model-filter"]')
    await filter.setValue('mistral')
    expect(wrapper.findAll('[data-testid="btn-select-planner-model-option"]')).toHaveLength(1)

    await filter.setValue('nothing-like-this')
    expect(wrapper.get('[data-testid="text-select-planner-model-filter-empty"]').text()).toContain(
      'nothing-like-this'
    )

    await filter.setValue('')
    await wrapper.get('[data-testid="btn-select-planner-model-auto"]').trigger('click')
    await flushPromises()

    expect(savePlannerModel).toHaveBeenCalledWith({ modelId: null })
    expect(wrapper.get('[data-testid="badge-agent-models-summary"]').text()).toBe('All automatic')
    wrapper.unmount()
  })

  it('names a saved model that left the list instead of showing Auto', async () => {
    getPlannerModel.mockResolvedValue({
      success: true,
      modelId: 999,
      fallbackModelId: 12,
      researchEnabled: false,
      readingModelId: null,
      checkingModelId: null,
    })

    const wrapper = mount(PlannerModelCard, mountOptions)
    await flushPromises()
    await wrapper.get('[data-testid="btn-toggle-agent-models"]').trigger('click')

    const planner = wrapper.get('[data-testid="select-planner-model"]')
    expect(planner.text()).toContain('Saved model is no longer available')
    expect(planner.attributes('aria-labelledby')).toBe('planner-model-label planner-model-value')
    expect(wrapper.get('[data-testid="badge-agent-models-summary"]').text()).toBe('1 custom')
  })

  it('hides the research slots and lead note when research is turned off (U11)', async () => {
    getPlannerModel.mockResolvedValue({
      success: true,
      modelId: 53,
      fallbackModelId: 12,
      researchEnabled: false,
      readingModelId: null,
      checkingModelId: null,
    })

    const wrapper = mount(PlannerModelCard, mountOptions)
    await flushPromises()

    expect(wrapper.get('[data-testid="badge-agent-models-summary"]').text()).toBe('1 custom')
    expect(wrapper.find('[data-testid="slot-research-reading"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="slot-research-checking"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="text-research-lead-note"]').exists()).toBe(false)
  })
})
