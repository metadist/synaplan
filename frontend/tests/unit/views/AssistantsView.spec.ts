import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'
import AssistantsView from '@/views/AssistantsView.vue'
import AssistantGallery from '@/components/assistants/AssistantGallery.vue'
import TemplateGallery from '@/components/assistants/TemplateGallery.vue'
import { agentsApi, emptyAgentDraft, type Agent, type GalleryCard } from '@/services/api/agentsApi'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'

const successMock = vi.fn()
const errorMock = vi.fn()
const confirmMock = vi.fn()
const hasOwnText = vi.fn()

vi.mock('@/services/api/agentsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/api/agentsApi')>()
  return {
    ...actual,
    agentsApi: {
      gallery: vi.fn(),
      get: vi.fn(),
      create: vi.fn(),
      update: vi.fn(),
      remove: vi.fn(),
      versions: vi.fn().mockResolvedValue([]),
      usage: vi.fn().mockResolvedValue({ byVersion: [], byDay: [] }),
    },
  }
})

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ error: errorMock, success: successMock, warning: vi.fn() }),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm: confirmMock }),
}))

vi.mock('@/composables/useIamFeature', () => ({ isIamSharingEnabled: () => false }))

function agent(overrides: Partial<Agent> = {}): Agent {
  return {
    id: 3,
    slug: 'contract-review',
    name: 'Contract review',
    description: 'Reads a contract.',
    icon: '',
    status: 'draft',
    promptId: 9,
    parentId: null,
    source: 'manual',
    routable: false,
    publishedVersionId: null,
    draft: emptyAgentDraft(),
    createdAt: 1,
    updatedAt: 1,
    ...overrides,
  }
}

async function openPage(
  path = '/ai/agents/3'
): Promise<{ router: Router; wrapper: ReturnType<typeof mount> }> {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/ai/agents', name: 'ai-assistants', component: AssistantsView },
      { path: '/ai/agents/:id', name: 'ai-assistant-builder', component: AssistantsView },
    ],
  })
  await router.push(path)
  const i18n = createI18n({
    legacy: false,
    locale: 'en',
    messages: { en: asI18nSchema(loadAllMessages('en')) },
  })
  const wrapper = mount(
    { template: '<router-view />' },
    {
      global: {
        plugins: [router, i18n],
        stubs: {
          MainLayout: { template: '<main><slot /></main>' },
          PageHeader: true,
          AssistantGallery: true,
          TemplateGallery: { template: '<div />', methods: { hasOwnText } },
          TemplateChecklist: true,
          BuilderBasics: true,
          BuilderInstructions: true,
          BuilderModels: true,
          BuilderKnowledge: true,
          BuilderToolsSkills: true,
          BuilderTriggers: true,
          AssistantTestPanel: true,
          AssistantUsagePanel: true,
          ShareDialog: true,
        },
      },
    }
  )
  await flushPromises()
  return { router, wrapper }
}

function resetMocks(): void {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  confirmMock.mockResolvedValue(true)
  hasOwnText.mockReturnValue(false)
  vi.mocked(agentsApi.gallery).mockResolvedValue([])
  vi.mocked(agentsApi.get).mockResolvedValue(agent())
  vi.mocked(agentsApi.versions).mockResolvedValue([])
  vi.mocked(agentsApi.usage).mockResolvedValue({ byVersion: [], byDay: [] })
  vi.mocked(agentsApi.remove).mockResolvedValue(undefined)
}

describe('AssistantsView, a new agent', () => {
  beforeEach(resetMocks)

  // It may hold work this page does not know of: a file, instructions, another tab.
  it('stays when the person leaves', async () => {
    vi.mocked(agentsApi.get).mockResolvedValue(agent({ id: 8 }))
    const { router, wrapper } = await openPage('/ai/agents/new')
    wrapper.getComponent(TemplateGallery).vm.$emit('installed', 8)
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/ai/agents/8')
    expect(wrapper.find('[data-testid="section-assistant-builder"]').exists()).toBe(true)

    await router.push('/ai/agents')
    await flushPromises()

    expect(agentsApi.remove).not.toHaveBeenCalled()
    expect(router.currentRoute.value.name).toBe('ai-assistants')
  })

  it('opens the agent a description became, and says so above it', async () => {
    vi.mocked(agentsApi.get).mockResolvedValue(agent({ id: 12 }))
    const { router, wrapper } = await openPage('/ai/agents/new')
    wrapper.getComponent(TemplateGallery).vm.$emit('described', {
      success: true,
      agentId: 12,
      openPoints: ['closest_times'],
      mail: null,
    })
    await flushPromises()

    expect(router.currentRoute.value.path).toBe('/ai/agents/12')
    expect(agentsApi.get).toHaveBeenCalledWith(12)
    expect(wrapper.get('[data-testid="notice-described-agent"]').text()).toContain(
      'The closest ones are set'
    )
  })

  it('asks before what was typed for it is lost', async () => {
    const { router } = await openPage('/ai/agents/new')
    hasOwnText.mockReturnValue(true)
    confirmMock.mockResolvedValue(false)
    await router.push('/ai/agents')
    expect(router.currentRoute.value.path).toBe('/ai/agents/new')
    const leaving = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(leaving)
    expect(leaving.defaultPrevented).toBe(true)

    confirmMock.mockResolvedValue(true)
    await router.push('/ai/agents')
    expect(router.currentRoute.value.path).toBe('/ai/agents')
  })

  it('does not ask once the agent is there', async () => {
    vi.mocked(agentsApi.get).mockResolvedValue(agent({ id: 8 }))
    const { router, wrapper } = await openPage('/ai/agents/new')
    hasOwnText.mockReturnValue(true)
    wrapper.getComponent(TemplateGallery).vm.$emit('installed', 8)
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/ai/agents/8')
    expect(confirmMock).not.toHaveBeenCalled()
  })
})

describe('AssistantsView, deleting an agent', () => {
  beforeEach(resetMocks)

  it('goes back to the list', async () => {
    const { router, wrapper } = await openPage()

    await wrapper.get('[data-testid="btn-delete-assistant"]').trigger('click')
    await flushPromises()

    expect(agentsApi.remove).toHaveBeenCalledWith(3)
    expect(router.currentRoute.value.name).toBe('ai-assistants')
    expect(wrapper.find('assistant-gallery-stub').exists()).toBe(true)
    expect(successMock).toHaveBeenCalledTimes(1)
  })

  it('archives a published agent first', async () => {
    vi.mocked(agentsApi.get).mockResolvedValue(agent({ status: 'published' }))
    vi.mocked(agentsApi.update).mockResolvedValue(agent({ status: 'archived' }))
    const { router, wrapper } = await openPage()

    await wrapper.get('[data-testid="btn-delete-assistant"]').trigger('click')
    await flushPromises()

    expect(confirmMock.mock.calls[0][0].message).toContain('This agent is active.')
    expect(agentsApi.update).toHaveBeenCalledWith(3, { status: 'archived' })
    expect(agentsApi.remove).toHaveBeenCalledWith(3)
    expect(vi.mocked(agentsApi.update).mock.invocationCallOrder[0]).toBeLessThan(
      vi.mocked(agentsApi.remove).mock.invocationCallOrder[0]
    )
    expect(router.currentRoute.value.name).toBe('ai-assistants')
  })

  it('leaves the person where they went while the delete was running', async () => {
    let finishDelete: () => void = () => {}
    vi.mocked(agentsApi.remove).mockReturnValue(
      new Promise<void>((resolve) => (finishDelete = resolve))
    )
    const { router, wrapper } = await openPage()
    let loadPage: (page: object) => void = () => {}
    const page = new Promise<object>((resolve) => (loadPage = resolve))
    router.addRoute({ path: '/elsewhere', component: () => page as never })

    await wrapper.get('[data-testid="btn-delete-assistant"]').trigger('click')
    await flushPromises()
    const leaving = router.push('/elsewhere')
    await flushPromises()
    finishDelete()
    await flushPromises()
    loadPage({ template: '<p />' })
    await leaving

    expect(router.currentRoute.value.path).toBe('/elsewhere')
  })

  it('deletes a card of the list by the status it shows', async () => {
    vi.mocked(agentsApi.gallery).mockResolvedValue([{ id: 5, status: 'published' } as GalleryCard])
    vi.mocked(agentsApi.update).mockResolvedValue(agent({ status: 'archived' }))
    const { router, wrapper } = await openPage('/ai/agents')

    wrapper.getComponent(AssistantGallery).vm.$emit('delete', 5)
    await flushPromises()

    expect(agentsApi.update).toHaveBeenCalledWith(5, { status: 'archived' })
    expect(agentsApi.remove).toHaveBeenCalledWith(5)
    expect(router.currentRoute.value.name).toBe('ai-assistants')
  })

  it('stays in the editor when the delete is refused or fails', async () => {
    const { router, wrapper } = await openPage()
    const button = wrapper.get('[data-testid="btn-delete-assistant"]')

    confirmMock.mockResolvedValueOnce(false)
    await button.trigger('click')
    await flushPromises()
    expect(agentsApi.remove).not.toHaveBeenCalled()

    vi.mocked(agentsApi.remove).mockRejectedValue(new Error('offline'))
    await button.trigger('click')
    await flushPromises()

    expect(errorMock).toHaveBeenCalledTimes(1)
    expect(router.currentRoute.value.name).toBe('ai-assistant-builder')
    expect(wrapper.find('[data-testid="section-assistant-builder"]').exists()).toBe(true)
  })
})
