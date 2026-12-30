import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import BuilderInstructions from '@/components/assistants/BuilderInstructions.vue'
import { agentsApi, emptyAgentDraft, type Agent } from '@/services/api/agentsApi'
import { instructionsUnsaved, useAgentPublishing } from '@/composables/useAgentPublishing'
import { useAgentsStore } from '@/stores/agents'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'

const en = loadAllMessages('en')

const getPromptMock = vi.fn()
const updatePromptMock = vi.fn()

vi.mock('@/services/api/promptsApi', () => ({
  promptsApi: {
    getPrompt: (...args: unknown[]) => getPromptMock(...args),
    updatePrompt: (...args: unknown[]) => updatePromptMock(...args),
  },
}))

vi.mock('@/services/api/agentsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/api/agentsApi')>()
  return {
    ...actual,
    agentsApi: { ...actual.agentsApi, update: vi.fn().mockResolvedValue({}) },
  }
})

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ error: vi.fn(), success: vi.fn(), warning: vi.fn() }),
}))

function agent(overrides: Partial<Agent> = {}): Agent {
  return {
    id: 3,
    slug: 'offer-helper',
    name: 'Offer helper',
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
  } as Agent
}

function mountInstructions(current: Agent) {
  setActivePinia(createPinia())
  const store = useAgentsStore()
  store.current = current
  const i18n = createI18n({ legacy: false, locale: 'en', messages: { en: asI18nSchema(en) } })
  const wrapper = mount(BuilderInstructions, { global: { plugins: [i18n] } })
  return { wrapper, store }
}

async function writeInstructions(
  wrapper: ReturnType<typeof mountInstructions>['wrapper'],
  text: string
) {
  await flushPromises()
  const field = wrapper.get('[data-testid="input-assistant-instructions"]')
  await field.setValue(text)
  await field.trigger('change')
  await flushPromises()
}

/** Types without leaving the field: setValue() would also send the change event. */
async function type(wrapper: ReturnType<typeof mountInstructions>['wrapper'], text: string) {
  const field = wrapper.get('[data-testid="input-assistant-instructions"]')
  ;(field.element as HTMLTextAreaElement).value = text
  await field.trigger('input')
}

describe('BuilderInstructions derived texts', () => {
  beforeEach(() => {
    getPromptMock.mockReset()
    updatePromptMock.mockReset()
    updatePromptMock.mockResolvedValue({})
  })

  it('changes nothing when an agent is only opened', async () => {
    getPromptMock.mockResolvedValue({ prompt: 'You are a helpful AI assistant.' })
    const { store } = mountInstructions(agent())
    await flushPromises()

    expect(store.current?.description).toBeNull()
    expect(store.current?.draft?.behaviour.greeting).toBe('')
    expect(store.dirty).toBe(false)
  })

  it('fills an empty description and greeting from the instructions just written', async () => {
    getPromptMock.mockResolvedValue({ prompt: 'You are a helpful AI assistant.' })
    const { wrapper, store } = mountInstructions(agent())
    await writeInstructions(
      wrapper,
      'Write an offer from the price list and cite every price. Use the current list only.'
    )

    expect(store.current?.description).toBe(
      'Write an offer from the price list and cite every price.'
    )
    expect(store.current?.draft?.behaviour.greeting).toBe("Hi, I'm Offer helper. How can I help?")
    expect(store.dirty).toBe(true)
  })

  it('never overwrites texts the user typed', async () => {
    getPromptMock.mockResolvedValue({ prompt: '' })
    const draft = emptyAgentDraft()
    draft.behaviour.greeting = 'Hey there.'
    const { wrapper, store } = mountInstructions(agent({ description: 'My own words.', draft }))
    await writeInstructions(wrapper, 'Write an offer from the price list.')

    expect(store.current?.description).toBe('My own words.')
    expect(store.current?.draft?.behaviour.greeting).toBe('Hey there.')
    expect(store.dirty).toBe(false)
  })

  it('leaves the next agent alone when saving outlasts the switch', async () => {
    getPromptMock.mockResolvedValue({ prompt: 'You are a helpful AI assistant.' })
    let finishSave: (value: object) => void = () => {}
    updatePromptMock.mockReturnValue(new Promise((resolve) => (finishSave = resolve)))
    const { wrapper, store } = mountInstructions(agent())
    await writeInstructions(wrapper, 'Write an offer from the price list.')

    store.current = agent({ id: 4, promptId: 10 })
    await flushPromises()
    finishSave({})
    await flushPromises()

    expect(store.current?.description).toBeNull()
    expect(store.current?.draft?.behaviour.greeting).toBe('')
    expect(store.dirty).toBe(false)
  })

  it('derives nothing when the instructions are empty', async () => {
    getPromptMock.mockResolvedValue({ prompt: 'You are a helpful AI assistant.' })
    const { wrapper, store } = mountInstructions(agent())
    await writeInstructions(wrapper, '')

    expect(store.current?.description).toBeNull()
    expect(store.current?.draft?.behaviour.greeting).toBe('')
    expect(store.dirty).toBe(false)
  })

  it('lets a publish wait for the instructions that are still being saved', async () => {
    getPromptMock.mockResolvedValue({ prompt: 'Old.' })
    let finish: () => void = () => {}
    updatePromptMock.mockReturnValue(new Promise<void>((resolve) => (finish = resolve)))
    const { wrapper, store } = mountInstructions(agent())
    await writeInstructions(wrapper, 'You plan removals.')

    let publishing!: ReturnType<typeof useAgentPublishing>
    mount(
      { setup: () => ((publishing = useAgentPublishing()), () => null) },
      { global: { plugins: [createI18n({ legacy: false, locale: 'en', messages: {} })] } }
    )
    let flushed = false
    const flush = publishing.flushEdits().then(() => (flushed = true))
    await flushPromises()
    expect(flushed).toBe(false)

    finish()
    await flush
    // The description taken from them went along.
    expect(store.dirty).toBe(false)
    expect(agentsApi.update).toHaveBeenCalledWith(
      3,
      expect.objectContaining({ description: 'You plan removals.' })
    )
  })

  it('saves while typing, in order, and derives nothing from half a sentence', async () => {
    vi.useFakeTimers()
    getPromptMock.mockResolvedValue({ prompt: 'Old.' })
    const answers: (() => void)[] = []
    updatePromptMock.mockImplementation(() => new Promise<void>((resolve) => answers.push(resolve)))
    const { wrapper, store } = mountInstructions(agent())
    await flushPromises()
    await type(wrapper, 'You plan')
    expect(instructionsUnsaved.value).toBe(true)
    await vi.advanceTimersByTimeAsync(1000)
    await type(wrapper, 'You plan removals.')
    await vi.advanceTimersByTimeAsync(1000)

    // The second text waits for the first one.
    expect(updatePromptMock.mock.calls).toEqual([[9, { prompt: 'You plan' }]])
    answers[0]()
    await flushPromises()
    expect(instructionsUnsaved.value).toBe(true)
    expect(updatePromptMock).toHaveBeenLastCalledWith(9, { prompt: 'You plan removals.' })
    answers[1]()
    await flushPromises()

    expect(instructionsUnsaved.value).toBe(false)
    expect(store.current?.description).toBeNull()
    vi.useRealTimers()
  })

  it('lets nothing go on with the old instructions when the new ones could not be saved', async () => {
    getPromptMock.mockResolvedValue({ prompt: 'Old.' })
    updatePromptMock.mockRejectedValue(new Error('offline'))
    const { wrapper } = mountInstructions(agent())
    await writeInstructions(wrapper, 'You plan removals.')
    let publishing!: ReturnType<typeof useAgentPublishing>
    mount(
      { setup: () => ((publishing = useAgentPublishing()), () => null) },
      { global: { plugins: [createI18n({ legacy: false, locale: 'en', messages: {} })] } }
    )
    await expect(publishing.flushEdits()).rejects.toThrow('instructions_unsaved')

    // Trying again is enough once the server answers.
    updatePromptMock.mockResolvedValue({})
    await publishing.flushEdits()
    expect(updatePromptMock).toHaveBeenLastCalledWith(9, { prompt: 'You plan removals.' })
  })

  it('saves what was typed last when the page is left', async () => {
    getPromptMock.mockResolvedValue({ prompt: 'Old.' })
    const { wrapper, store } = mountInstructions(agent())
    await flushPromises()
    await type(wrapper, 'You plan removals.')
    store.clear()
    wrapper.unmount()
    await flushPromises()

    expect(updatePromptMock).toHaveBeenCalledWith(9, { prompt: 'You plan removals.' })
    expect(instructionsUnsaved.value).toBe(false)
  })
})
