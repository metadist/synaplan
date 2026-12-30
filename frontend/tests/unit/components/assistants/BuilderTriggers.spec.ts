import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import BuilderTriggers from '@/components/assistants/BuilderTriggers.vue'
import { resetAccountTimezone } from '@/composables/useAccountTimezone'
import { useAgentBuilder } from '@/composables/useAgentBuilder'
import { agentsApi, emptyAgentDraft, type AgentTriggers } from '@/services/api/agentsApi'
import { inboundEmailHandlersApi } from '@/services/api/inboundEmailHandlersApi'
import { useAgentsStore } from '@/stores/agents'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'

const en = loadAllMessages('en')

const { mockGetProfile } = vi.hoisted(() => ({
  mockGetProfile: vi.fn(),
}))

vi.mock('@/services/api/agentsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/api/agentsApi')>()
  return {
    ...actual,
    agentsApi: {
      ...actual.agentsApi,
      triggers: vi.fn().mockResolvedValue({
        savedTasksEnabled: true,
        availableKinds: ['mail', 'widget', 'whatsapp'],
        rows: [],
      }),
    },
  }
})

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    user: { id: 4 },
    isImpersonating: false,
  }),
}))

vi.mock('@/services/api/profileApi', () => ({
  profileApi: {
    getProfile: (...args: unknown[]) => mockGetProfile(...args),
    updateProfile: vi.fn(),
  },
}))

vi.mock('@/services/api/widgetsApi', () => ({
  listWidgets: vi.fn().mockResolvedValue([]),
}))

vi.mock('@/services/api/inboundEmailHandlersApi', () => ({
  inboundEmailHandlersApi: { list: vi.fn().mockResolvedValue([]) },
}))

function answerRows(rows: AgentTriggers['rows']): void {
  vi.mocked(agentsApi.triggers).mockResolvedValueOnce({
    savedTasksEnabled: true,
    availableKinds: ['mail', 'widget', 'whatsapp'],
    rows,
  })
}

function mountTriggers(
  triggers: ReturnType<typeof emptyAgentDraft>['triggers'] = { events: [], schedules: [] }
) {
  setActivePinia(createPinia())
  const store = useAgentsStore()
  const draft = emptyAgentDraft()
  draft.triggers = triggers
  store.current = {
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
    draft,
    createdAt: 1,
    updatedAt: 1,
  }
  const i18n = createI18n({ legacy: false, locale: 'en', messages: { en: asI18nSchema(en) } })
  const wrapper = mount(BuilderTriggers, { global: { plugins: [i18n] } })
  return { wrapper, store }
}

describe('BuilderTriggers', () => {
  beforeEach(() => {
    resetAccountTimezone()
    mockGetProfile.mockReset()
    mockGetProfile.mockResolvedValue({
      success: true,
      profile: { timezone: 'Europe/Berlin' },
    })
  })

  it('shows the empty state without the word cron', () => {
    const { wrapper } = mountTriggers()
    expect(wrapper.get('[data-testid="state-triggers-empty"]').text()).toContain(
      'only answers when someone starts a chat'
    )
    expect(wrapper.text().toLowerCase()).not.toContain('cron')
  })

  it('says once that the agent works in your name and keeps identity words off personal rows', () => {
    const { wrapper } = mountTriggers({
      events: [{ id: 'wdg-1', kind: 'widget', widget: '4:main', enabled: true }],
      schedules: [{ id: 'sch-1', name: 'Morning news', enabled: true }],
    })

    expect(wrapper.get('[data-testid="text-runs-as-line"]').text()).toBe('It works in your name.')
    const text = wrapper.text()
    expect(text).not.toContain('Runs as the person talking')
    expect(text).not.toContain('Runs as the person using the app')
    expect(text).not.toContain('Runs on its own (as you)')
  })

  it('names the shared mailbox on a department mail event', () => {
    const { wrapper } = mountTriggers({
      events: [
        {
          id: 'mail-1',
          kind: 'mail',
          mailbox: '4:inbox',
          department: 'support@example.org',
          enabled: true,
        },
      ],
      schedules: [],
    })

    expect(wrapper.get('[data-testid="row-event-mail-1"]').text()).toContain(
      'Sends mail from the shared mailbox.'
    )
  })

  it('adds a weekly schedule from the form', async () => {
    const { wrapper, store } = mountTriggers()
    await wrapper.get('[data-testid="btn-add-schedule-empty"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-testid="input-schedule-instruction"]').setValue('Summarise contracts')
    await wrapper.get('[data-testid="btn-save-schedule"]').trigger('click')
    expect(store.current?.draft?.triggers.schedules).toHaveLength(1)
    expect(store.current?.draft?.triggers.schedules[0]).toMatchObject({
      instruction: 'Summarise contracts',
      tz: 'Europe/Berlin',
    })
    expect(wrapper.text().toLowerCase()).not.toContain('cron')
  })

  it('says that the task of a schedule is off while the draft has it on', async () => {
    answerRows([{ id: 'sch-1', kind: 'schedule', status: 'off', savedTaskId: 12 }])
    const { wrapper } = mountTriggers({
      events: [],
      schedules: [{ id: 'sch-1', name: 'Morning news', enabled: true }],
    })
    await flushPromises()

    const row = wrapper.get('[data-testid="row-schedule-sch-1"]')
    expect(row.get('[data-testid="text-task-status-sch-1"]').text()).toBe('Its saved task is off.')
    expect((row.get('input[type="checkbox"]').element as HTMLInputElement).checked).toBe(true)
  })

  it('says that the task of a mail rule was paused automatically', async () => {
    answerRows([{ id: 'mail-1', kind: 'mail', status: 'paused_auto', savedTaskId: 13 }])
    const { wrapper } = mountTriggers({
      events: [
        {
          id: 'mail-1',
          kind: 'mail',
          mailbox: '4:inbox',
          rule: { from: ['billing@example.org'] },
          enabled: true,
        },
      ],
      schedules: [],
    })
    await flushPromises()

    expect(wrapper.get('[data-testid="text-task-status-mail-1"]').text()).toBe(
      'Its saved task was paused automatically.'
    )
  })

  it('says when a schedule runs next and where its result goes', async () => {
    answerRows([
      {
        id: 'sch-1',
        kind: 'schedule',
        status: 'on',
        savedTaskId: 12,
        nextRunAt: '2026-12-31T06:00:00+00:00',
      },
    ])
    const { wrapper } = mountTriggers({
      events: [],
      schedules: [
        {
          id: 'sch-1',
          name: 'Morning news',
          enabled: true,
          cron: '0 7 * * *',
          tz: 'Europe/Berlin',
          delivery: 'email',
        },
      ],
    })
    await flushPromises()

    const row = wrapper.get('[data-testid="row-schedule-sch-1"]')
    expect(row.text()).toContain('Every day at 07:00. You get the result by email.')
    const next = row.get('[data-testid="text-row-next-run-sch-1"]').text()
    expect(next).toMatch(/^Next run: Thursday, December 31 at 0?7:00/)
  })

  it('says that the task is on when it is', async () => {
    answerRows([{ id: 'sch-1', kind: 'schedule', status: 'on', savedTaskId: 12 }])
    const { wrapper } = mountTriggers({
      events: [],
      schedules: [{ id: 'sch-1', name: 'Morning news', enabled: false }],
    })
    await flushPromises()

    expect(wrapper.get('[data-testid="text-task-status-sch-1"]').text()).toBe(
      'Its saved task is on.'
    )
  })

  it('says that switching off counts once the changes are applied while the task is still on', async () => {
    answerRows([
      { id: 'sch-1', kind: 'schedule', status: 'on', savedTaskId: 12, live: true },
      { id: 'sch-2', kind: 'schedule', status: 'off', savedTaskId: 13, live: true },
      { id: 'sch-3', kind: 'schedule', status: 'on', savedTaskId: 15, live: false },
      { id: 'mail-1', kind: 'mail', status: 'on', savedTaskId: 14, live: true },
    ])
    const { wrapper } = mountTriggers({
      events: [{ id: 'mail-1', kind: 'mail', mailbox: '4:7', rule: {}, enabled: false }],
      schedules: [
        { id: 'sch-1', name: 'Morning news', enabled: true },
        { id: 'sch-2', name: 'Evening news', enabled: false },
        { id: 'sch-3', name: 'Turned on by its owner', enabled: false },
      ],
    })
    await flushPromises()
    expect(wrapper.find('[data-testid="hint-off-after-publish-sch-1"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="hint-off-after-publish-sch-2"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="hint-off-after-publish-sch-3"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="hint-off-after-publish-mail-1"]').text()).toContain(
      'Until then its task stays on.'
    )

    await wrapper.get('[data-testid="row-schedule-sch-1"] input[type="checkbox"]').setValue(false)
    expect(wrapper.get('[data-testid="hint-off-after-publish-sch-1"]').text()).toBe(
      'This takes effect when you press “Apply changes”. Until then its task stays on.'
    )
  })

  it('shows only the checkbox for a trigger the server answers no row for', async () => {
    answerRows([{ id: 'sch-other', kind: 'schedule', status: 'off', savedTaskId: 12 }])
    const { wrapper } = mountTriggers({
      events: [],
      schedules: [{ id: 'sch-1', name: 'Morning news', enabled: true }],
    })
    await flushPromises()

    const row = wrapper.get('[data-testid="row-schedule-sch-1"]')
    expect(row.find('[data-testid="text-task-status-sch-1"]').exists()).toBe(false)
    expect(row.find('input[type="checkbox"]').exists()).toBe(true)
  })

  it('shows only the checkbox for a trigger that no saved task carries out', async () => {
    answerRows([
      { id: 'wdg-1', kind: 'widget', status: 'off', savedTaskId: null },
      { id: 'sch-1', kind: 'schedule', status: 'off', savedTaskId: null },
    ])
    const { wrapper } = mountTriggers({
      events: [{ id: 'wdg-1', kind: 'widget', widget: '4:main', enabled: true }],
      schedules: [{ id: 'sch-1', name: 'Morning news', enabled: true }],
    })
    await flushPromises()

    expect(wrapper.find('[data-testid="text-task-status-wdg-1"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="text-task-status-sch-1"]').exists()).toBe(false)
  })

  it('asks again once the agent was published', async () => {
    answerRows([])
    const { wrapper, store } = mountTriggers({
      events: [],
      schedules: [{ id: 'sch-1', name: 'Morning news', enabled: true }],
    })
    await flushPromises()
    expect(wrapper.find('[data-testid="text-task-status-sch-1"]').exists()).toBe(false)

    answerRows([{ id: 'sch-1', kind: 'schedule', status: 'on', savedTaskId: 12 }])
    store.current = { ...store.current!, status: 'published', publishedVersionId: 5 }
    await flushPromises()

    expect(wrapper.get('[data-testid="text-task-status-sch-1"]').text()).toBe(
      'Its saved task is on.'
    )
  })

  it('changes a schedule in its own row', async () => {
    const { wrapper, store } = mountTriggers({
      events: [],
      schedules: [
        { id: 'sch-1', cron: '0 7 * * *', tz: 'Europe/Berlin', instruction: 'News', enabled: true },
        {
          id: 'sch-2',
          cron: '0 9 * * *',
          tz: 'Europe/Berlin',
          instruction: 'Mails',
          enabled: true,
        },
      ],
    })
    await wrapper.get('[data-testid="btn-edit-trigger-sch-1"]').trigger('click')
    const row = wrapper.get('[data-testid="row-schedule-sch-1"]')
    await row.get('[data-testid="input-schedule-at"]').setValue('06:15')
    await row.get('[data-testid="btn-save-schedule"]').trigger('click')

    expect(wrapper.find('[data-testid="form-add-schedule"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="row-schedule-sch-1"]').text()).toContain('Every day at 06:15')
    expect(store.current?.draft?.triggers.schedules.map((item) => item.id)).toEqual([
      'sch-1',
      'sch-2',
    ])
    expect(store.dirty).toBe(true)
  })

  it('shows what a mail rule does and changes it', async () => {
    vi.mocked(inboundEmailHandlersApi.list).mockResolvedValue([
      { id: '7', name: 'Invoices' },
    ] as never)
    const { wrapper, store } = mountTriggers({
      events: [
        {
          id: 'mail-1',
          kind: 'mail',
          mailbox: '4:7',
          instruction: 'Note the amount',
          rule: { from: ['@acme.com'], contains: ['invoice'], match: 'all' },
          enabled: false,
        },
      ],
      schedules: [],
    })
    expect(wrapper.get('[data-testid="row-event-mail-1"]').text()).toContain('Note the amount')
    expect(wrapper.get('[data-testid="text-trigger-filter-mail-1"]').text()).toBe(
      'From: @acme.com · Containing: invoice'
    )
    await wrapper.get('[data-testid="btn-edit-trigger-mail-1"]').trigger('click')
    await flushPromises()
    const from = wrapper.get('[data-testid="input-mail-from"]')
    expect((from.element as HTMLInputElement).value).toBe('@acme.com')
    await from.setValue('@acme.com, tax@example.org')
    await wrapper.get('[data-testid="btn-save-mail-event"]').trigger('click')

    expect(store.current?.draft?.triggers.events).toEqual([
      {
        id: 'mail-1',
        kind: 'mail',
        mailbox: '4:7',
        instruction: 'Note the amount',
        rule: { from: ['@acme.com', 'tax@example.org'], contains: ['invoice'], match: 'all' },
        enabled: false,
      },
    ])
  })

  it('opens the mail form with what the description said, and settles it once the mailbox is chosen', async () => {
    vi.mocked(inboundEmailHandlersApi.list).mockResolvedValue([
      { id: '7', name: 'Invoices' },
      { id: '8', name: 'Support' },
    ] as never)
    const { wrapper, store } = mountTriggers()
    const { setDescribed, described, openMailForm } = useAgentBuilder()
    setDescribed({
      success: true,
      agentId: 3,
      openPoints: ['choose_mailbox'],
      mail: { instruction: 'Tell me the amount', from: ['@acme.com'], contains: ['invoice'] },
    })
    openMailForm()
    await flushPromises()
    expect(
      (wrapper.get('[data-testid="input-mail-instruction"]').element as HTMLTextAreaElement).value
    ).toBe('Tell me the amount')
    await wrapper.get('[data-testid="select-mailbox"]').setValue('4:8')
    await wrapper.get('[data-testid="btn-save-mail-event"]').trigger('click')

    expect(store.current?.draft?.triggers.events[0]).toMatchObject({
      kind: 'mail',
      mailbox: '4:8',
      instruction: 'Tell me the amount',
      rule: { from: ['@acme.com'], contains: ['invoice'], match: 'any' },
      enabled: true,
    })
    expect(described.value?.openPoints).toEqual([])
    expect(described.value?.mail).toBeNull()
    setDescribed(null)
  })

  it('asks for the sender until the mail event has the address of one', async () => {
    vi.mocked(inboundEmailHandlersApi.list).mockResolvedValue([
      { id: '7', name: 'Invoices' },
    ] as never)
    const { wrapper } = mountTriggers()
    const { setDescribed, described, openMailForm } = useAgentBuilder()
    setDescribed({
      success: true,
      agentId: 3,
      openPoints: ['connect_mailbox', 'add_sender'],
      mail: { instruction: 'Tell me the amount', from: [], contains: ['invoice'] },
    })
    openMailForm()
    await flushPromises()
    await wrapper.get('[data-testid="select-mailbox"]').setValue('4:7')
    await wrapper.get('[data-testid="btn-save-mail-event"]').trigger('click')
    expect(described.value?.openPoints).toEqual(['add_sender'])

    openMailForm()
    await flushPromises()
    await wrapper.get('[data-testid="select-mailbox"]').setValue('4:7')
    await wrapper.get('[data-testid="input-mail-from"]').setValue('ada@example.org')
    await wrapper.get('[data-testid="btn-save-mail-event"]').trigger('click')
    expect(described.value?.openPoints).toEqual([])
    setDescribed(null)
  })

  it('takes the only mailbox there is', async () => {
    vi.mocked(inboundEmailHandlersApi.list).mockResolvedValue([
      { id: '7', name: 'Invoices' },
    ] as never)
    const { wrapper } = mountTriggers()
    await wrapper.get('[data-testid="btn-add-event-empty"]').trigger('click')
    await wrapper.get('[data-testid="btn-kind-mail"]').trigger('click')
    await flushPromises()

    const mailbox = wrapper.get('[data-testid="select-mailbox"]').element as HTMLSelectElement
    expect(mailbox.value).toBe('4:7')
  })
})
