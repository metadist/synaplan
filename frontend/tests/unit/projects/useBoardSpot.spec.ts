import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h, ref } from 'vue'
import ProjectBoardTab from '@/components/projects/ProjectBoardTab.vue'
import { useProjectOpening } from '@/composables/useProjectOpening'
import type { ProjectItems } from '@/composables/useProjectItems'
import type { BoardItem } from '@/services/api/projectBoardApi'
import { boardItem, englishI18n } from './fixtures'

const info = vi.hoisted(() => vi.fn())
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ info, error: vi.fn(), warning: vi.fn(), success: vi.fn() }),
}))

/** A page with the Tasks tab only, as the workspace wires it. */
function page(items: BoardItem[]) {
  const list = ref(items)
  const load = vi.fn(async () => undefined)
  const board = {
    items: list,
    loading: ref(false),
    failed: ref(false),
    busy: ref(new Set()),
    load,
  } as unknown as ProjectItems
  const picked: string[] = []
  let openItem: (id: string) => Promise<void> = async () => undefined
  const wrapper = mount(
    defineComponent({
      setup() {
        const root = ref<HTMLElement | null>(null)
        const tab = ref('overview')
        openItem = useProjectOpening(root, board, (id) => {
          picked.push(id)
          tab.value = id
        }).openItem
        return () =>
          h('div', { ref: root }, [
            tab.value === 'tasks'
              ? h(ProjectBoardTab, { kind: 'task', board, quick: { forget: vi.fn() } as never })
              : null,
          ])
      },
    }),
    {
      attachTo: document.body,
      global: { plugins: [englishI18n()], stubs: { ProjectQuickAdd: true } },
    }
  )
  return { wrapper, load, picked, open: (id: string) => openItem(id) }
}

describe('opening an item the search found', () => {
  beforeEach(() => info.mockReset())

  it('goes to its tab, past the filter that hid it, with the keyboard on it', async () => {
    const p = page([
      boardItem({ id: 'a', kind: 'task', state: 'open' }),
      boardItem({ id: 'b', kind: 'task', state: 'done' }),
    ])
    await p.open('a')
    await p.wrapper.get('[data-testid="btn-project-items-filter-open"]').trigger('click')
    expect(p.wrapper.find('[data-testid="item-project-board-b"]').exists()).toBe(false)

    await p.open('b')

    const row = p.wrapper.get('[data-testid="item-project-board-b"]')
    expect(row.element.contains(document.activeElement)).toBe(true)
    p.wrapper.unmount()
  })

  it('knows the tab of every kind', async () => {
    const p = page([
      boardItem({ id: 'n', kind: 'note', state: 'proposed' }),
      boardItem({ id: 'p', kind: 'task', state: 'proposed' }),
      boardItem({ id: 'd', kind: 'date', state: 'open' }),
      boardItem({ id: 'c', kind: 'cost', state: 'open' }),
    ])
    for (const id of ['n', 'p', 'd', 'c']) await p.open(id)
    expect(p.picked).toEqual(['ai', 'overview', 'calendar', 'overview'])
    p.wrapper.unmount()
  })

  it('reads the list again before it says that an item is gone', async () => {
    const p = page([])
    await p.open('x')
    await flushPromises()
    expect(p.load).toHaveBeenCalledOnce()
    expect(p.picked).toEqual([])
    expect(info).toHaveBeenCalledWith('This entry is no longer in the project.')
    p.wrapper.unmount()
  })
})
