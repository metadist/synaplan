import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import AssistantPublishSection from '@/components/assistants/AssistantPublishSection.vue'
import {
  agentsApi,
  type AgentTriggers,
  emptyAgentDraft,
  type Agent,
} from '@/services/api/agentsApi'
import { ApiError } from '@/services/api/httpClient'
import { useAgentsStore } from '@/stores/agents'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'

const en = loadAllMessages('en')

const errorMock = vi.fn()
const successMock = vi.fn()
const warningMock = vi.fn()
const confirmMock = vi.fn()

vi.mock('@/services/api/agentsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/api/agentsApi')>()
  return {
    ...actual,
    agentsApi: {
      versions: vi.fn().mockResolvedValue([]),
      usage: vi.fn().mockResolvedValue({ byVersion: [], byDay: [] }),
      publish: vi.fn(),
      update: vi.fn(),
      get: vi.fn(),
      remove: vi.fn(),
      triggers: vi.fn(),
    },
  }
})

const getPromptMock = vi.fn()
let iamSharing = true

vi.mock('@/composables/useIamFeature', () => ({ isIamSharingEnabled: () => iamSharing }))

vi.mock('@/services/api/promptsApi', () => ({
  promptsApi: {
    getPrompt: (...args: unknown[]) => getPromptMock(...args),
  },
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({
    error: errorMock,
    success: successMock,
    warning: warningMock,
  }),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm: confirmMock }),
}))

function agent(overrides: Partial<Agent> = {}): Agent {
  return {
    id: 3,
    slug: 'contract-review',
    name: 'Contract review',
    description: null,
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

function mountSection() {
  const i18n = createI18n({ legacy: false, locale: 'en', messages: { en: asI18nSchema(en) } })
  return mount(AssistantPublishSection, {
    global: {
      plugins: [i18n],
      stubs: { ShareDialog: true, AssistantUsagePanel: true },
    },
  })
}

describe('AssistantPublishSection', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    errorMock.mockReset()
    successMock.mockReset()
    warningMock.mockReset()
    confirmMock.mockReset()
    confirmMock.mockResolvedValue(false)
    getPromptMock.mockReset()
    getPromptMock.mockResolvedValue({ prompt: '' })
    iamSharing = true
    vi.mocked(agentsApi.publish).mockReset()
    vi.mocked(agentsApi.update).mockReset()
    vi.mocked(agentsApi.get).mockReset()
    vi.mocked(agentsApi.triggers).mockReset()
    vi.mocked(agentsApi.versions).mockResolvedValue([])
    vi.mocked(agentsApi.usage).mockResolvedValue({ byVersion: [], byDay: [] })
    useAgentsStore().current = agent()
  })

  const triggerState = (starts: Partial<AgentTriggers>): AgentTriggers => ({
    savedTasksEnabled: true,
    availableKinds: [],
    rows: [],
    ...starts,
  })
  const asked = () => String(confirmMock.mock.calls[0]?.[0].message)

  it('names the tasks a publish turns on again before it publishes', async () => {
    const store = useAgentsStore()
    store.current = agent({ description: 'Checks' })
    const flushed = vi.spyOn(store, 'flushSave').mockResolvedValue()
    vi.mocked(agentsApi.triggers).mockResolvedValue(
      triggerState({ startsOnPublish: ['Weekly report', 'Mail · 4:7'], startsOnRestore: ['Other'] })
    )
    await mountSection().get('[data-testid="btn-publish-assistant"]').trigger('click')
    await flushPromises()

    expect(asked()).toMatch(
      /\n\nThese tasks do not run now\. This turns them on again:\n · Weekly report\n · Mail · 4:7$/
    )
    expect(agentsApi.publish).not.toHaveBeenCalled()
    // The server answers for the saved draft.
    expect(flushed.mock.invocationCallOrder[0]).toBeLessThan(
      vi.mocked(agentsApi.triggers).mock.invocationCallOrder[0]
    )
  })

  it.each([
    ['none starts', triggerState({ startsOnPublish: [] }), false],
    [
      'nothing changed and it will be refused',
      triggerState({ unpublishedChanges: false, startsOnPublish: ['Weekly report'] }),
      false,
    ],
    ['the server does not say which', triggerState({}), true],
  ])('asks before a publish when %s', async (_case, state, hint) => {
    useAgentsStore().current = agent({ description: 'Checks' })
    vi.mocked(agentsApi.triggers).mockResolvedValue(state)
    await mountSection().get('[data-testid="btn-publish-assistant"]').trigger('click')
    await flushPromises()

    expect(asked().includes('If tasks of this agent are off now')).toBe(hint)
    expect(asked()).not.toContain('do not run now')
  })

  it('names what a restore turns on and restores only after a yes', async () => {
    useAgentsStore().current = agent({ status: 'archived' })
    vi.mocked(agentsApi.triggers).mockResolvedValue(
      triggerState({ startsOnRestore: ['Weekly report'] })
    )
    const wrapper = mountSection()
    await wrapper.get('[data-testid="btn-unarchive-assistant"]').trigger('click')
    await flushPromises()
    expect(asked()).toBe('These tasks do not run now. This turns them on again:\n · Weekly report')
    expect(agentsApi.update).not.toHaveBeenCalled()

    confirmMock.mockResolvedValue(true)
    await wrapper.get('[data-testid="btn-unarchive-assistant"]').trigger('click')
    await flushPromises()
    expect(agentsApi.update).toHaveBeenCalledWith(3, { status: 'published' })
  })

  it('restores an agent without tasks straight away', async () => {
    useAgentsStore().current = agent({ status: 'archived' })
    vi.mocked(agentsApi.triggers).mockResolvedValue(triggerState({ startsOnRestore: [] }))
    await mountSection().get('[data-testid="btn-unarchive-assistant"]').trigger('click')
    await flushPromises()

    expect(confirmMock).not.toHaveBeenCalled()
    expect(agentsApi.update).toHaveBeenCalledWith(3, { status: 'published' })
  })

  it('lets no other button ask while the tasks are looked up, and asks nothing about an agent left meanwhile', async () => {
    const store = useAgentsStore()
    store.current = agent({ status: 'published', description: 'Checks' })
    let answer: (state: AgentTriggers) => void = () => {}
    vi.mocked(agentsApi.triggers).mockReturnValue(new Promise((resolve) => (answer = resolve)))
    const wrapper = mountSection()
    await wrapper.get('[data-testid="btn-publish-assistant"]').trigger('click')
    await flushPromises()
    // Disabled, it would lose the focus that its question gives back.
    const clicked = wrapper.get('[data-testid="btn-publish-assistant"]')
    expect(clicked.attributes('disabled')).toBeUndefined()
    expect(clicked.attributes('aria-disabled')).toBe('true')
    await clicked.trigger('click')
    expect(agentsApi.triggers).toHaveBeenCalledTimes(1)
    for (const button of ['pause', 'archive', 'delete']) {
      expect(
        wrapper.get(`[data-testid="btn-${button}-assistant"]`).attributes('disabled')
      ).toBeDefined()
    }

    store.current = agent({ id: 4, status: 'published', description: 'Other' })
    answer(triggerState({ startsOnPublish: ['Weekly report'] }))
    await flushPromises()
    expect(confirmMock).not.toHaveBeenCalled()
    expect(
      wrapper.get('[data-testid="btn-archive-assistant"]').attributes('disabled')
    ).toBeUndefined()
  })

  it('renders Publish and Share', () => {
    const wrapper = mountSection()

    expect(wrapper.get('[data-testid="btn-publish-assistant"]').text()).toBe('Publish')
    const share = wrapper.get('[data-testid="btn-share-assistant"]')
    expect(share.text()).toBe('Share')
    expect((share.element as HTMLButtonElement).disabled).toBe(false)
    expect(wrapper.get('[data-testid="hint-share-draft"]').text()).toContain('draft')
    expect(wrapper.get('[data-testid="btn-delete-assistant"]').text()).toBe('Delete')
  })

  it('does not mention sharing while it is switched off', () => {
    iamSharing = false
    const wrapper = mountSection()

    expect(wrapper.find('[data-testid="btn-share-assistant"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="hint-share-draft"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="btn-publish-assistant"]').exists()).toBe(true)
  })

  it('disables share on an archived assistant', () => {
    useAgentsStore().current = agent({ status: 'archived' })
    const wrapper = mountSection()
    expect(
      (wrapper.get('[data-testid="btn-share-assistant"]').element as HTMLButtonElement).disabled
    ).toBe(true)
  })

  it('does not toast publishFailed when saving the draft fails', async () => {
    const store = useAgentsStore()
    store.current = agent()
    store.dirty = true
    vi.mocked(agentsApi.update).mockRejectedValue(new Error('models.chat must be a catalog key'))
    confirmMock.mockResolvedValue(true)

    const wrapper = mountSection()
    await wrapper.get('[data-testid="btn-publish-assistant"]').trigger('click')
    await vi.waitFor(() => {
      expect(agentsApi.update).toHaveBeenCalled()
    })

    expect(agentsApi.publish).not.toHaveBeenCalled()
    expect(errorMock).not.toHaveBeenCalledWith('Could not publish the assistant')
  })

  it('offers the derived description once before sharing an agent that has none', async () => {
    getPromptMock.mockResolvedValue({
      prompt: 'Write an offer from the price list and cite every price. Use the current list only.',
    })
    vi.mocked(agentsApi.update).mockResolvedValue(agent())
    const wrapper = mountSection()

    await wrapper.get('[data-testid="btn-share-assistant"]').trigger('click')
    const field = await vi.waitFor(() => wrapper.get('[data-testid="input-share-description"]'))
    expect((field.element as HTMLTextAreaElement).value).toBe(
      'Write an offer from the price list and cite every price.'
    )

    await wrapper.get('[data-testid="btn-share-description-save"]').trigger('click')
    await vi.waitFor(() => {
      expect(agentsApi.update).toHaveBeenCalledWith(3, {
        description: 'Write an offer from the price list and cite every price.',
      })
    })
    expect(wrapper.find('[data-testid="section-share-description"]').exists()).toBe(false)
    expect(useAgentsStore().current?.description).toBe(
      'Write an offer from the price list and cite every price.'
    )
  })

  it('asks for the description in the words of the button that was pressed', async () => {
    getPromptMock.mockResolvedValue({ prompt: 'Write an offer from the price list.' })
    const wrapper = mountSection()
    const ask = () => ({
      hint: wrapper.get('[data-testid="hint-description-ask"]').text(),
      save: wrapper.get('[data-testid="btn-share-description-save"]').text(),
    })

    await wrapper.get('[data-testid="btn-publish-assistant"]').trigger('click')
    await vi.waitFor(() => expect(ask().save).toBe('Save and publish'))
    expect(ask().hint).not.toMatch(/share/i)

    await wrapper.get('[data-testid="btn-share-assistant"]').trigger('click')
    await vi.waitFor(() => expect(ask().save).toBe('Save and share'))
    expect(ask().hint).toMatch(/share/i)
  })

  it('keeps what was typed into the open ask when the button is pressed again', async () => {
    getPromptMock.mockResolvedValue({ prompt: 'Write an offer from the price list.' })
    const wrapper = mountSection()

    await wrapper.get('[data-testid="btn-publish-assistant"]').trigger('click')
    const field = await vi.waitFor(() => wrapper.get('[data-testid="input-share-description"]'))
    await field.setValue('Writes offers for our shop.')
    await wrapper.get('[data-testid="btn-share-assistant"]').trigger('click')
    await flushPromises()

    expect((field.element as HTMLTextAreaElement).value).toBe('Writes offers for our shop.')
    expect(wrapper.get('[data-testid="btn-share-description-save"]').text()).toBe('Save and share')
  })

  it('closes the ask when another agent is opened', async () => {
    getPromptMock.mockResolvedValue({ prompt: 'You are a contract reviewer for hotels.' })
    const wrapper = mountSection()
    await wrapper.get('[data-testid="btn-share-assistant"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="section-share-description"]').exists()).toBe(true)

    useAgentsStore().current = agent({ id: 4 })
    await flushPromises()

    expect(wrapper.find('[data-testid="section-share-description"]').exists()).toBe(false)
  })

  it('drops the offered sentence once written instructions filled the description', async () => {
    getPromptMock.mockResolvedValue({ prompt: 'You are a helpful AI assistant.' })
    const wrapper = mountSection()
    await wrapper.get('[data-testid="btn-publish-assistant"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="section-share-description"]').exists()).toBe(true)

    useAgentsStore().current!.description = 'Checks contracts.'
    await flushPromises()

    expect(wrapper.find('[data-testid="section-share-description"]').exists()).toBe(false)
  })

  it('keeps a sentence the user typed when the description is filled meanwhile', async () => {
    getPromptMock.mockResolvedValue({ prompt: 'You are a helpful AI assistant.' })
    vi.mocked(agentsApi.update).mockResolvedValue(agent())
    const wrapper = mountSection()
    await wrapper.get('[data-testid="btn-share-assistant"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-testid="input-share-description"]').setValue('My own words.')

    useAgentsStore().current!.description = 'Checks contracts.'
    await flushPromises()
    await wrapper.get('[data-testid="btn-share-assistant"]').trigger('click')
    await wrapper.get('[data-testid="btn-share-description-save"]').trigger('click')
    await flushPromises()

    expect(agentsApi.update).toHaveBeenCalledWith(3, { description: 'My own words.' })
    expect(wrapper.getComponent({ name: 'ShareDialog' }).props('isOpen')).toBe(true)
  })

  it('does not ask when the description was filled while the sentence was being read', async () => {
    let finishRead: (value: object) => void = () => {}
    getPromptMock.mockReturnValue(new Promise((resolve) => (finishRead = resolve)))
    const wrapper = mountSection()
    await wrapper.get('[data-testid="btn-share-assistant"]').trigger('click')

    useAgentsStore().current!.description = 'Checks contracts.'
    finishRead({ prompt: 'You are a helpful AI assistant.' })
    await flushPromises()

    expect(wrapper.find('[data-testid="section-share-description"]').exists()).toBe(false)
    expect(wrapper.getComponent({ name: 'ShareDialog' }).props('isOpen')).toBe(true)
  })

  it('asks nothing when another agent was opened while the sentence was being read', async () => {
    let finishRead: (value: object) => void = () => {}
    getPromptMock.mockReturnValue(new Promise((resolve) => (finishRead = resolve)))
    const wrapper = mountSection()
    await wrapper.get('[data-testid="btn-share-assistant"]').trigger('click')

    useAgentsStore().current = agent({ id: 4 })
    finishRead({ prompt: 'You are a contract reviewer for hotels.' })
    await flushPromises()

    expect(wrapper.find('[data-testid="section-share-description"]').exists()).toBe(false)
    expect(wrapper.getComponent({ name: 'ShareDialog' }).props('isOpen')).toBe(false)
  })

  it('shares straight away when a description already exists', async () => {
    useAgentsStore().current = agent({ description: 'Already described.' })
    const wrapper = mountSection()

    await wrapper.get('[data-testid="btn-share-assistant"]').trigger('click')

    expect(wrapper.find('[data-testid="section-share-description"]').exists()).toBe(false)
    expect(getPromptMock).not.toHaveBeenCalled()
  })

  it('reloads the assistant when publish reports nothing_changed', async () => {
    const published = agent({ status: 'published', publishedVersionId: 1 })
    vi.mocked(agentsApi.publish).mockRejectedValue(
      new ApiError(409, 'nothing_changed', 'nothing_changed')
    )
    vi.mocked(agentsApi.get).mockResolvedValue(published)
    confirmMock.mockResolvedValue(true)

    const wrapper = mountSection()
    await wrapper.get('[data-testid="btn-publish-assistant"]').trigger('click')
    await vi.waitFor(() => {
      expect(warningMock).toHaveBeenCalledWith('Nothing changed since the last version')
    })

    expect(errorMock).not.toHaveBeenCalled()
    expect(agentsApi.get).toHaveBeenCalledWith(3)
    expect(useAgentsStore().current?.status).toBe('published')
  })
})
