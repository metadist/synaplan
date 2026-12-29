import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { ref } from 'vue'
import TaskPromptsConfiguration from '@/components/config/TaskPromptsConfiguration.vue'

const getPrompts = vi.hoisted(() => vi.fn())
vi.mock('@/services/api/promptsApi', () => ({
  promptsApi: {
    getPrompts,
    getAvailableFiles: vi.fn().mockResolvedValue([]),
    getPromptFiles: vi.fn().mockResolvedValue([]),
  },
}))
vi.mock('@/services/api/configApi', () => ({
  configApi: { getModels: vi.fn().mockResolvedValue({ success: true, models: {} }) },
}))
const listTasks = vi.hoisted(() => vi.fn())
vi.mock('@/services/api/savedTasksApi', () => ({ savedTasksApi: { list: listTasks } }))
vi.mock('@/services/api/iamApi', () => ({
  iamApi: { listSharedWithMe: vi.fn().mockResolvedValue([]) },
}))
vi.mock('@/composables/useSavedTasksFeature', () => ({ isSavedTasksEnabled: () => true }))
vi.mock('@/composables/useIamFeature', () => ({ isIamSharingEnabled: () => false }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ isAdmin: false, user: { id: 1 } }),
}))
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn(), error: vi.fn() }),
}))
vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm: vi.fn(), prompt: vi.fn() }),
}))
vi.mock('@/composables/useUnsavedChanges', () => ({
  useUnsavedChanges: () => ({
    hasUnsavedChanges: ref(false),
    saveChanges: vi.fn(),
    discardChanges: vi.fn(),
    setupNavigationGuard: () => () => {},
  }),
}))

function deferred<T>() {
  let resolve: (value: T) => void = () => {}
  let reject: (reason?: unknown) => void = () => {}
  const promise = new Promise<T>((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}

const stubs = {
  Icon: true,
  PageHeader: { template: '<div><slot name="actions" /><slot /></div>' },
  ModelSelectDropdown: true,
  UnsavedChangesBar: true,
  SavedTaskCard: true,
  ShareDialog: true,
  SharedResourceBanner: true,
}

describe('TaskPromptsConfiguration', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    listTasks.mockResolvedValue([])
  })

  it('shows a loading state instead of an empty search while topics are in flight', async () => {
    const pending = deferred<unknown[]>()
    getPrompts.mockReturnValue(pending.promise)
    const wrapper = mount(TaskPromptsConfiguration, { global: { stubs } })
    await flushPromises()

    expect(wrapper.find('[data-testid="task-prompts-loading"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="text-no-prompts-match"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="stat-total"]').text()).not.toContain('0')

    pending.resolve([])
    await flushPromises()

    expect(wrapper.find('[data-testid="task-prompts-loading"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="text-no-prompts"]').text()).toContain('No topics yet.')
    expect(wrapper.find('[data-testid="btn-no-prompts-create"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="text-no-prompts-match"]').exists()).toBe(false)
  })

  it('says nothing matches only when a search or filter is active', async () => {
    getPrompts.mockResolvedValue([
      {
        id: 1,
        topic: 'general',
        name: 'General',
        prompt: 'Hello',
        language: 'en',
        metadata: {},
      },
    ])
    const wrapper = mount(TaskPromptsConfiguration, { global: { stubs } })
    await flushPromises()

    await wrapper.get('[data-testid="input-prompt-search"]').setValue('zzzz-not-a-topic')

    expect(wrapper.get('[data-testid="text-no-prompts-match"]').text()).toContain(
      'No topics match your search.'
    )
    expect(wrapper.find('[data-testid="text-no-prompts"]').exists()).toBe(false)
  })

  it('shows the error state when the topic list fails', async () => {
    getPrompts.mockRejectedValue(new Error('HTTP 500'))
    const wrapper = mount(TaskPromptsConfiguration, { global: { stubs } })
    await flushPromises()

    expect(wrapper.get('[data-testid="task-prompts-load-error"]').text()).toContain(
      'Topics could not be loaded.'
    )
    expect(wrapper.find('[data-testid="text-no-prompts"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="text-no-prompts-match"]').exists()).toBe(false)
  })

  describe('when the task of the open topic is deleted', () => {
    const topic = (id: number, name: string) => ({
      id,
      topic: name,
      name,
      prompt: `Text of ${name}`,
      language: 'en',
      metadata: {},
    })

    /** Opens the first topic and deletes its task there; the server then lists `left`. */
    async function deleteItsTask(left: unknown[]) {
      const [scheduled, own] = [topic(5, 'saved-1766990000001'), topic(6, 'recipes')]
      getPrompts.mockResolvedValueOnce([scheduled, own]).mockResolvedValue(left)
      listTasks.mockResolvedValue([{ id: 9, promptId: 5, name: 'Weekly weather' }])
      const wrapper = mount(TaskPromptsConfiguration, { global: { stubs } })
      await flushPromises()
      await wrapper.get('[data-testid="card-prompt-saved-1766990000001"]').trigger('click')
      await flushPromises()
      expect(wrapper.find('[data-testid="section-prompt-header"]').exists()).toBe(true)

      wrapper.getComponent({ name: 'SavedTaskCard' }).vm.$emit('deleted', 9)
      await flushPromises()
      return wrapper
    }

    it('closes the topic that was only made for it', async () => {
      const wrapper = await deleteItsTask([topic(6, 'recipes')])

      expect(wrapper.find('[data-testid="section-prompt-header"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="card-prompt-saved-1766990000001"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="card-prompt-recipes"]').exists()).toBe(true)
    })

    it('leaves a topic open that is still there', async () => {
      const wrapper = await deleteItsTask([topic(5, 'saved-1766990000001'), topic(6, 'recipes')])

      expect(wrapper.find('[data-testid="section-prompt-header"]').exists()).toBe(true)
      expect(wrapper.findComponent({ name: 'SavedTaskCard' }).exists()).toBe(false)
    })
  })
})
