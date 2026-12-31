import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import SavedTaskStepsEditor from '@/components/config/workflows/SavedTaskStepsEditor.vue'
import { ApiError } from '@/services/api/httpClient'
import type { SavedTask } from '@/services/api/savedTasksApi'

const { mockUpdate, mockListTools, mockConfirm, mockNotionStatus } = vi.hoisted(() => ({
  mockUpdate: vi.fn(),
  mockListTools: vi.fn(),
  mockConfirm: vi.fn(),
  mockNotionStatus: vi.fn(),
}))

vi.mock('@/services/api/savedTasksApi', () => ({
  savedTasksApi: { update: mockUpdate },
}))

vi.mock('@/services/api/toolsApi', () => ({
  toolsApi: { list: mockListTools },
}))

vi.mock('@/services/api/notionAppApi', () => ({
  notionAppApi: { status: mockNotionStatus },
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn(), error: vi.fn() }),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm: (...args: unknown[]) => mockConfirm(...args) }),
}))

function task(graph: SavedTask['graph'] = null): SavedTask {
  return {
    id: 7,
    promptId: 12,
    name: 'Meeting requests',
    enabled: true,
    triggerType: 'manual',
    triggerConfig: null,
    graph,
    allowUnattended: false,
    chatId: null,
    nextRunAt: null,
    lastRunAt: null,
    consecutiveFailures: 0,
    autoPaused: false,
    stoppedAgent: null,
    agent: null,
    summary: { key: 'config.savedTasks.summary.simple', params: { when: 'manual' } },
    instructionPreview: null,
    delivery: 'reply',
    waitingApprovalCount: 0,
  }
}

describe('SavedTaskStepsEditor', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockListTools.mockResolvedValue([])
    mockUpdate.mockResolvedValue(task())
    mockConfirm.mockResolvedValue(true)
    mockNotionStatus.mockResolvedValue({ status: 'connected', save_step: 'ready' })
  })

  it('adds a step and saves a linear graph', async () => {
    const wrapper = mount(SavedTaskStepsEditor, {
      props: { open: true, task: task() },
      attachTo: document.body,
    })
    await flushPromises()
    const root = document.body
    const add = root.querySelector('[data-testid="btn-add-step"]')
    expect(add).toBeTruthy()
    await (add as HTMLButtonElement).click()
    await flushPromises()
    expect(root.querySelector('[data-testid="step-row-0"]')?.textContent).toContain('Step 1')
    const save = root.querySelector('[data-testid="btn-save-steps"]') as HTMLButtonElement
    save.click()
    await flushPromises()
    expect(mockUpdate).toHaveBeenCalledWith(
      7,
      expect.objectContaining({
        graph: expect.objectContaining({
          version: 1,
          trigger: { type: 'manual' },
          nodes: [
            expect.objectContaining({
              id: 'step_1',
              capability: 'chat',
              depends_on: [],
            }),
          ],
        }),
      })
    )
    wrapper.unmount()
  })

  it('offers only tools a step can run', async () => {
    mockListTools.mockResolvedValue([
      { name: 'crm_lookup', title: 'CRM', description: '', sideEffect: 'read', source: 'custom' },
      { name: 'mcp:1:issues', title: 'Issues', description: '', sideEffect: 'read', source: 'mcp' },
      {
        name: 'knowledge_search',
        title: 'Find',
        description: '',
        sideEffect: 'read',
        source: 'builtin',
      },
    ])
    const wrapper = mount(SavedTaskStepsEditor, {
      props: { open: true, task: task() },
      attachTo: document.body,
    })
    await flushPromises()
    const root = document.body
    expect(root.querySelector('[data-testid="btn-step-kind-tool:crm_lookup"]')).toBeTruthy()
    expect(root.querySelector('[data-testid="btn-step-kind-tool:mcp:1:issues"]')).toBeTruthy()
    expect(root.querySelector('[data-testid="btn-step-kind-tool:knowledge_search"]')).toBeNull()
    wrapper.unmount()
  })

  describe('while the tools cannot be loaded', () => {
    const FAILED = '[data-testid="steps-tools-failed"]'
    const CRM = '[data-testid="btn-step-kind-tool:crm_lookup"]'

    it('says so, and shows them once a second try works', async () => {
      mockListTools.mockRejectedValueOnce(new Error('offline'))
      const wrapper = mount(SavedTaskStepsEditor, {
        props: { open: true, task: task() },
        attachTo: document.body,
      })
      await flushPromises()
      expect(document.body.querySelector(FAILED)?.textContent).toContain('could not be loaded')
      expect(document.body.querySelector(CRM)).toBeNull()

      mockListTools.mockResolvedValue([
        { name: 'crm_lookup', title: 'CRM', description: '', sideEffect: 'read', source: 'custom' },
      ])
      document.body
        .querySelector<HTMLButtonElement>('[data-testid="btn-steps-tools-retry"]')
        ?.click()
      await flushPromises()

      expect(document.body.querySelector(FAILED)).toBeNull()
      expect(document.body.querySelector(CRM)).toBeTruthy()
      wrapper.unmount()
    })

    it('goes by the newest answer when an earlier opening answers later', async () => {
      const tool = {
        name: 'crm_lookup',
        title: 'CRM',
        description: '',
        sideEffect: 'read',
        source: 'custom',
      }
      let failFirst: (reason: Error) => void = () => {}
      mockListTools.mockReturnValueOnce(new Promise((_, reject) => (failFirst = reject)))
      mockListTools.mockResolvedValueOnce([tool])
      const wrapper = mount(SavedTaskStepsEditor, {
        props: { open: true, task: task() },
        attachTo: document.body,
      })
      await wrapper.setProps({ open: false })
      await wrapper.setProps({ open: true })
      await flushPromises()
      failFirst(new Error('offline'))
      await flushPromises()

      expect(document.body.querySelector(FAILED)).toBeNull()
      expect(document.body.querySelector(CRM)).toBeTruthy()
      wrapper.unmount()
    })

    it.each([
      ['there are none', () => mockListTools.mockResolvedValue([])],
      [
        'they are turned off',
        () => mockListTools.mockRejectedValue(new ApiError(404, 'Not found')),
      ],
    ])('stays quiet when %s', async (_case, answer) => {
      answer()
      const wrapper = mount(SavedTaskStepsEditor, {
        props: { open: true, task: task() },
        attachTo: document.body,
      })
      await flushPromises()
      expect(document.body.querySelector(FAILED)).toBeNull()
      wrapper.unmount()
    })
  })

  describe('Save to Notion', () => {
    const KIND = '[data-testid="btn-step-kind-save_to_notion"]'
    const REASON = '[data-testid="text-step-notion-blocked"]'
    const withNotionStep = () =>
      task({
        version: 1,
        trigger: { type: 'manual' },
        nodes: [
          { id: 'step_1', capability: 'chat', depends_on: [], params: {} },
          {
            id: 'step_2',
            capability: 'save_to_notion',
            depends_on: ['step_1'],
            params: { page: 'https://www.notion.so/39797ad60eb3806db59eef7653838664', title: '' },
          },
        ],
      } as unknown as SavedTask['graph'])

    const openEditor = async (saved: SavedTask) => {
      const wrapper = mount(SavedTaskStepsEditor, {
        props: { open: true, task: saved },
        attachTo: document.body,
      })
      await flushPromises()
      return wrapper
    }

    it('is offered, without a warning, while a run could save', async () => {
      const wrapper = await openEditor(withNotionStep())
      expect(document.body.querySelector(KIND)).toBeTruthy()
      expect(document.body.querySelector(REASON)).toBeNull()
      wrapper.unmount()
    })

    it.each([
      ['act_off', 'acting through connected tools is turned off for this account'],
      ['not_connected', 'there is no active Notion connection'],
    ])('is not offered while %s, and a step in the task says why', async (state, reason) => {
      mockNotionStatus.mockResolvedValue({ status: 'connected', save_step: state })
      const wrapper = await openEditor(withNotionStep())
      const body = document.body

      expect(body.querySelector(KIND)).toBeNull()
      expect(body.querySelector(`[data-testid="step-row-1"] ${REASON}`)?.textContent).toContain(
        reason
      )
      expect(body.querySelector(`[data-testid="step-row-0"] ${REASON}`)).toBeNull()

      body.querySelector<HTMLButtonElement>('[data-testid="btn-save-steps"]')?.click()
      await flushPromises()
      expect(mockUpdate.mock.calls[0][1].graph.nodes[1].capability).toBe('save_to_notion')
      wrapper.unmount()
    })

    it('says that Notion is turned off when its app answers 404', async () => {
      mockNotionStatus.mockRejectedValue(new ApiError(404, 'Notion is turned off'))
      const wrapper = await openEditor(withNotionStep())
      expect(document.body.querySelector(KIND)).toBeNull()
      expect(document.body.querySelector(REASON)?.textContent).toContain(
        'Notion is turned off for this account'
      )
      wrapper.unmount()
    })

    it('claims no reason when the state cannot be read', async () => {
      mockNotionStatus.mockRejectedValue(new Error('offline'))
      const wrapper = await openEditor(withNotionStep())
      expect(document.body.querySelector(KIND)).toBeNull()
      expect(document.body.querySelector(REASON)).toBeNull()
      wrapper.unmount()
    })

    it('does not add a step that was picked before, until the state is read again', async () => {
      const wrapper = await openEditor(task())
      document.body.querySelector<HTMLButtonElement>(KIND)?.click()
      await wrapper.setProps({ open: false })
      mockNotionStatus.mockReturnValue(new Promise(() => {}))
      await wrapper.setProps({ open: true })
      await flushPromises()

      expect(document.body.querySelector(KIND)).toBeNull()
      document.body.querySelector<HTMLButtonElement>('[data-testid="btn-add-step"]')?.click()
      await flushPromises()
      expect(document.body.querySelector('[data-testid="input-step-notion-page"]')).toBeNull()
      expect(document.body.querySelector('[data-testid="step-row-0"]')).toBeTruthy()
      wrapper.unmount()
    })
  })
})
