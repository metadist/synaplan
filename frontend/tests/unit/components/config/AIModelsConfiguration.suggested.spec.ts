import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

import AIModelsConfiguration from '@/components/config/AIModelsConfiguration.vue'
import { useAuthStore } from '@/stores/auth'

const { getModels, getDefaultModels } = vi.hoisted(() => ({
  getModels: vi.fn(),
  getDefaultModels: vi.fn(),
}))

vi.mock('vue-router', () => ({
  useRoute: () => ({ query: {}, path: '/ai/models' }),
  useRouter: () => ({ replace: vi.fn() }),
}))
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }),
}))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm: vi.fn() }) }))
vi.mock('@/services/api/adminEmbeddingApi', () => ({
  adminEmbeddingApi: { getStatus: vi.fn().mockResolvedValue({ guard: null }) },
}))
vi.mock('@/services/api/configApi', () => ({
  getModels,
  getDefaultModels,
  saveDefaultModels: vi.fn(),
  checkModelAvailability: vi.fn(),
  resetDefaultModels: vi.fn(),
}))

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

const provider = (name: string, available: boolean, requiresKey = true) => ({
  name,
  displayName: name,
  available,
  requiresKey,
})

describe('AIModelsConfiguration suggested-models button', () => {
  let wrapper: VueWrapper | null = null

  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    vi.clearAllMocks()
  })

  const mountWith = async (
    providers: ReturnType<typeof provider>[],
    defaults: Record<string, unknown> = { defaults: {} }
  ) => {
    getModels.mockResolvedValue({ success: true, models: {}, providers })
    getDefaultModels.mockResolvedValue({ success: true, ...defaults })
    const pinia = createPinia()
    setActivePinia(pinia)
    useAuthStore().user = { id: 1, email: 'person@example.com', level: 'NEW', isAdmin: false }
    wrapper = mount(AIModelsConfiguration, { global: { plugins: [pinia], stubs } })
    await flushPromises()
    return wrapper.find('[data-testid="btn-reset-defaults"]')
  }

  it('stays visible when one key-based provider has no key', async () => {
    const button = await mountWith([provider('openai', true), provider('perplexity', false)])

    expect(button.exists()).toBe(true)
  })

  it('shows when only a local provider can answer', async () => {
    const button = await mountWith([provider('ollama', true, false), provider('openai', false)])

    expect(button.exists()).toBe(true)
  })

  it('hides while no provider can answer', async () => {
    const button = await mountWith([provider('openai', false), provider('ollama', false, false)])

    expect(button.exists()).toBe(false)
  })

  it('does not name a reset button in the hint while the button is hidden', async () => {
    const button = await mountWith([provider('openai', false)], {
      defaults: { CHAT: 76 },
      sources: { CHAT: 'plan' },
      plan: { level: 'EDU', name: 'EDU' },
    })

    expect(button.exists()).toBe(false)
    expect(wrapper?.find('[data-testid="hint-plan-defaults"]').exists()).toBe(false)
  })

  it('keeps its text for an account without a plan of its own', async () => {
    const button = await mountWith([provider('openai', true)], { defaults: {}, plan: null })

    expect(button.text()).toBe('Select suggested models')
    expect(wrapper?.find('[data-testid="hint-plan-defaults"]').exists()).toBe(false)
    expect(wrapper?.find('[data-testid="badge-from-plan"]').exists()).toBe(false)
  })

  it('names the plan of the account and marks the defaults that come from it', async () => {
    const button = await mountWith([provider('openai', true)], {
      defaults: { CHAT: 76, TEXT2PIC: 348 },
      sources: { CHAT: 'plan', TEXT2PIC: 'user' },
      plan: { level: 'EDU', name: 'EDU' },
    })

    expect(button.text()).toBe('Reset to EDU defaults')
    expect(wrapper?.get('[data-testid="hint-plan-defaults"]').text()).toContain('Your EDU plan')
    const badges = wrapper?.findAll('[data-testid="badge-from-plan"]') ?? []
    expect(badges).toHaveLength(1)
    expect(badges[0].text()).toBe('EDU default')
  })
})
