import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, ref } from 'vue'
import ProjectWorkspace from '@/components/projects/ProjectWorkspace.vue'
import { projectBoardApi } from '@/services/api/projectBoardApi'
import { boardItem, englishI18n } from './fixtures'

let query: Record<string, unknown> = {}

vi.mock('vue-router', () => ({
  useRoute: () => ({ query }),
  useRouter: () => ({ replace: vi.fn(), push: vi.fn() }),
}))
const notifyError = vi.hoisted(() => vi.fn())
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ error: notifyError, warning: vi.fn(), success: vi.fn() }),
}))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm: vi.fn() }) }))
const board = vi.hoisted(() => ({
  items: null as unknown as { value: unknown[] },
  loading: null as unknown as { value: boolean },
  failed: null as unknown as { value: boolean },
  rest: null as unknown as { value: 'loading' | 'failed' | null },
  load: vi.fn(),
}))
vi.mock('@/composables/useProjectStatus', async () => {
  const { ref: make } = await import('vue')
  return { useProjectStatus: () => ({ text: make(null), at: make(null) }) }
})
vi.mock('@/composables/useProjectBoardFiles', async () => {
  const { ref: make } = await import('vue')
  return { useProjectBoardFiles: () => make(null) }
})
vi.mock('@/composables/useProjectItems', async () => {
  const { ref: make } = await import('vue')
  board.items = make<unknown[]>([])
  board.loading = make(false)
  board.failed = make(false)
  board.rest = make(null)
  return {
    useProjectItems: () => ({
      items: board.items,
      loading: board.loading,
      failed: board.failed,
      rest: board.rest,
      busy: make(new Set()),
      openTasks: make(3),
      load: board.load,
      arrived: vi.fn(async () => undefined),
      add: vi.fn(),
      savesDates: make(false),
    }),
  }
})

const boardOpened = vi.spyOn(projectBoardApi, 'opened')

const PROJECT = { id: '11111111-1111-1111-1111-111111111111', name: 'New kitchen' }

let resize: ((width: number) => void) | null = null

/** A page of this width: the observer reports it, as a browser does after the mount. */
function pageWidth(width: number): void {
  Object.defineProperty(HTMLElement.prototype, 'clientWidth', { configurable: true, value: width })
  vi.stubGlobal(
    'ResizeObserver',
    class {
      constructor(callback: (entries: Array<{ contentRect: { width: number } }>) => void) {
        resize = (next) => callback([{ contentRect: { width: next } }])
      }
      observe(): void {}
      disconnect(): void {}
    }
  )
}

const loadFiles = vi.fn(async () => undefined)
const listed = ref<{ id: number; name: string; parentId: number | null }[]>([])

const openChat = vi.fn()
const focusSearch = vi.fn()
const openMessage = vi.fn(async () => undefined)

const ChatPaneStub = defineComponent({
  props: { projectId: { type: String, default: '' } },
  emits: ['turn'],
  setup: (_props, { expose }) => expose({ open: openChat, openMessage }),
  template:
    '<section data-testid="section-project-chat" :data-project="projectId"><slot name="actions" /></section>',
})

function mountWorkspace(options: { attachTo?: HTMLElement } = {}) {
  const files = {
    files: listed,
    count: ref(14),
    dropWithoutFile: ref(false),
    upload: vi.fn(),
    load: loadFiles,
  }
  return mount(ProjectWorkspace, {
    ...options,
    props: { project: PROJECT as never, files: files as never },
    global: {
      plugins: [englishI18n()],
      stubs: {
        ProjectChatPane: ChatPaneStub,
        ProjectBoardTab: {
          props: ['kind'],
          template:
            '<div data-testid="stub-board" :data-kind="kind"><div data-testid="item-project-board-i1"><input data-testid="stub-row-box" /></div></div>',
        },
        ProjectOverviewTab: {
          emits: ['open', 'open-file'],
          template:
            "<div data-testid=\"stub-overview\"><button data-testid=\"stub-overview-file\" @click=\"$emit('open-file', 7)\" /><button data-testid=\"stub-overview-add\" @click=\"$emit('open', 'tasks', 'line')\" /><button data-testid=\"stub-overview-item\" @click=\"$emit('open', 'calendar', 'item', 'i1')\" /><button data-testid=\"stub-overview-gone\" @click=\"$emit('open', 'tasks', 'item', 'i2')\" /></div>",
        },
        ProjectSearch: {
          emits: ['open-chat', 'open-file'],
          setup: (_: unknown, { expose }: { expose: (o: object) => void }) =>
            expose({ focus: focusSearch }),
          template:
            '<div data-testid="stub-search"><button data-testid="stub-search-message" @click="$emit(\'open-chat\', 12, 81)" /></div>',
        },
        ProjectFilesTab: { template: '<div data-testid="stub-files" />' },
        ProjectAiTab: {
          emits: ['open-chat'],
          template: '<button data-testid="stub-ai" @click="$emit(\'open-chat\', 12)" />',
        },
        ProjectDropOverlay: true,
        ProjectFilePreview: {
          props: ['file'],
          emits: ['close'],
          template:
            '<button v-if="file" data-testid="stub-preview" @click="$emit(\'close\')">{{ file.name }}</button>',
        },
      },
    },
  })
}

type Workspace = ReturnType<typeof mountWorkspace>

const chat = (w: Workspace) => w.get('[data-testid="section-project-chat"]')
const tabs = (w: Workspace) => w.get('[data-testid="section-project-tabs"]')
const shown = (el: { attributes: (name: string) => string | undefined }) =>
  !(el.attributes('style') ?? '').includes('display: none')

describe('ProjectWorkspace', () => {
  it('shows the file an item was read from over the tab, also one the list did not have yet', async () => {
    listed.value = []
    loadFiles.mockImplementationOnce(async () => {
      listed.value = [{ id: 7, name: 'Offer.pdf', parentId: null }]
      return undefined
    })
    const w = mountWorkspace()
    await w.get('[data-testid="tab-project-overview"]').trigger('click')

    await w.get('[data-testid="stub-overview-file"]').trigger('click')
    await flushPromises()
    expect(w.get('[data-testid="stub-preview"]').text()).toBe('Offer.pdf')

    await w.get('[data-testid="stub-preview"]').trigger('click')
    expect(w.find('[data-testid="stub-preview"]').exists()).toBe(false)
    expect(w.find('[data-testid="stub-overview"]').exists()).toBe(true)
    listed.value = []
  })

  it('says so when the file of an item is gone, and reads the items again', async () => {
    const w = mountWorkspace()
    await w.get('[data-testid="tab-project-overview"]').trigger('click')
    board.load.mockClear()

    await w.get('[data-testid="stub-overview-file"]').trigger('click')
    await flushPromises()

    expect(w.find('[data-testid="stub-preview"]').exists()).toBe(false)
    expect(notifyError).toHaveBeenCalledExactlyOnceWith('This file is no longer in the project.')
    expect(board.load).toHaveBeenCalledOnce()
  })

  beforeEach(() => {
    localStorage.clear()
    setActivePinia(createPinia())
    query = {}
    board.items.value = []
    board.loading.value = false
    board.failed.value = false
    board.rest.value = null
    boardOpened.mockReset().mockResolvedValue(undefined)
    loadFiles.mockClear()
    openChat.mockClear()
    resize = null
    pageWidth(1200)
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    Reflect.deleteProperty(HTMLElement.prototype, 'clientWidth')
  })

  it('shows the chat beside the tabs, with a divider, and opens on Files', async () => {
    const wrapper = mountWorkspace()
    await flushPromises()
    expect(wrapper.get('[data-testid="page-project"]').attributes('data-layout')).toBe('panes')
    expect(shown(chat(wrapper))).toBe(true)
    expect(shown(tabs(wrapper))).toBe(true)
    expect(chat(wrapper).attributes('style')).toContain('width: 40%')
    expect(wrapper.find('[data-testid="divider-project-panes"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="stub-files"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="tab-project-chat"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="tab-project-chats"]').exists()).toBe(false)
  })

  it('opens on the Overview once the project has a task or a date', async () => {
    board.items.value = [boardItem()]
    const wrapper = mountWorkspace()
    await flushPromises()
    expect(wrapper.find('[data-testid="stub-overview"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="stub-files"]').exists()).toBe(false)
    const strip = wrapper.findAll('[role="tab"]').map((tab) => tab.attributes('data-testid'))
    expect(strip[0]).toBe('tab-project-overview')
  })

  it('counts the board as opened once it is on screen, not while the page still looks for its tab', async () => {
    board.loading.value = true
    const wrapper = mountWorkspace()
    await flushPromises()
    board.loading.value = false
    await flushPromises()
    // No plan: the page went to Files, the board was never shown.
    expect(boardOpened).not.toHaveBeenCalled()

    await wrapper.get('[data-testid="tab-project-tasks"]').trigger('click')
    await wrapper.get('[data-testid="tab-project-calendar"]').trigger('click')
    expect(boardOpened).toHaveBeenCalledExactlyOnceWith(PROJECT.id)
  })

  it('does not count a board behind the chat of a narrow page', async () => {
    board.items.value = [boardItem()]
    pageWidth(390)
    const wrapper = mountWorkspace()
    await flushPromises()
    expect(boardOpened).not.toHaveBeenCalled()

    await wrapper.get('[data-testid="tab-project-overview"]').trigger('click')
    expect(boardOpened).toHaveBeenCalledOnce()
  })

  it('waits on the Overview for the board, and shows the files when it is empty', async () => {
    board.loading.value = true
    const wrapper = mountWorkspace()
    await flushPromises()
    expect(wrapper.find('[data-testid="stub-overview"]').exists()).toBe(true)
    board.loading.value = false
    await flushPromises()
    expect(wrapper.find('[data-testid="stub-files"]').exists()).toBe(true)
  })

  it('stays on the Overview when the board could not be read, also after trying again', async () => {
    board.loading.value = true
    const wrapper = mountWorkspace()
    await flushPromises()
    board.failed.value = true
    board.loading.value = false
    await flushPromises()
    expect(wrapper.find('[data-testid="stub-overview"]').exists()).toBe(true)
    // "Try again": the read runs once more and comes in empty.
    board.loading.value = true
    await flushPromises()
    board.failed.value = false
    board.loading.value = false
    await flushPromises()
    expect(wrapper.find('[data-testid="stub-overview"]').exists()).toBe(true)
  })

  it('waits on the Overview for all of a long board before it shows the files', async () => {
    board.loading.value = true
    const wrapper = mountWorkspace()
    await flushPromises()
    // Nothing is open; what else the project has is still on its way.
    board.rest.value = 'loading'
    board.loading.value = false
    await flushPromises()
    expect(wrapper.find('[data-testid="stub-overview"]').exists()).toBe(true)
    expect(boardOpened).not.toHaveBeenCalled()

    board.items.value = [boardItem({ kind: 'note' })]
    board.rest.value = null
    await flushPromises()
    expect(wrapper.find('[data-testid="stub-files"]').exists()).toBe(true)
    expect(boardOpened).not.toHaveBeenCalled()
  })

  it('stays on the Overview when the rest of a long board did not come', async () => {
    board.rest.value = 'loading'
    const wrapper = mountWorkspace()
    await flushPromises()
    board.rest.value = 'failed'
    await flushPromises()
    expect(wrapper.find('[data-testid="stub-overview"]').exists()).toBe(true)
    expect(boardOpened).toHaveBeenCalledOnce()
  })

  it('leaves the tab a person chose when the board comes in empty', async () => {
    board.loading.value = true
    const wrapper = mountWorkspace()
    await flushPromises()
    await wrapper.get('[data-testid="tab-project-overview"]').trigger('click')
    board.loading.value = false
    await flushPromises()
    expect(wrapper.find('[data-testid="stub-overview"]').exists()).toBe(true)
  })

  it('stays on the Overview a link asked for, also on an empty board', async () => {
    query = { tab: 'overview' }
    const wrapper = mountWorkspace()
    await flushPromises()
    expect(wrapper.find('[data-testid="stub-overview"]').exists()).toBe(true)
  })

  it('goes from the Overview to the Tasks tab', async () => {
    board.items.value = [boardItem()]
    const wrapper = mountWorkspace()
    await flushPromises()
    await wrapper.get('[data-testid="stub-overview-add"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="stub-board"]').attributes('data-kind')).toBe('task')
  })

  it('goes from the status to the item it names, and to the tab when the item is not listed', async () => {
    board.items.value = [boardItem()]
    const wrapper = mountWorkspace({ attachTo: document.body })
    await flushPromises()

    await wrapper.get('[data-testid="stub-overview-item"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="stub-board"]').attributes('data-kind')).toBe('date')
    expect(document.activeElement?.getAttribute('data-testid')).toBe('stub-row-box')

    await wrapper.get('[data-testid="tab-project-overview"]').trigger('click')
    await wrapper.get('[data-testid="stub-overview-gone"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="stub-board"]').attributes('data-kind')).toBe('task')
    expect(document.activeElement?.getAttribute('data-testid')).toBe('tab-project-tasks')
    wrapper.unmount()
  })

  it('opens on the tab its link asked for', async () => {
    query = { tab: 'ai' }
    const wrapper = mountWorkspace()
    await flushPromises()
    expect(wrapper.find('[data-testid="stub-files"]').exists()).toBe(false)
    expect(shown(wrapper.get('[data-testid="stub-ai"]'))).toBe(true)
  })

  it('hides the tabs from the chat and brings them back, without a divider meanwhile', async () => {
    const wrapper = mountWorkspace()
    await flushPromises()
    const toggle = wrapper.get('[data-testid="btn-project-toggle-tabs"]')
    expect(toggle.attributes('aria-label')).toBe('Hide the project')
    await toggle.trigger('click')
    expect(shown(tabs(wrapper))).toBe(false)
    expect(shown(chat(wrapper))).toBe(true)
    expect(chat(wrapper).attributes('style') ?? '').not.toContain('width')
    expect(wrapper.find('[data-testid="divider-project-panes"]').exists()).toBe(false)
    expect(toggle.attributes('aria-label')).toBe('Show the project')
    expect(toggle.attributes('aria-pressed')).toBe('true')
    await toggle.trigger('click')
    expect(shown(tabs(wrapper))).toBe(true)
  })

  it('hides the chat from the tabs and brings it back', async () => {
    const wrapper = mountWorkspace()
    await flushPromises()
    const toggle = wrapper.get('[data-testid="btn-project-toggle-chat"]')
    await toggle.trigger('click')
    expect(shown(chat(wrapper))).toBe(false)
    expect(shown(tabs(wrapper))).toBe(true)
    expect(toggle.attributes('aria-label')).toBe('Show the chat')
    await toggle.trigger('click')
    expect(shown(chat(wrapper))).toBe(true)
  })

  it('keeps the layout for the next visit', async () => {
    const first = mountWorkspace()
    await flushPromises()
    await first.get('[data-testid="btn-project-toggle-chat"]').trigger('click')
    first.unmount()
    const second = mountWorkspace()
    await flushPromises()
    expect(shown(chat(second))).toBe(false)
  })

  it('moves the divider with the arrow keys', async () => {
    const wrapper = mountWorkspace()
    await flushPromises()
    await wrapper.get('[data-testid="divider-project-panes"]').trigger('keydown', {
      key: 'ArrowRight',
    })
    expect(chat(wrapper).attributes('style')).toContain('width: 42%')
    await wrapper.get('[data-testid="divider-project-panes"]').trigger('keydown', { key: 'Home' })
    expect(chat(wrapper).attributes('style')).toContain('width: 35%')
  })

  it('never shows the chat narrower than it can be read, whatever was kept', async () => {
    localStorage.setItem('synaplan.projectLayout.anon', JSON.stringify({ chatWidth: 25 }))
    pageWidth(1000)
    const wrapper = mountWorkspace()
    await flushPromises()
    const divider = wrapper.get('[data-testid="divider-project-panes"]')
    expect(chat(wrapper).attributes('style')).toContain('width: 42%')
    expect(divider.attributes('aria-valuenow')).toBe('42')
    expect(divider.attributes('aria-valuemin')).toBe('42')
    await divider.trigger('keydown', { key: 'ArrowLeft' })
    await divider.trigger('keydown', { key: 'ArrowRight' })
    expect(chat(wrapper).attributes('style')).toContain('width: 44%')
  })

  it('is one column on a narrow page: it lands in the chat, which is the first tab', async () => {
    pageWidth(390)
    const wrapper = mountWorkspace()
    await flushPromises()
    expect(wrapper.get('[data-testid="page-project"]').attributes('data-layout')).toBe('column')
    expect(shown(chat(wrapper))).toBe(true)
    expect(wrapper.find('[data-testid="divider-project-panes"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="btn-project-toggle-tabs"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="btn-project-toggle-chat"]').exists()).toBe(false)
    const strip = wrapper.findAll('[role="tab"]').map((tab) => tab.attributes('data-testid'))
    expect(strip).toEqual([
      'tab-project-chat',
      'tab-project-overview',
      'tab-project-tasks',
      'tab-project-calendar',
      'tab-project-files',
      'tab-project-ai',
    ])
    expect(wrapper.find('[data-testid="stub-files"]').exists()).toBe(false)
  })

  it('shows a tab in place of the chat on a narrow page', async () => {
    pageWidth(390)
    const wrapper = mountWorkspace()
    await flushPromises()
    await wrapper.get('[data-testid="tab-project-files"]').trigger('click')
    expect(shown(chat(wrapper))).toBe(false)
    expect(wrapper.find('[data-testid="stub-files"]').exists()).toBe(true)
  })

  it('ignores a hidden side on a narrow page', async () => {
    const wide = mountWorkspace()
    await flushPromises()
    await wide.get('[data-testid="btn-project-toggle-chat"]').trigger('click')
    wide.unmount()
    pageWidth(390)
    const narrow = mountWorkspace()
    await flushPromises()
    expect(shown(chat(narrow))).toBe(true)
    expect(shown(tabs(narrow))).toBe(true)
  })

  it('leaves the chat tab when the page grows wide enough for two panes', async () => {
    pageWidth(390)
    const wrapper = mountWorkspace()
    await flushPromises()
    resize?.(1200)
    await flushPromises()
    expect(wrapper.get('[data-testid="page-project"]').attributes('data-layout')).toBe('panes')
    expect(wrapper.find('[data-testid="stub-files"]').exists()).toBe(true)
    expect(shown(chat(wrapper))).toBe(true)
  })

  it('gives another project its own chat pane', async () => {
    const wrapper = mountWorkspace()
    await flushPromises()
    await wrapper.setProps({
      project: { id: '22222222-2222-2222-2222-222222222222', name: 'Party' } as never,
    })
    expect(chat(wrapper).attributes('data-project')).toBe('22222222-2222-2222-2222-222222222222')
  })

  it('lists tasks and dates on tabs of their own, with the open tasks counted', async () => {
    query = { tab: 'tasks' }
    const w = mountWorkspace()
    await flushPromises()

    expect(w.get('[data-testid="stub-board"]').attributes('data-kind')).toBe('task')
    expect(w.get('[data-testid="tab-project-tasks"]').text()).toContain('3')

    await w.get('[data-testid="tab-project-calendar"]').trigger('click')
    expect(w.get('[data-testid="stub-board"]').attributes('data-kind')).toBe('date')
  })

  it('brings the chat a note names on screen, also where the chat was hidden', async () => {
    const w = mountWorkspace()
    await flushPromises()
    await w.get('[data-testid="btn-project-toggle-chat"]').trigger('click')
    await w.get('[data-testid="stub-ai"]').trigger('click')
    expect(shown(chat(w))).toBe(true)
    expect(openChat).toHaveBeenCalledExactlyOnceWith(12)
    w.unmount()

    pageWidth(390)
    query = { tab: 'ai' }
    const narrow = mountWorkspace()
    await flushPromises()
    expect(shown(chat(narrow))).toBe(false)
    await narrow.get('[data-testid="stub-ai"]').trigger('click')
    expect(shown(chat(narrow))).toBe(true)
  })

  it('opens a message the search found, and in one column gives the room back to the chat', async () => {
    const w = mountWorkspace()
    await flushPromises()
    expect(shown(w.get('[data-testid="stub-search"]'))).toBe(true)
    expect(w.find('[data-testid="btn-project-search"]').exists()).toBe(false)
    await w.get('[data-testid="btn-project-toggle-chat"]').trigger('click')
    await w.get('[data-testid="stub-search-message"]').trigger('click')
    await flushPromises()
    expect(shown(chat(w))).toBe(true)
    expect(openMessage).toHaveBeenLastCalledWith(12, 81)
    w.unmount()

    pageWidth(390)
    const narrow = mountWorkspace()
    await flushPromises()
    const field = () => shown(narrow.get('[data-testid="stub-search"]'))
    expect(field()).toBe(false)
    await narrow.get('[data-testid="btn-project-search"]').trigger('click')
    await flushPromises()
    expect(field()).toBe(true)
    expect(focusSearch).toHaveBeenCalledOnce()
    await narrow.get('[data-testid="stub-search-message"]').trigger('click')
    await flushPromises()
    expect(field()).toBe(false)
    expect(shown(chat(narrow))).toBe(true)
    narrow.unmount()
  })

  it('reads the files again after a turn of the chat', async () => {
    const w = mountWorkspace()
    await flushPromises()

    w.findComponent(ChatPaneStub).vm.$emit('turn')

    expect(loadFiles).toHaveBeenCalledTimes(1)
  })
})
