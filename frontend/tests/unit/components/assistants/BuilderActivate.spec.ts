import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import BuilderActivate from '@/components/assistants/BuilderActivate.vue'
import { useAgentBuilder } from '@/composables/useAgentBuilder'
import { trackInstructionSave } from '@/composables/useAgentPublishing'
import {
  agentsApi,
  emptyAgentDraft,
  type Agent,
  type AgentTriggers,
} from '@/services/api/agentsApi'
import { useAgentsStore } from '@/stores/agents'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'

const successMock = vi.fn()
const errorMock = vi.fn()
const confirmMock = vi.fn()

vi.mock('@/services/api/agentsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/api/agentsApi')>()
  return {
    ...actual,
    agentsApi: { publish: vi.fn(), update: vi.fn(), get: vi.fn(), triggers: vi.fn() },
  }
})
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ error: errorMock, success: successMock, warning: vi.fn() }),
}))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm: confirmMock }) }))

function agent(overrides: Partial<Agent> = {}): Agent {
  const draft = emptyAgentDraft()
  draft.triggers.schedules = [
    {
      id: 'sch-1',
      enabled: true,
      every: { unit: 'day', at: '07:00' },
      instruction: 'Collect the open-source news',
      delivery: 'email',
      tz: 'Asia/Tokyo',
    },
  ] as unknown as typeof draft.triggers.schedules
  return {
    id: 3,
    slug: 'news',
    name: 'News',
    description: 'Collects news',
    icon: '',
    status: 'draft',
    promptId: 9,
    parentId: null,
    source: 'manual',
    routable: false,
    publishedVersionId: null,
    draft,
    createdAt: 1,
    updatedAt: 1,
    ...overrides,
  }
}

const state = (overrides: Partial<AgentTriggers> = {}): AgentTriggers => ({
  savedTasksEnabled: true,
  availableKinds: [],
  rows: [],
  startsOnPublish: [],
  startsOnRestore: [],
  unpublishedChanges: false,
  ...overrides,
})

const running = state({
  rows: [
    {
      id: 'sch-1',
      type: 'schedule',
      kind: null,
      label: 'Every day at 07:00',
      status: 'on',
      savedTaskId: 5,
      live: true,
      nextRunAt: '2026-12-31T06:00:00+00:00',
    },
  ] as unknown as AgentTriggers['rows'],
})

async function mountCard(current: Agent, answer = state()) {
  useAgentsStore().current = current
  vi.mocked(agentsApi.triggers).mockResolvedValue(answer)
  const i18n = createI18n({
    legacy: false,
    locale: 'en',
    messages: { en: asI18nSchema(loadAllMessages('en')) },
  })
  const wrapper = mount(BuilderActivate, {
    global: { plugins: [i18n], stubs: { RouterLink: { template: '<a><slot /></a>' } } },
  })
  await flushPromises()
  const has = (id: string) => wrapper.find(`[data-testid="${id}"]`).exists()
  const click = async (id: string) => {
    await wrapper.get(`[data-testid="${id}"]`).trigger('click')
    await flushPromises()
  }
  return { wrapper, has, click }
}

describe('BuilderActivate', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.resetAllMocks()
    confirmMock.mockResolvedValue(true)
  })

  it('calls a mailbox what the person calls it, never by its number', async () => {
    const draft = emptyAgentDraft()
    draft.triggers.events = [
      { id: 'mail-1', kind: 'mail', mailbox: '4:7', enabled: true, rule: { match: 'any' } },
    ] as unknown as typeof draft.triggers.events
    const answer = state({
      rows: [
        { id: 'mail-1', kind: 'mail', target: { kind: 'mail', name: 'Support', id: '4:7' } },
      ] as unknown as AgentTriggers['rows'],
    })
    const { wrapper } = await mountCard(agent({ draft }), answer)

    const does = wrapper.get('[data-testid="list-activate-does"]').text()
    expect(does).toContain('When mail arrives in Support.')
    expect(does).not.toContain('4:7')
  })

  it('says what the agent will do and activates it with one press', async () => {
    const { wrapper, click, has } = await mountCard(agent())
    expect(wrapper.get('[data-testid="badge-assistant-status"]').text()).toBe('Not active')
    expect(wrapper.get('[data-testid="list-activate-does"]').text()).toContain(
      'Every day at 07:00. You get the result by email.'
    )
    expect(wrapper.text()).not.toMatch(/model|skill|publish|runs as/i)

    vi.mocked(agentsApi.get).mockResolvedValue(
      agent({ status: 'published', publishedVersionId: 1 })
    )
    vi.mocked(agentsApi.triggers).mockResolvedValue(running)
    await click('btn-activate-assistant')

    expect(confirmMock).not.toHaveBeenCalled()
    expect(agentsApi.publish).toHaveBeenCalledWith(3, '')
    expect(successMock).toHaveBeenCalledWith('Your agent is active.')
    expect(wrapper.get('[data-testid="badge-assistant-status"]').text()).toBe('Active')
    expect(wrapper.get('[data-testid="text-next-run-sch-1"]').text()).toMatch(
      /^Next run: Thursday, December 31 at 0?3:00/
    )
    expect(has('btn-activate-assistant')).toBe(false)
  })

  it('offers to apply a change once the server says that it counts', async () => {
    const live = agent({ status: 'published', publishedVersionId: 1 })
    const { wrapper, click, has } = await mountCard(live, running)
    const store = useAgentsStore()
    vi.mocked(agentsApi.update).mockImplementation(async () => store.current!)

    const edit = async (change: () => void, answer: AgentTriggers) => {
      vi.mocked(agentsApi.triggers).mockResolvedValue(answer)
      change()
      store.dirty = true
      await wrapper.vm.$nextTick()
      await store.flushSave()
      await flushPromises()
    }
    await edit(() => (store.current!.name = 'Daily news'), running)
    expect(has('btn-activate-assistant')).toBe(false)
    expect(has('text-activate-hint')).toBe(false)

    const greeted = emptyAgentDraft()
    greeted.behaviour.greeting = 'Hi'
    await edit(() => (store.current!.draft = greeted), {
      ...running,
      unpublishedChanges: true,
    })
    expect(wrapper.get('[data-testid="btn-activate-assistant"]').text()).toBe('Apply changes')
    expect(wrapper.get('[data-testid="text-activate-hint"]').text()).toContain('Apply changes')

    vi.mocked(agentsApi.triggers).mockResolvedValue(running)
    vi.mocked(agentsApi.get).mockResolvedValue({ ...live, publishedVersionId: 2 })
    await click('btn-activate-assistant')
    expect(successMock).toHaveBeenCalledWith('Your changes are in use.')
    expect(has('btn-activate-assistant')).toBe(false)
  })

  it('asks again after instructions were saved: they are no part of the draft', async () => {
    const { has } = await mountCard(agent({ status: 'published', publishedVersionId: 1 }), running)
    vi.mocked(agentsApi.triggers).mockResolvedValue({ ...running, unpublishedChanges: true })
    trackInstructionSave(Promise.resolve())
    await flushPromises()
    expect(has('btn-activate-assistant')).toBe(true)
  })

  it('says in its own words that activating failed', async () => {
    const { click } = await mountCard(agent())
    vi.mocked(agentsApi.publish).mockRejectedValue(new Error('no'))
    await click('btn-activate-assistant')
    expect(errorMock).toHaveBeenCalledWith('The agent could not be activated.')
  })

  it('hands the first thing the agent is asked for to the test', async () => {
    const { click } = await mountCard(agent())
    const { testRequest, testRequests } = useAgentBuilder()
    const before = testRequests.value
    await click('btn-try-assistant')
    expect(testRequests.value).toBe(before + 1)
    expect(testRequest.value).toEqual({ text: 'Collect the open-source news', searches: true })
  })

  it('does not promise a schedule while saved tasks are off', async () => {
    const { wrapper } = await mountCard(agent(), state({ savedTasksEnabled: false }))
    expect(wrapper.get('[data-testid="list-activate-does"]').text()).toBe(
      'Answers when you chat with it.'
    )
  })

  it('does not promise a mail rule while saved tasks are off, but a channel stays', async () => {
    const draft = emptyAgentDraft()
    draft.triggers.events = [
      { id: 'mail-1', kind: 'mail', mailbox: '4:7', enabled: true, rule: { match: 'any' } },
      { id: 'mcp-1', kind: 'mcp', enabled: true },
    ] as unknown as typeof draft.triggers.events
    const { wrapper } = await mountCard(agent({ draft }), state({ savedTasksEnabled: false }))
    const does = wrapper.get('[data-testid="list-activate-does"]').text()
    expect(does).not.toContain('mail')
    expect(wrapper.findAll('[data-testid="list-activate-does"] li')).toHaveLength(2)
  })

  it.each([
    ['off', 'Its saved task is off. Open tasks'],
    ['paused_auto', 'Its saved task was paused automatically. Open tasks'],
  ])('says so when the task of a schedule is %s', async (status, text) => {
    const answer = state({
      rows: [
        { id: 'sch-1', status, savedTaskId: 5, live: true },
      ] as unknown as AgentTriggers['rows'],
    })
    const { wrapper } = await mountCard(agent({ status: 'published' }), answer)
    expect(wrapper.get('[data-testid="text-stopped-sch-1"]').text()).toBe(text)

    const { has } = await mountCard(agent({ status: 'archived' }), answer)
    expect(has('text-stopped-sch-1')).toBe(false)
  })

  it('pauses after a yes and resumes straight away', async () => {
    const { wrapper, click } = await mountCard(agent({ status: 'published' }), running)
    confirmMock.mockResolvedValueOnce(false)
    await click('btn-pause-assistant')
    expect(agentsApi.update).not.toHaveBeenCalled()

    vi.mocked(agentsApi.update).mockResolvedValue(agent({ status: 'paused' }))
    await click('btn-pause-assistant')
    expect(agentsApi.update).toHaveBeenCalledWith(3, { status: 'paused' })
    expect(wrapper.get('[data-testid="badge-assistant-status"]').text()).toBe('Paused')

    await click('btn-resume-assistant')
    expect(agentsApi.update).toHaveBeenLastCalledWith(3, { status: 'published' })
  })

  it('keeps what was typed a moment before the pause', async () => {
    const { wrapper, click } = await mountCard(agent({ status: 'published' }), running)
    const store = useAgentsStore()
    store.current!.name = 'Morning news'
    store.dirty = true
    vi.mocked(agentsApi.update).mockResolvedValue(agent({ status: 'paused' }))

    await click('btn-pause-assistant')

    expect(store.current?.name).toBe('Morning news')
    expect(store.dirty).toBe(true)
    expect(wrapper.get('[data-testid="badge-assistant-status"]').text()).toBe('Paused')
  })

  it('keeps what is typed while the agent is being activated', async () => {
    const { wrapper, click } = await mountCard(agent())
    const store = useAgentsStore()
    vi.mocked(agentsApi.get).mockImplementation(async () => {
      store.current!.name = 'Morning news'
      store.markDirty()
      return agent({ status: 'published' })
    })

    await click('btn-activate-assistant')

    expect(store.current?.name).toBe('Morning news')
    expect(store.hasUnsavedWork).toBe(true)
    expect(wrapper.get('[data-testid="badge-assistant-status"]').text()).toBe('Active')
    store.clear()
  })

  it('names what a restore turns on and restores only after a yes', async () => {
    const { click } = await mountCard(
      agent({ status: 'archived' }),
      state({ startsOnRestore: ['Weekly report'] })
    )
    confirmMock.mockResolvedValueOnce(false)
    await click('btn-unarchive-assistant')
    expect(confirmMock.mock.calls[0]?.[0].message).toBe(
      'These tasks do not run now. This turns them on again:\n · Weekly report'
    )
    expect(agentsApi.update).not.toHaveBeenCalled()

    await click('btn-unarchive-assistant')
    expect(agentsApi.update).toHaveBeenCalledWith(3, { status: 'published' })
  })

  it('restores an agent without tasks straight away', async () => {
    const { click } = await mountCard(agent({ status: 'archived' }))
    await click('btn-unarchive-assistant')
    expect(confirmMock).not.toHaveBeenCalled()
    expect(agentsApi.update).toHaveBeenCalledWith(3, { status: 'published' })
  })
})
