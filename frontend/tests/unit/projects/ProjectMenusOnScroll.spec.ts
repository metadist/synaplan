import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ProjectMoveMenu from '@/components/projects/ProjectMoveMenu.vue'
import ProjectNewMenu from '@/components/projects/ProjectNewMenu.vue'
import ProjectRowMenu from '@/components/projects/ProjectRowMenu.vue'
import { englishI18n } from './fixtures'

vi.mock('@/composables/useProjectActions', () => ({ useProjectActions: () => ({}) }))
vi.mock('vue-router', () => ({ useRoute: () => ({ fullPath: '/' }) }))

const project = { id: 'p1', name: 'Kitchen', pinned: false }

/**
 * A project page scrolls in several places at once: the chat follows its
 * answer beside the tabs, and the panel has its own list. The menus hang on
 * the page, outside all of them.
 */
describe('project menus while the page scrolls', () => {
  let app: HTMLElement
  let around: HTMLElement
  let beside: HTMLElement
  let wrapper: VueWrapper
  let buttonTop: number

  beforeEach(() => {
    setActivePinia(createPinia())
    document.body.innerHTML =
      '<div id="app"><div id="around"><div id="host"></div></div><div id="beside"></div></div>'
    app = document.getElementById('app') as HTMLElement
    around = document.getElementById('around') as HTMLElement
    beside = document.getElementById('beside') as HTMLElement
    buttonTop = 100
    vi.spyOn(HTMLButtonElement.prototype, 'getBoundingClientRect').mockImplementation(
      () => new DOMRect(200, buttonTop, 80, 30)
    )
  })

  afterEach(() => {
    wrapper.unmount()
    document.body.innerHTML = ''
    vi.restoreAllMocks()
  })

  const menus = [
    { name: 'New', component: ProjectNewMenu, props: {}, button: 'btn-project-files-new' },
    {
      name: 'row',
      component: ProjectRowMenu,
      props: { project },
      button: 'btn-sidebar-project-menu',
    },
  ]

  async function open(menu: (typeof menus)[number]): Promise<void> {
    wrapper = mount(menu.component as never, {
      props: menu.props as never,
      attachTo: document.getElementById('host') as HTMLElement,
      global: { plugins: [englishI18n()] },
    })
    await wrapper.get(`[data-testid="${menu.button}"]`).trigger('click')
    await flushPromises()
    expect(panel()).not.toBeNull()
  }

  const panel = () => app.querySelector('[role="menu"]')

  /** A scroll of `target` that leaves the button where it is, or takes it along by `by`. */
  async function scroll(target: EventTarget, by = 0): Promise<void> {
    buttonTop -= by
    target.dispatchEvent(new Event('scroll'))
    await flushPromises()
  }

  it.each(menus)('the $name menu stays open while a neighbour scrolls', async (menu) => {
    await open(menu)
    await scroll(beside)
    expect(panel()).not.toBeNull()
  })

  it.each(menus)('the $name menu stays open while its own entries scroll', async (menu) => {
    await open(menu)
    await scroll(panel() as Element)
    expect(panel()).not.toBeNull()
  })

  it.each(menus)('the $name menu closes when its button scrolls away', async (menu) => {
    await open(menu)
    await scroll(around, 40)
    expect(panel()).toBeNull()
  })

  it.each(menus)('the $name menu closes when the whole page scrolls or resizes', async (menu) => {
    await open(menu)
    await scroll(document, 40)
    expect(panel()).toBeNull()

    await wrapper.get(`[data-testid="${menu.button}"]`).trigger('click')
    await flushPromises()
    window.dispatchEvent(new Event('resize'))
    await flushPromises()
    expect(panel()).toBeNull()
  })

  it('the menu of a file row closes on the next scroll once its row is gone', async () => {
    wrapper = mount(ProjectMoveMenu, {
      props: { groups: ['Bank'], current: null },
      attachTo: document.getElementById('host') as HTMLElement,
      global: { plugins: [englishI18n()] },
    })
    const row = document.createElement('button')
    around.appendChild(row)
    ;(wrapper.vm as unknown as { openAt: (el: HTMLElement) => void }).openAt(row)
    await flushPromises()
    row.remove()

    await scroll(beside)
    expect(panel()).toBeNull()
  })

  it.each(menus)(
    'the $name menu closes on the next scroll once its button was pushed away',
    async (menu) => {
      await open(menu)
      buttonTop += 60
      await scroll(beside)
      expect(panel()).toBeNull()
    }
  )
})
