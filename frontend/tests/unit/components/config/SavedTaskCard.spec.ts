import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import SavedTaskCard from '@/components/config/SavedTaskCard.vue'
import { resetAccountTimezone } from '@/composables/useAccountTimezone'
import type { SavedTask, SavedTaskRun } from '@/services/api/savedTasksApi'
import { browserTimezone } from '@/utils/zonedDay'

const {
  mockUpdate,
  mockRun,
  mockRuns,
  mockResume,
  mockRemove,
  mockCopy,
  mockPush,
  mockConfirm,
  mockSuccess,
  mockNotifyError,
  mockGetProfile,
  mockUpdateProfile,
  mockWorkflowsEnabled,
  mockIamSharing,
  mockAgentsEnabled,
} = vi.hoisted(() => ({
  mockUpdate: vi.fn(),
  mockRun: vi.fn(),
  mockRuns: vi.fn(),
  mockResume: vi.fn(),
  mockRemove: vi.fn(),
  mockCopy: vi.fn(),
  mockPush: vi.fn(),
  mockConfirm: vi.fn(),
  mockSuccess: vi.fn(),
  mockNotifyError: vi.fn(),
  mockGetProfile: vi.fn(),
  mockUpdateProfile: vi.fn(),
  mockWorkflowsEnabled: vi.fn(() => false),
  mockIamSharing: vi.fn(() => false),
  mockAgentsEnabled: vi.fn(() => true),
}))

vi.mock('@/services/api/savedTasksApi', () => ({
  savedTasksApi: {
    update: mockUpdate,
    run: mockRun,
    runs: mockRuns,
    resume: mockResume,
    remove: mockRemove,
    copy: mockCopy,
  },
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: mockSuccess, error: mockNotifyError }),
}))

vi.mock('@/services/api/profileApi', () => ({
  profileApi: {
    getProfile: (...args: unknown[]) => mockGetProfile(...args),
    updateProfile: (...args: unknown[]) => mockUpdateProfile(...args),
  },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    user: { id: 4 },
    isImpersonating: false,
  }),
}))

vi.mock('@/composables/useIamFeature', () => ({
  isIamSharingEnabled: () => mockIamSharing(),
}))

vi.mock('@/composables/useAgentsFeature', () => ({
  isAgentsEnabled: () => mockAgentsEnabled(),
}))

vi.mock('@/composables/useWorkflowsFeature', () => ({
  isWorkflowsBuilderEnabled: () => mockWorkflowsEnabled(),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm: (...args: unknown[]) => mockConfirm(...args) }),
}))

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: mockPush }),
}))

function task(overrides: Partial<SavedTask> = {}): SavedTask {
  return {
    id: 7,
    promptId: 12,
    name: 'Meeting requests',
    enabled: true,
    triggerType: 'manual',
    triggerConfig: null,
    graph: null,
    allowUnattended: false,
    delivery: 'reply',
    chatId: null,
    nextRunAt: null,
    lastRunAt: null,
    consecutiveFailures: 0,
    autoPaused: false,
    stoppedAgent: null,
    agent: null,
    summary: {
      key: 'config.savedTasks.summary.simple',
      params: { when: 'manual' },
    },
    instructionPreview: 'Create a realistic picture of a cat, soft natural light',
    waitingApprovalCount: 0,
    ...overrides,
  }
}

function run(overrides: Partial<SavedTaskRun> = {}): SavedTaskRun {
  return {
    id: 1,
    status: 'completed',
    trigger: 'manual',
    messageId: 99,
    planSnapshot: null,
    error: null,
    started: '2026-08-15T07:00:00+00:00',
    finished: '2026-08-15T07:00:12+00:00',
    created: 20260815070000,
    waitingNode: null,
    ...overrides,
  }
}

const mountCard = (value: SavedTask, extra: { sharedView?: boolean } = {}) =>
  mount(SavedTaskCard, {
    props: { task: value, sharedView: extra.sharedView },
    global: {
      stubs: {
        Icon: true,
        ShareDialog: true,
        SavedTaskStepsEditor: true,
        RouterLink: RouterLinkStub,
      },
    },
  })

describe('SavedTaskCard', () => {
  beforeEach(() => {
    resetAccountTimezone()
    vi.clearAllMocks()
    mockGetProfile.mockResolvedValue({
      success: true,
      profile: { timezone: 'America/New_York' },
    })
    mockUpdateProfile.mockResolvedValue({ success: true })
    mockWorkflowsEnabled.mockReturnValue(false)
    mockIamSharing.mockReturnValue(false)
    mockConfirm.mockResolvedValue(false)
    mockUpdate.mockImplementation(async (_id: number, patch: Record<string, unknown>) =>
      task({ ...patch } as Partial<SavedTask>)
    )
    mockResume.mockResolvedValue(task({ enabled: true, autoPaused: false, consecutiveFailures: 0 }))
  })

  it('shows a waiting-for-approval pill that opens the inbox', () => {
    const wrapper = mountCard(task({ waitingApprovalCount: 2 }))
    const pill = wrapper.get('[data-testid="saved-task-waiting-approval"]')
    expect(pill.text()).toContain('Waiting for approval')
    expect(pill.text()).toContain('2')
  })

  it('says that the waiting steps run only after the approval', () => {
    const wrapper = mountCard(task({ waitingApprovalCount: 1 }))
    expect(wrapper.get('[data-testid="saved-task-waiting-notice"]').text()).toContain(
      'The waiting steps run only after you approve them'
    )
  })

  it('offers where the result goes and saves the choice', async () => {
    const wrapper = mountCard(task())
    expect(wrapper.find('[data-testid="delivery-choice"]').exists()).toBe(true)
    await wrapper.get('[data-testid="btn-delivery-email"]').trigger('click')
    await flushPromises()
    expect(mockUpdate).toHaveBeenCalledWith(7, { delivery: 'email' })
  })

  it('shows email as the chosen target when the server says so', () => {
    const wrapper = mountCard(task({ delivery: 'email' }))
    expect(wrapper.get('[data-testid="btn-delivery-email"]').attributes('aria-checked')).toBe(
      'true'
    )
  })

  it('leaves the target to the steps when a step saves somewhere', () => {
    const wrapper = mountCard(task({ delivery: 'folder' }))
    expect(wrapper.find('[data-testid="delivery-choice"]').exists()).toBe(false)
  })

  it('shows the off state when the task is disabled', () => {
    const wrapper = mountCard(task({ enabled: false }))
    expect(wrapper.get('[data-testid="saved-task-last-run"]').text()).toContain('Not running')
    expect(wrapper.get('[data-testid="saved-task-enabled"]').attributes('checked')).toBeUndefined()
  })

  it('shows never-run copy when the task has no history', () => {
    const wrapper = mountCard(task())
    expect(wrapper.get('[data-testid="saved-task-last-run"]').text()).toContain(
      'Saved — not run yet'
    )
  })

  it('shows the scheduled first-run line with a readable date', () => {
    const wrapper = mountCard(
      task({
        triggerType: 'schedule',
        nextRunAt: '2026-08-17T05:00:00+00:00',
        triggerConfig: { kind: 'weekly', at: '07:00', tz: 'Europe/Berlin', days: [1, 2, 3, 4, 5] },
      })
    )
    const text = wrapper.get('[data-testid="saved-task-last-run"]').text()
    expect(text).toContain('Scheduled')
    // Raw ISO strings are formatted for humans, never shown verbatim.
    expect(text).not.toContain('2026-08-17T05:00:00+00:00')
    expect(text).toContain('2026')
  })

  it.each([
    ['paused', 'Not running: its agent is paused'],
    ['archived', 'Not running: its agent is archived'],
  ] as const)('names no next run while its agent is %s', (stoppedAgent, sentence) => {
    const wrapper = mountCard(
      task({
        triggerType: 'schedule',
        nextRunAt: '2026-08-17T05:00:00+00:00',
        lastRunAt: '2026-08-14T05:00:00+00:00',
        stoppedAgent,
      })
    )
    expect(wrapper.get('[data-testid="saved-task-last-run"]').text()).toBe(sentence)
    // The task itself stays on: it runs again once the agent does.
    expect(
      wrapper.get<HTMLInputElement>('[data-testid="saved-task-enabled"]').element.checked
    ).toBe(true)
  })

  it('says only that a task turned off with its archived agent is not running', () => {
    const wrapper = mountCard(task({ enabled: false, stoppedAgent: 'archived' }))
    expect(wrapper.get('[data-testid="saved-task-last-run"]').text()).toBe('Not running')
  })

  it('shows the start of the instruction so users know what runs', () => {
    const wrapper = mountCard(task())
    expect(wrapper.get('[data-testid="saved-task-preview"]').text()).toContain(
      'Create a realistic picture of a cat'
    )
  })

  it('hides the preview line when the instruction is unavailable', () => {
    const wrapper = mountCard(task({ instructionPreview: null }))
    expect(wrapper.find('[data-testid="saved-task-preview"]').exists()).toBe(false)
  })

  it('renders the summary in one language from part codes', () => {
    const wrapper = mountCard(
      task({
        summary: {
          key: 'config.savedTasks.summary.template',
          params: {
            when: 'daily',
            at: '07:00',
            tz: 'Europe/Berlin',
            reads: 'mailbox',
            saves: 'email',
          },
        },
      })
    )
    const text = wrapper.text()
    expect(text).toContain('Runs every day at 07:00 (Europe/Berlin)')
    expect(text).toContain('the connected mailbox')
    expect(text).toContain('an email to you')
  })

  it('falls back to safe wording for unknown summary codes', () => {
    const wrapper = mountCard(
      task({
        summary: {
          key: 'config.savedTasks.summary.simple',
          params: { when: 'some_future_code' },
        },
      })
    )
    expect(wrapper.text()).toContain('Runs when you start it.')
  })

  it('opens the task chat via Show results so users see the run output', async () => {
    const wrapper = mountCard(task({ chatId: 44 }))
    await wrapper.get('[data-testid="btn-show-results"]').trigger('click')
    expect(mockPush).toHaveBeenCalledWith({ path: '/', query: { chat: '44' } })
  })

  it('hides Show results until the task has a chat', () => {
    const wrapper = mountCard(task({ chatId: null }))
    expect(wrapper.find('[data-testid="btn-show-results"]').exists()).toBe(false)
  })

  it('runs immediately without asking for a message', async () => {
    let resolveRun: (value: { task: SavedTask; run: SavedTaskRun }) => void = () => undefined
    mockRun.mockReturnValue(
      new Promise((resolve) => {
        resolveRun = resolve
      })
    )
    const wrapper = mountCard(task())
    await wrapper.get('[data-testid="btn-run-now"]').trigger('click')
    await flushPromises()
    // One click, one run — the stored instruction is used, no dialog.
    expect(mockRun).toHaveBeenCalledWith(7)
    expect(wrapper.get('[data-testid="saved-task-last-run"]').text()).toContain('Running now')
    resolveRun({
      task: task({ lastRunAt: '2026-08-15T12:00:00+00:00', chatId: 44 }),
      run: run(),
    })
    await flushPromises()
    expect(mockPush).toHaveBeenCalledWith({ path: '/', query: { chat: '44' } })
  })

  it('names the schedule its agent set instead of a blank select', () => {
    const wrapper = mountCard(
      task({
        triggerType: 'schedule',
        triggerConfig: {
          kind: 'cron',
          expression: '0 8 * * 1-5',
          tz: 'Europe/Berlin',
          agentId: 7,
          agentTrigger: 'daily-briefing:morning',
        },
        agent: { id: 7, name: 'Daily briefing', hasTrigger: true },
      })
    )

    expect(wrapper.get('[data-testid="saved-task-fixed-trigger"]').text()).toBe(
      'A schedule of the agent “Daily briefing”: Every weekday at 08:00 (Europe/Berlin).'
    )
    expect(wrapper.find('[data-testid="saved-task-schedule"]').exists()).toBe(false)
    expect(wrapper.findComponent(RouterLinkStub).props('to')).toBe('/ai/agents/7')
  })

  it('shows the cron line of an agent when there are no words for it', () => {
    const wrapper = mountCard(
      task({
        triggerType: 'schedule',
        triggerConfig: { kind: 'cron', expression: '*/15 9 * * *', agentTrigger: 'news:s1' },
        agent: { id: 7, name: 'News', hasTrigger: true },
      })
    )

    expect(wrapper.get('[data-testid="saved-task-fixed-trigger"]').text()).toBe(
      'A schedule of the agent “News”: */15 9 * * * (UTC).'
    )
  })

  // Several tasks of one agent with the same name: the one that is left over says so.
  it('says that its agent no longer uses the task', () => {
    const wrapper = mountCard(
      task({
        enabled: false,
        triggerType: 'schedule',
        triggerConfig: { kind: 'cron', expression: '0 8 * * *', agentTrigger: 'news:s1' },
        agent: { id: 7, name: 'News', hasTrigger: false },
      })
    )

    expect(wrapper.get('[data-testid="saved-task-fixed-trigger"]').text()).toBe(
      'The agent “News” no longer uses this task. If you do not need it either, delete it.'
    )
  })

  it('says that a task runs on until the agent is applied without its schedule', () => {
    const wrapper = mountCard(
      task({
        enabled: true,
        triggerType: 'schedule',
        triggerConfig: { kind: 'cron', expression: '0 8 * * *', agentTrigger: 'news:s1' },
        agent: { id: 7, name: 'News', hasTrigger: false },
      })
    )

    expect(wrapper.get('[data-testid="saved-task-fixed-trigger"]').text()).toBe(
      'The page of the agent “News” no longer lists this task, but it still runs. Turn it off here if you no longer need it.'
    )
  })

  it('names the agent but does not link to it while agents are switched off', () => {
    mockAgentsEnabled.mockReturnValueOnce(false)
    const wrapper = mountCard(
      task({
        triggerType: 'schedule',
        triggerConfig: { kind: 'cron', expression: '0 8 * * *', agentTrigger: 'news:s1' },
        agent: { id: 7, name: 'News', hasTrigger: true },
      })
    )

    expect(wrapper.get('[data-testid="saved-task-fixed-trigger"]').text()).toContain('News')
    expect(wrapper.find('[data-testid="link-saved-task-agent"]').exists()).toBe(false)
  })

  it('names a cron schedule that no agent set', () => {
    const wrapper = mountCard(
      task({ triggerType: 'schedule', triggerConfig: { kind: 'cron', expression: '*/15 * * * *' } })
    )

    expect(wrapper.get('[data-testid="saved-task-fixed-trigger"]').text()).toBe(
      'Custom schedule: */15 * * * * (UTC)'
    )
  })

  // No agent to change it on: the card is the only place to replace it or turn it off.
  it('keeps the select for a cron schedule that no agent set', async () => {
    const wrapper = mountCard(
      task({ triggerType: 'schedule', triggerConfig: { kind: 'cron', expression: '*/15 * * * *' } })
    )
    const select = wrapper.get('[data-testid="saved-task-schedule"]')

    expect((select.element as HTMLSelectElement).value).toBe('cron')
    expect(select.get('option[value="cron"]').text()).toBe('Custom schedule')
    expect(select.get('option[value="cron"]').attributes('disabled')).toBeDefined()

    await select.setValue('off')
    await flushPromises()

    expect(mockUpdate).toHaveBeenCalledWith(7, { triggerType: 'manual', triggerConfig: null })
  })

  // The scheduler takes the schedule from `cron` when `expression` is missing.
  it('names a cron schedule that is stored in the cron field', () => {
    const wrapper = mountCard(
      task({ triggerType: 'schedule', triggerConfig: { kind: 'cron', cron: '0 8 * * 1-5' } })
    )

    expect(wrapper.get('[data-testid="saved-task-fixed-trigger"]').text()).toBe(
      'Custom schedule: 0 8 * * 1-5 (UTC)'
    )
  })

  it('says that a watched file or folder starts the task', () => {
    const wrapper = mountCard(
      task({
        triggerType: 'file_event',
        triggerConfig: { watch_id: 3 },
        summary: { key: 'config.savedTasks.summary.simple', params: { when: 'fileEvent' } },
      })
    )

    expect(wrapper.get('[data-testid="saved-task-fixed-trigger"]').text()).toContain(
      'A watched file or folder in your cloud starts this task.'
    )
    expect(wrapper.find('[data-testid="saved-task-schedule"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('Runs when a watched file or folder in your cloud changes.')
  })

  // The select read "No schedule" here, and any choice in it replaced the rule.
  it('says that a mail rule of the agent starts the task, and offers no schedule for it', () => {
    const wrapper = mountCard(
      task({
        triggerType: 'inbound_email',
        triggerConfig: { accountId: 1, agentId: 7, agentTrigger: 'offers:inbox' },
        agent: { id: 7, name: 'Offers', hasTrigger: true },
        summary: { key: 'config.savedTasks.summary.simple', params: { when: 'inboundEmail' } },
      })
    )

    expect(wrapper.get('[data-testid="saved-task-fixed-trigger"]').text()).toBe(
      'A mail rule of the agent “Offers” starts this task.'
    )
    expect(wrapper.find('[data-testid="saved-task-schedule"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('Runs when new mail arrives.')
  })

  // A copied mail task may have no mailbox: its new owner can only give it another trigger here.
  it('names mail in the select of a mail task that no agent set, and can replace it', async () => {
    const wrapper = mountCard(
      task({
        triggerType: 'inbound_email',
        triggerConfig: null,
        summary: { key: 'config.savedTasks.summary.simple', params: { when: 'inboundEmail' } },
      })
    )
    const select = wrapper.get('[data-testid="saved-task-schedule"]')

    expect((select.element as HTMLSelectElement).value).toBe('inbound_email')
    expect(select.get('option[value="inbound_email"]').text()).toBe('New mail')
    expect(select.get('option[value="inbound_email"]').attributes('disabled')).toBeDefined()
    expect(wrapper.find('[data-testid="saved-task-fixed-trigger"]').exists()).toBe(false)

    await select.setValue('off')
    await flushPromises()

    expect(mockUpdate).toHaveBeenCalledWith(7, { triggerType: 'manual', triggerConfig: null })
  })

  it('keeps the select for a schedule it can offer', () => {
    const wrapper = mountCard(
      task({ triggerType: 'schedule', triggerConfig: { kind: 'daily', at: '08:00', tz: 'UTC' } })
    )

    expect(wrapper.find('[data-testid="saved-task-fixed-trigger"]').exists()).toBe(false)
    expect(
      (wrapper.get('[data-testid="saved-task-schedule"]').element as HTMLSelectElement).value
    ).toBe('daily')
  })

  // A watched Notion page starts its run with the same trigger as a watched folder.
  it('names the watched file, folder or page as what started a run', async () => {
    mockRuns.mockResolvedValue({ runs: [run({ trigger: 'file_event' })], retention: '' })
    const wrapper = mountCard(task())

    await wrapper.get('[data-testid="btn-view-runs"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="saved-task-runs"]').text()).toContain(
      'change in a watched file, folder or page'
    )
    expect(wrapper.get('[data-testid="saved-task-runs"]').text()).not.toContain('file_event')
  })

  it('says why the server refused to turn a task on', async () => {
    const reason = 'This schedule would send or save files on its own.'
    mockUpdate.mockRejectedValueOnce(Object.assign(new Error(reason), { status: 400 }))
    const wrapper = mountCard(task({ enabled: false }))

    await wrapper.get('[data-testid="saved-task-enabled"]').trigger('change')
    await flushPromises()

    expect(mockUpdate).toHaveBeenCalledWith(7, { enabled: true })
    expect(mockNotifyError).toHaveBeenCalledWith(reason)
  })

  // The server answers a refused start in the person's language (#4136).
  it('says why the server refused to start a run', async () => {
    const reason = 'Der Agent dieser Aufgabe ist pausiert.'
    mockRun.mockRejectedValueOnce(Object.assign(new Error(reason), { status: 403 }))
    const wrapper = mountCard(task())

    await wrapper.get('[data-testid="btn-run-now"]').trigger('click')
    await flushPromises()

    expect(mockNotifyError).toHaveBeenCalledWith(reason)
  })

  it('keeps the plain message when a run fails for a server error', async () => {
    mockRun.mockRejectedValueOnce(Object.assign(new Error('SQLSTATE[HY000]'), { status: 500 }))
    const wrapper = mountCard(task())

    await wrapper.get('[data-testid="btn-run-now"]').trigger('click')
    await flushPromises()

    expect(mockNotifyError).toHaveBeenCalledWith('The run could not finish.')
  })

  // A 404 says "Not found" in English whatever the account's language: with
  // Saved Tasks off, or for a task that is gone.
  it('keeps the plain message when the task or the feature is not there', async () => {
    mockRun.mockRejectedValueOnce(Object.assign(new Error('Not found'), { status: 404 }))
    const wrapper = mountCard(task())

    await wrapper.get('[data-testid="btn-run-now"]').trigger('click')
    await flushPromises()

    expect(mockNotifyError).toHaveBeenCalledWith('The run could not finish.')
  })

  it('keeps the plain message when the switch fails for a server error', async () => {
    mockUpdate.mockRejectedValueOnce(Object.assign(new Error('SQLSTATE[HY000]'), { status: 500 }))
    const wrapper = mountCard(task())

    await wrapper.get('[data-testid="saved-task-enabled"]').trigger('change')
    await flushPromises()

    expect(mockNotifyError).toHaveBeenCalledWith('Could not update this saved task.')
  })

  it('says why a paused task could not be resumed', async () => {
    const reason = 'This schedule would send or save files on its own.'
    mockResume.mockRejectedValueOnce(Object.assign(new Error(reason), { status: 400 }))
    const wrapper = mountCard(task({ enabled: false, autoPaused: true, consecutiveFailures: 3 }))

    await wrapper.get('[data-testid="saved-task-auto-pause"] button').trigger('click')
    await flushPromises()

    expect(mockNotifyError).toHaveBeenCalledWith(reason)
  })

  it('shows the auto-pause notice and resume control', async () => {
    const wrapper = mountCard(task({ enabled: false, autoPaused: true, consecutiveFailures: 3 }))
    expect(wrapper.get('[data-testid="saved-task-auto-pause"]').text()).toContain(
      'Paused automatically'
    )
    await wrapper.get('[data-testid="saved-task-auto-pause"] button').trigger('click')
    expect(mockResume).toHaveBeenCalledWith(7)
  })

  it('lists failed runs with the plain-language reason', async () => {
    mockRuns.mockResolvedValue({
      runs: [
        run({ status: 'failed', error: 'Your usage limit was reached, so this run was skipped.' }),
      ],
      retention: 'Last 50 runs or 90 days, whichever keeps more history.',
    })
    const wrapper = mountCard(task({ lastRunAt: '2026-08-15T12:00:00+00:00' }))
    await wrapper.get('[data-testid="btn-view-runs"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="saved-task-runs"]').text()).toContain(
      'Your usage limit was reached, so this run was skipped.'
    )
  })

  it('names every file a run read from a folder and every file it left out', async () => {
    mockRuns.mockResolvedValue({
      runs: [
        run({
          planSnapshot: {
            cards: [
              {
                capability: 'folder_fetch',
                folder_read: {
                  outcome: 'partial',
                  label: 'Nextcloud',
                  folder: 'Invoices',
                  read: 4,
                  total: 5,
                  files: ['a.pdf', 'b.pdf', 'c.pdf', 'd.pdf'],
                  skipped: [{ name: 'scan.tiff', reason: 'too_large' }],
                },
              },
            ],
          },
        }),
      ],
      retention: '',
    })
    const wrapper = mountCard(task({ lastRunAt: '2026-08-15T12:00:00+00:00' }))
    await wrapper.get('[data-testid="btn-view-runs"]').trigger('click')
    await flushPromises()

    const runs = wrapper.get('[data-testid="saved-task-runs"]')
    expect(runs.text()).toContain('Read 4 files from Nextcloud › Invoices')
    expect(runs.findAll('[data-testid="folder-read-files"] li')).toHaveLength(4)
    expect(runs.text()).toContain('scan.tiff — larger than 100 MB')
  })

  it('localizes run status and trigger instead of raw enum codes', async () => {
    mockRuns.mockResolvedValue({
      runs: [run({ status: 'completed', trigger: 'schedule' })],
      retention: 'ignored backend prose',
    })
    const wrapper = mountCard(task({ lastRunAt: '2026-08-15T12:00:00+00:00' }))
    await wrapper.get('[data-testid="btn-view-runs"]').trigger('click')
    await flushPromises()
    const text = wrapper.get('[data-testid="saved-task-runs"]').text()
    expect(text).toContain('Completed')
    expect(text).toContain('scheduled run')
    // The English retention prose from the backend is never shown raw.
    expect(text).not.toContain('ignored backend prose')
    expect(text).toContain('Older runs are removed automatically.')
  })

  it('hides Share and run-as-copy when sharing is off', () => {
    const wrapper = mountCard(task())
    expect(wrapper.find('[data-testid="btn-share-saved-task"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="btn-run-copy"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="btn-run-now"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="btn-delete-saved-task"]').exists()).toBe(true)
  })

  it('deletes after confirm and emits deleted', async () => {
    mockConfirm.mockResolvedValue(true)
    mockRemove.mockResolvedValue(undefined)
    const wrapper = mountCard(task())
    await wrapper.get('[data-testid="btn-delete-saved-task"]').trigger('click')
    await flushPromises()

    expect(mockConfirm).toHaveBeenCalledWith(
      expect.objectContaining({
        title: 'Delete',
        confirmText: 'Delete',
        danger: true,
      })
    )
    expect(mockRemove).toHaveBeenCalledWith(7)
    expect(wrapper.emitted('deleted')).toEqual([[7]])
  })

  it('hides Steps entirely when the builder flag is off (no empty teaser)', () => {
    const wrapper = mountCard(task())
    expect(wrapper.find('[data-testid="btn-saved-task-steps"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="btn-advanced-steps"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('config.savedTasks.advancedSteps')
    expect(wrapper.find('[data-testid="saved-task-webhook"]').exists()).toBe(false)
  })

  it('shows Steps when the builder flag is on', () => {
    mockWorkflowsEnabled.mockReturnValue(true)
    const wrapper = mountCard(task())
    expect(wrapper.find('[data-testid="btn-saved-task-steps"]').exists()).toBe(true)
  })

  it('labels the shared action Use template when the builder is on', () => {
    mockWorkflowsEnabled.mockReturnValue(true)
    const wrapper = mountCard(task(), { sharedView: true })
    expect(wrapper.get('[data-testid="btn-run-copy"]').text()).toContain('Use template')
  })

  it('uses template wording for a shared copy when the builder is off', async () => {
    mockWorkflowsEnabled.mockReturnValue(false)
    mockConfirm.mockResolvedValue(true)
    mockCopy.mockResolvedValue({ task: task({ id: 99, enabled: false }), checklist: [] })
    const wrapper = mountCard(task(), { sharedView: true })
    expect(wrapper.get('[data-testid="btn-run-copy"]').text()).toContain('Use template')
    await wrapper.get('[data-testid="btn-run-copy"]').trigger('click')
    await flushPromises()
    expect(mockConfirm).toHaveBeenCalledWith(
      expect.objectContaining({
        title: 'Use template',
      })
    )
    expect(mockSuccess).toHaveBeenCalledWith('Copy created. It is off until you turn it on.')
  })

  it('labels Share as Save as template when the builder is on', () => {
    mockWorkflowsEnabled.mockReturnValue(true)
    mockIamSharing.mockReturnValue(true)
    const wrapper = mountCard(task())
    expect(wrapper.get('[data-testid="btn-share-saved-task"]').text()).toContain('Save as template')
  })

  it('creates a paused copy and says what still needs connecting', async () => {
    mockWorkflowsEnabled.mockReturnValue(true)
    mockConfirm.mockResolvedValue(true)
    mockCopy.mockResolvedValue({
      task: task({ id: 99, enabled: false }),
      checklist: [{ code: 'needsAssistant', itemKey: 'sales', detail: 'sales' }],
    })
    const wrapper = mountCard(task(), { sharedView: true })
    await wrapper.get('[data-testid="btn-run-copy"]').trigger('click')
    await flushPromises()
    expect(mockCopy).toHaveBeenCalledWith(7)
    expect(wrapper.emitted('copied')).toEqual([
      [expect.objectContaining({ id: 99, enabled: false })],
    ])
    expect(mockSuccess).toHaveBeenCalledWith('Copy created and left off. Still needed: sales.')
  })

  it('confirms a ready template copy stays off', async () => {
    mockWorkflowsEnabled.mockReturnValue(true)
    mockConfirm.mockResolvedValue(true)
    mockCopy.mockResolvedValue({ task: task({ id: 99, enabled: false }), checklist: [] })
    const wrapper = mountCard(task(), { sharedView: true })
    await wrapper.get('[data-testid="btn-run-copy"]').trigger('click')
    await flushPromises()
    expect(mockSuccess).toHaveBeenCalledWith('Copy created. It is off until you turn it on.')
  })

  it('shows the webhook address and reveals a fresh shared secret exactly once', async () => {
    mockWorkflowsEnabled.mockReturnValue(true)
    const webhookTask = task({
      triggerType: 'webhook',
      triggerConfig: { token: 'tok-123', hmacConfigured: false },
    })
    mockUpdate.mockResolvedValueOnce({
      ...webhookTask,
      triggerConfig: { token: 'tok-123', hmacConfigured: true },
      webhookSecret: 'shh-once',
    })
    const wrapper = mountCard(webhookTask)

    const url = wrapper.get('[data-testid="saved-task-webhook-url"]').element as HTMLInputElement
    expect(url.value).toContain('/api/v1/webhooks/saved-tasks/tok-123')
    expect(wrapper.find('[data-testid="saved-task-webhook-secret"]').exists()).toBe(false)

    await wrapper.get('[data-testid="saved-task-webhook-hmac"]').trigger('change')
    await flushPromises()

    expect(mockUpdate).toHaveBeenCalledWith(7, { triggerType: 'webhook', hmacEnabled: true })
    const secret = wrapper.get('[data-testid="saved-task-webhook-secret-value"]')
      .element as HTMLInputElement
    expect(secret.value).toBe('shh-once')
    const emitted = wrapper.emitted('updated')?.[0]?.[0] as SavedTask
    expect(emitted.webhookSecret).toBeUndefined()
    expect(emitted.triggerConfig).toEqual({ token: 'tok-123', hmacConfigured: true })
  })

  it('saves a time of day in the profile time zone', async () => {
    const wrapper = mountCard(task())
    await flushPromises()
    await wrapper.get('[data-testid="saved-task-schedule"]').setValue('daily')
    await flushPromises()

    expect(mockUpdate).toHaveBeenCalledWith(
      7,
      expect.objectContaining({
        triggerType: 'schedule',
        triggerConfig: expect.objectContaining({
          kind: 'daily',
          at: '07:00',
          tz: 'America/New_York',
        }),
      })
    )
  })

  it('saves an hourly interval without storing a time zone', async () => {
    mockGetProfile.mockResolvedValue({ success: true, profile: { timezone: '' } })
    const wrapper = mountCard(task())
    await flushPromises()
    await wrapper.get('[data-testid="saved-task-schedule"]').setValue('interval')
    await flushPromises()

    expect(mockNotifyError).not.toHaveBeenCalled()
    expect(mockUpdate).toHaveBeenCalledWith(
      7,
      expect.objectContaining({
        triggerType: 'schedule',
        triggerConfig: { kind: 'interval', every_minutes: 60 },
      })
    )
  })

  it('saves a missing profile time zone from this device and uses it', async () => {
    mockGetProfile.mockResolvedValue({ success: true, profile: { timezone: '' } })
    const wrapper = mountCard(task())
    await flushPromises()
    await wrapper.get('[data-testid="saved-task-schedule"]').setValue('daily')
    await flushPromises()

    const device = browserTimezone()
    expect(mockUpdateProfile).toHaveBeenCalledWith({ timezone: device })
    expect(mockNotifyError).not.toHaveBeenCalled()
    expect(mockUpdate).toHaveBeenCalledWith(
      7,
      expect.objectContaining({
        triggerType: 'schedule',
        triggerConfig: expect.objectContaining({ kind: 'daily', tz: device }),
      })
    )
  })

  it('says before it deletes the task of an agent what that means for the agent', async () => {
    const agent = { id: 7, name: 'News', hasTrigger: true }
    const asked = async (value: SavedTask) => {
      mockConfirm.mockClear()
      await mountCard(value).get('[data-testid="btn-delete-saved-task"]').trigger('click')
      return mockConfirm.mock.calls[0][0].message as string
    }

    expect(await asked(task({ agent }))).toContain(
      'The agent “News” then stops doing this by itself.'
    )
    expect(await asked(task({ agent: { ...agent, hasTrigger: false } }))).not.toContain('News')
    expect(await asked(task())).not.toContain('agent')
  })

  it('does not delete when the confirm is cancelled', async () => {
    const wrapper = mountCard(task())
    await wrapper.get('[data-testid="btn-delete-saved-task"]').trigger('click')
    await flushPromises()

    expect(mockRemove).not.toHaveBeenCalled()
    expect(wrapper.emitted('deleted')).toBeUndefined()
  })
})
