import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

import AIModelsConfiguration from '@/components/config/AIModelsConfiguration.vue'
import { useAuthStore } from '@/stores/auth'
import type { AIModel } from '@/types/ai-models'

const { getModels, getDefaultModels, saveDefaultModels, checkModelAvailability } = vi.hoisted(
  () => ({
    getModels: vi.fn(),
    getDefaultModels: vi.fn(),
    saveDefaultModels: vi.fn(),
    checkModelAvailability: vi.fn(),
  })
)

vi.mock('vue-router', () => ({
  useRoute: () => ({ query: {}, path: '/ai/models' }),
  useRouter: () => ({ replace: vi.fn() }),
}))

const notify = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => notify }))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm: vi.fn() }) }))
vi.mock('@/services/api/adminEmbeddingApi', () => ({
  adminEmbeddingApi: { getStatus: vi.fn().mockResolvedValue({ guard: null }) },
}))
vi.mock('@/services/api/configApi', () => ({
  getModels,
  getDefaultModels,
  saveDefaultModels,
  checkModelAvailability,
  resetDefaultModels: vi.fn(),
}))

const gptOss: AIModel = {
  id: 385,
  service: 'Cerebras',
  name: 'GPT OSS 120B',
  tag: 'chat',
  providerId: 'gpt-oss-120b',
  quality: 1,
  rating: 1,
  priceIn: 0,
  priceOut: 0,
  description: null,
  isSystemModel: false,
  features: [],
}

const emptyDefaults = {
  SORT: null,
  CHAT: null,
  MEM: null,
  ANALYZE: null,
  VECTORIZE: null,
  PIC2TEXT: null,
  TEXT2PIC: null,
  PIC2PIC: null,
  TEXT2VID: null,
  IMG2VID: null,
  SOUND2TEXT: null,
  TEXT2SOUND: null,
}

const stubs = {
  PageHeader: { template: '<div><slot /><slot name="actions" /></div>' },
  TabNav: { template: '<div />' },
  ServiceIcon: { template: '<span />' },
  ModelCostBadge: { template: '<span />' },
  EmbeddingSwitchModal: { template: '<div />' },
  EmbeddingRunsPanel: { template: '<div />' },
  AIModelsAdminPanel: { template: '<div />' },
  AddModelForm: { template: '<div />' },
  OpenAiCompatibleEndpointsPanel: { template: '<div />' },
  AccordionStack: { template: '<div><slot /></div>' },
  AccordionSection: { template: '<div><slot /></div>' },
}

describe('AIModelsConfiguration defaults scope', () => {
  let wrapper: VueWrapper | null = null

  beforeEach(() => {
    localStorage.clear()
    getModels.mockResolvedValue({ success: true, models: { CHAT: [gptOss] }, providers: [] })
    getDefaultModels.mockResolvedValue({ success: true, defaults: { ...emptyDefaults } })
    checkModelAvailability.mockResolvedValue({
      available: true,
      provider_type: 'external',
      model_name: 'GPT OSS 120B',
      service: 'Cerebras',
    })
    saveDefaultModels.mockResolvedValue({ success: true, message: 'saved' })
  })

  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    vi.clearAllMocks()
  })

  const mountAs = async (level: 'ADMIN' | 'NEW') => {
    const pinia = createPinia()
    setActivePinia(pinia)
    useAuthStore().user = {
      id: 1,
      email: 'person@example.com',
      level,
      isAdmin: level === 'ADMIN',
    }
    wrapper = mount(AIModelsConfiguration, { global: { plugins: [pinia], stubs } })
    await flushPromises()
    return wrapper
  }

  const pickChatModel = async (name = 'GPT OSS 120B') => {
    const row = wrapper!
      .findAll('[data-testid="item-capability"]')
      .find((item) => item.text().includes('Chat / general AI'))!
    await row.get('[data-testid="btn-model-dropdown"]').trigger('click')
    await row
      .findAll('[data-testid="btn-model-option"]')
      .find((option) => option.text().includes(name))!
      .trigger('click')
    await flushPromises()
  }

  it('takes the plan badge off a default as soon as the person chooses another model', async () => {
    const ofThePlan: AIModel = { ...gptOss, id: 479, name: 'Opus', providerId: 'opus' }
    getModels.mockResolvedValue({
      success: true,
      models: { CHAT: [gptOss, ofThePlan] },
      providers: [],
    })
    getDefaultModels.mockResolvedValue({
      success: true,
      defaults: { ...emptyDefaults, CHAT: 479 },
      sources: { CHAT: 'plan' },
      plan: { level: 'PRO', name: 'PRO' },
    })
    await mountAs('NEW')
    expect(wrapper!.findAll('[data-testid="badge-from-plan"]')).toHaveLength(1)

    await pickChatModel()

    expect(saveDefaultModels).toHaveBeenCalledWith({ defaults: { CHAT: 385 } })
    expect(wrapper!.find('[data-testid="badge-from-plan"]').exists()).toBe(false)
  })

  it('opens on Just me so an admin does not change models for everyone by accident', async () => {
    await mountAs('ADMIN')

    const scopeButtons = wrapper!.findAll('[data-testid^="btn-defaults-scope-"]')
    expect(scopeButtons.map((button) => button.text())).toEqual(['Just me', 'Everyone'])
    expect(getDefaultModels).toHaveBeenCalledWith('user')
    expect(wrapper!.get('[data-testid="btn-defaults-scope-user"]').attributes('aria-pressed')).toBe(
      'true'
    )
    expect(wrapper!.get('[data-testid="text-defaults-scope-hint"]').text()).toContain(
      'Only your own chats'
    )

    await pickChatModel()

    expect(saveDefaultModels).toHaveBeenCalledWith({ defaults: { CHAT: 385 } })
    expect(notify.success).toHaveBeenCalledWith('Model configuration saved')
  })

  it('saves for everyone only after choosing Everyone, and remembers that choice', async () => {
    await mountAs('ADMIN')
    await wrapper!.get('[data-testid="btn-defaults-scope-instance"]').trigger('click')
    await flushPromises()

    expect(getDefaultModels).toHaveBeenLastCalledWith('instance')
    expect(localStorage.getItem('ai-models-defaults-scope')).toBe('instance')

    await pickChatModel()
    expect(saveDefaultModels).toHaveBeenCalledWith({ defaults: { CHAT: 385 }, global: true })
    expect(notify.success).toHaveBeenCalledWith(expect.stringContaining('Saved for everyone'))
  })

  it('saves where the model was picked even if the scope changes during the check', async () => {
    let resolveCheck: (value: unknown) => void = () => {}
    checkModelAvailability.mockImplementation(
      () =>
        new Promise((resolve) => {
          resolveCheck = resolve
        })
    )
    await mountAs('ADMIN')

    await pickChatModel()
    await wrapper!.get('[data-testid="btn-defaults-scope-instance"]').trigger('click')
    await flushPromises()
    resolveCheck({
      available: true,
      provider_type: 'external',
      model_name: 'GPT OSS 120B',
      service: 'Cerebras',
    })
    await flushPromises()

    expect(saveDefaultModels).toHaveBeenCalledTimes(1)
    expect(saveDefaultModels).toHaveBeenCalledWith({ defaults: { CHAT: 385 } })
  })

  it('shows members no scope choice and keeps saving their own defaults', async () => {
    await mountAs('NEW')

    expect(wrapper!.find('[data-testid="section-defaults-scope"]').exists()).toBe(false)
    expect(getDefaultModels).toHaveBeenCalledWith('user')

    await pickChatModel()
    expect(saveDefaultModels).toHaveBeenCalledWith({ defaults: { CHAT: 385 } })
  })

  describe('when a new model could not be saved', () => {
    const saved: AIModel = { ...gptOss, id: 479, name: 'Opus', providerId: 'opus' }
    const other: AIModel = { ...gptOss, id: 501, name: 'Sonnet', providerId: 'sonnet' }
    const chatRow = () =>
      wrapper!
        .findAll('[data-testid="item-capability"]')
        .find((item) => item.text().includes('Chat / general AI'))!
    const shownModel = () => chatRow().get('[data-testid="btn-model-dropdown"]').text()

    beforeEach(() => {
      getModels.mockResolvedValue({
        success: true,
        models: { CHAT: [gptOss, saved, other] },
        providers: [],
      })
      getDefaultModels.mockResolvedValue({
        success: true,
        defaults: { ...emptyDefaults, CHAT: 479 },
      })
    })

    it('shows the saved one again', async () => {
      saveDefaultModels.mockRejectedValue(new Error('offline'))
      await mountAs('NEW')

      await pickChatModel()

      expect(notify.error).toHaveBeenCalledWith('offline')
      expect(shownModel()).toContain('Opus')
    })

    describe('and another choice is still on its way', () => {
      let answers: { ok: () => void; fail: () => void }[]

      beforeEach(async () => {
        answers = []
        saveDefaultModels.mockImplementation(
          () =>
            new Promise((resolve, reject) => {
              answers.push({
                ok: () => resolve({ success: true, message: 'saved' }),
                fail: () => reject(new Error('offline')),
              })
            })
        )
        await mountAs('NEW')
        await pickChatModel()
        await pickChatModel('Sonnet')
      })

      it('shows the one saved last', async () => {
        answers[0].ok()
        await flushPromises()
        expect(shownModel()).toContain('Sonnet')

        answers[1].fail()
        await flushPromises()
        expect(shownModel()).toContain('GPT OSS 120B')
      })

      it('shows the first one once that is saved after all', async () => {
        answers[1].fail()
        await flushPromises()
        expect(shownModel()).toContain('Opus')

        answers[0].ok()
        await flushPromises()
        expect(shownModel()).toContain('GPT OSS 120B')
      })
    })
  })
})
