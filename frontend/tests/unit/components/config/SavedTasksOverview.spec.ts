import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import SavedTasksOverview from '@/components/config/SavedTasksOverview.vue'
import type { SavedTask } from '@/services/api/savedTasksApi'

const {
  mockList,
  mockListShared,
  mockError,
  sharingOn,
  mockAgentsEnabled,
  savedTasksOn,
  mockRoute,
} = vi.hoisted(() => ({
  mockList: vi.fn(),
  mockListShared: vi.fn(),
  mockError: vi.fn(),
  sharingOn: { value: false },
  mockAgentsEnabled: vi.fn(() => false),
  savedTasksOn: { value: true },
  mockRoute: { query: {} as Record<string, string> },
}))

vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRoute: () => mockRoute,
}))

vi.mock('@/services/api/savedTasksApi', () => ({
  savedTasksApi: { list: mockList },
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn(), error: mockError }),
}))

vi.mock('@/composables/useIamFeature', () => ({
  isIamSharingEnabled: () => sharingOn.value,
}))

vi.mock('@/composables/useAgentsFeature', () => ({
  isAgentsEnabled: () => mockAgentsEnabled(),
}))

vi.mock('@/composables/useSavedTasksFeature', () => ({
  isSavedTasksEnabled: () => savedTasksOn.value,
}))

vi.mock('@/services/api/iamApi', () => ({
  iamApi: { listSharedWithMe: mockListShared },
}))

const task: SavedTask = {
  id: 7,
  promptId: 12,
  name: 'Meeting requests',
  enabled: true,
  triggerType: 'manual',
  triggerConfig: null,
  graph: null,
  allowUnattended: false,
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
  instructionPreview: 'Summarize my inbox',
  delivery: 'reply',
  waitingApprovalCount: 0,
}

const TabNavStub = {
  props: ['modelValue', 'tabs'],
  emits: ['update:modelValue'],
  template: `
    <nav data-testid="tab-nav">
      <button
        v-for="tab in tabs"
        :key="tab.id"
        type="button"
        :data-testid="tab.testid"
        :data-badge="tab.badge"
        @click="$emit('update:modelValue', tab.id)"
      >{{ tab.label }}</button>
    </nav>`,
}

const UrlWatchPanelStub = {
  emits: ['unavailable', 'count'],
  template:
    '<div data-testid="url-watch-panel"><button type="button" data-testid="emit-unavailable" @click="$emit(\'unavailable\')" /><button type="button" data-testid="emit-count" @click="$emit(\'count\', 2)" /></div>',
}

const NewTaskDialogStub = {
  name: 'NewTaskDialog',
  props: ['open'],
  emits: ['close', 'created'],
  template: '<div data-testid="new-task-dialog-stub" />',
}

const mountPage = async () => {
  const wrapper = mount(SavedTasksOverview, {
    global: {
      stubs: {
        Icon: true,
        RouterLink: { template: '<a :to="to"><slot /></a>', props: ['to'] },
        TabNav: TabNavStub,
        SavedTaskCard: { template: '<div data-testid="saved-task-card" />', props: ['task'] },
        UrlWatchPanel: UrlWatchPanelStub,
        NewTaskDialog: NewTaskDialogStub,
      },
    },
  })
  await flushPromises()
  return wrapper
}

describe('SavedTasksOverview', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    savedTasksOn.value = true
    sharingOn.value = false
    mockListShared.mockResolvedValue([])
    mockAgentsEnabled.mockReturnValue(false)
    mockRoute.query = {}
  })

  it('rings the task a search result points at', async () => {
    mockRoute.query = { task: '7' }
    mockList.mockResolvedValue([task, { ...task, id: 8, name: 'Other' }])
    const wrapper = await mountPage()
    const highlighted = wrapper.findAll('[data-testid="saved-task-highlighted"]')
    expect(highlighted).toHaveLength(1)
    expect(highlighted[0]!.attributes('data-task-id')).toBe('7')
  })

  it('is absent and does not load when saved tasks are off', async () => {
    savedTasksOn.value = false
    const wrapper = await mountPage()
    expect(wrapper.find('[data-testid="page-saved-tasks"]').exists()).toBe(false)
    expect(mockList).not.toHaveBeenCalled()
  })

  it('shows one sentence and a New task action when nothing is saved', async () => {
    mockList.mockResolvedValue([])
    const wrapper = await mountPage()
    const empty = wrapper.get('[data-testid="saved-tasks-empty"]')
    expect(empty.text()).toContain('No tasks yet')
    await empty.get('[data-testid="btn-new-task-empty"]').trigger('click')
    expect(wrapper.findComponent({ name: 'NewTaskDialog' }).props('open')).toBe(true)
  })

  it('puts a task created in the dialog at the top of the list', async () => {
    mockList.mockResolvedValue([task])
    const wrapper = await mountPage()
    await wrapper.get('[data-testid="btn-new-task"]').trigger('click')
    wrapper.findComponent({ name: 'NewTaskDialog' }).vm.$emit('created', { ...task, id: 99 })
    await flushPromises()
    expect(wrapper.findAll('[data-testid="saved-task-card"]')).toHaveLength(2)
  })

  it('lists each saved task', async () => {
    mockList.mockResolvedValue([task])
    const wrapper = await mountPage()
    expect(wrapper.find('[data-testid="saved-tasks-empty"]').exists()).toBe(false)
    expect(wrapper.findAll('[data-testid="saved-task-card"]')).toHaveLength(1)
  })

  it('keeps the own tasks when only the shared ones cannot be loaded', async () => {
    sharingOn.value = true
    mockList.mockResolvedValue([task])
    mockListShared.mockRejectedValue(new Error('offline'))
    const wrapper = await mountPage()

    expect(wrapper.findAll('[data-testid="saved-task-card"]')).toHaveLength(1)
    expect(wrapper.find('[data-testid="saved-tasks-empty"]').exists()).toBe(false)
    expect(mockError).toHaveBeenCalledTimes(1)
    expect(mockError).toHaveBeenCalledWith('Could not load the tasks shared with you.')
  })

  it('does not say there are no tasks when they could not be loaded', async () => {
    mockList.mockRejectedValue(new Error('offline'))
    const wrapper = await mountPage()

    expect(wrapper.find('[data-testid="saved-tasks-empty"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="saved-tasks-load-failed"]').text()).toBe(
      'Could not load saved tasks.'
    )

    // One new task does not make the list complete.
    wrapper.findComponent({ name: 'NewTaskDialog' }).vm.$emit('created', task)
    await flushPromises()
    expect(wrapper.find('[data-testid="saved-tasks-load-failed"]').exists()).toBe(true)
    expect(wrapper.findAll('[data-task-id]')).toHaveLength(1)
  })

  it('hides Shared with me when sharing is off', async () => {
    mockList.mockResolvedValue([task])
    const wrapper = await mountPage()
    expect(wrapper.find('[data-testid="btn-shared-with-me"]').exists()).toBe(false)
  })

  it('removes a card when the child emits deleted', async () => {
    mockList.mockResolvedValue([task])
    const wrapper = mount(SavedTasksOverview, {
      global: {
        stubs: {
          Icon: true,
          RouterLink: { template: '<a :to="to"><slot /></a>', props: ['to'] },
          TabNav: TabNavStub,
          SavedTaskCard: {
            props: ['task'],
            template:
              '<button type="button" data-testid="emit-deleted" @click="$emit(\'deleted\', task.id)" />',
          },
          UrlWatchPanel: UrlWatchPanelStub,
        },
      },
    })
    await flushPromises()
    await wrapper.get('[data-testid="emit-deleted"]').trigger('click')
    expect(wrapper.find('[data-testid="emit-deleted"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="saved-tasks-empty"]').exists()).toBe(true)
  })

  it('starts on Saved tasks and switches to Watched pages', async () => {
    mockList.mockResolvedValue([task])
    const wrapper = await mountPage()
    const tasksPane = wrapper.get('[data-testid="saved-tasks-pane"]')
    const watchesPane = wrapper.get('[data-testid="watched-pages-pane"]')
    const hidden = (pane: typeof tasksPane) =>
      (pane.attributes('style') ?? '').includes('display: none')
    expect(hidden(tasksPane)).toBe(false)
    expect(hidden(watchesPane)).toBe(true)
    expect(wrapper.get('[data-testid="tab-saved-tasks"]').attributes('data-badge')).toBe('1')

    await wrapper.get('[data-testid="tab-watched-pages"]').trigger('click')
    expect(hidden(tasksPane)).toBe(true)
    expect(hidden(watchesPane)).toBe(false)

    await wrapper.get('[data-testid="emit-count"]').trigger('click')
    expect(wrapper.get('[data-testid="tab-watched-pages"]').attributes('data-badge')).toBe('2')
  })

  it('drops the Watched pages tab when the feature is off on this instance', async () => {
    mockList.mockResolvedValue([task])
    const wrapper = await mountPage()
    await wrapper.get('[data-testid="tab-watched-pages"]').trigger('click')
    await wrapper.get('[data-testid="emit-unavailable"]').trigger('click')
    expect(wrapper.find('[data-testid="tab-nav"]').exists()).toBe(false)
    expect(
      (wrapper.get('[data-testid="saved-tasks-pane"]').attributes('style') ?? '').includes(
        'display: none'
      )
    ).toBe(false)
  })
})
