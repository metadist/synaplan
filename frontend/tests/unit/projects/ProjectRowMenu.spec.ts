import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { reactive } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import ProjectRowMenu from '@/components/projects/ProjectRowMenu.vue'
import { englishI18n, projectItem } from './fixtures'

const route = reactive({ fullPath: '/' })
const actions = {
  togglePin: vi.fn(),
  newProjectChat: vi.fn(async () => {}),
  renameProject: vi.fn(async () => {}),
  deleteProject: vi.fn(async () => {}),
  leaveProject: vi.fn(async () => {}),
}

vi.mock('vue-router', () => ({ useRoute: () => route }))
vi.mock('@/composables/useProjectActions', () => ({ useProjectActions: () => actions }))

const MENU_BUTTON = '[data-testid="btn-sidebar-project-menu"]'
const PIN = '[data-testid="btn-sidebar-project-pin"]'
const menu = () => document.querySelector('[role="menu"]')

describe('the menu of a project row', () => {
  let wrapper: VueWrapper

  beforeEach(() => {
    route.fullPath = '/'
    setActivePinia(createPinia())
    Object.values(actions).forEach((action) => action.mockClear())
    document.body.innerHTML = '<div id="app"><div id="host"></div></div>'
  })

  afterEach(() => {
    wrapper.unmount()
    document.body.innerHTML = ''
  })

  function mountMenu(project = projectItem()) {
    wrapper = mount(ProjectRowMenu, {
      props: { project },
      attachTo: document.getElementById('host') as HTMLElement,
      global: { plugins: [englishI18n()] },
    })
    return wrapper
  }

  async function openMenu() {
    const button = wrapper.get(MENU_BUTTON)
    await button.trigger('click')
    await flushPromises()
    expect(menu()).not.toBeNull()
    return button
  }

  it('closes alone on Escape: the phone menu underneath leaves that key be', async () => {
    mountMenu()
    const press = () => {
      const event = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true })
      document.body.dispatchEvent(event)
      return event
    }
    const button = await openMenu()

    expect(press().defaultPrevented).toBe(true)
    await flushPromises()
    expect(menu()).toBeNull()
    expect(document.activeElement).toBe(button.element)

    expect(press().defaultPrevented).toBe(false)
  })

  it('closes when the page changes under it: the back button leaves no menu hanging', async () => {
    mountMenu()
    await openMenu()

    route.fullPath = '/projects/another'
    await flushPromises()

    expect(menu()).toBeNull()
  })

  it('puts the focus on its button before an entry acts, so a dialog hands it back there', async () => {
    const project = projectItem({ name: 'Kitchen' })
    mountMenu(project)
    const button = await openMenu()
    let focusedWhenActing: Element | null = null
    actions.renameProject.mockImplementationOnce(async () => {
      focusedWhenActing = document.activeElement
    })

    const rename = document.querySelector<HTMLElement>('[data-testid="btn-sidebar-project-rename"]')
    expect(document.activeElement?.getAttribute('role')).toBe('menuitem')
    rename?.click()
    await flushPromises()

    expect(actions.renameProject).toHaveBeenCalledWith(project)
    expect(focusedWhenActing).toBe(button.element)
    expect(menu()).toBeNull()
  })

  it('the pin button says what a tap does, and claims no pressed state beside it', async () => {
    mountMenu(projectItem({ pinned: false }))
    const pin = wrapper.get(PIN)

    expect(pin.attributes('aria-label')).toBe('Pin project')
    expect(pin.attributes('aria-pressed')).toBeUndefined()

    await wrapper.setProps({ project: projectItem({ pinned: true }) })
    expect(pin.attributes('aria-label')).toBe('Unpin project')
    expect(pin.attributes('aria-pressed')).toBeUndefined()
  })

  it('stays inside a low screen: the panel is never taller than the window and scrolls', async () => {
    mountMenu()
    await openMenu()

    const panel = menu() as HTMLElement
    expect(panel.className).toContain('max-h-[calc(100dvh-16px)]')
    expect(panel.className).toContain('overflow-y-auto')
  })

  it('gives a member what is theirs: no pin, no new name, no delete, but the way out', async () => {
    const project = projectItem({ role: 'member', owner: { id: 7, name: 'Ana' } })
    mountMenu(project)
    expect(wrapper.find(PIN).exists()).toBe(false)
    await openMenu()
    const entry = (name: string) =>
      document.querySelector<HTMLElement>(`[data-testid="btn-sidebar-project-${name}"]`)

    expect(entry('rename')).toBeNull()
    expect(entry('delete')).toBeNull()
    entry('leave')?.click()
    expect(actions.leaveProject).toHaveBeenCalledExactlyOnceWith(project)
  })
})
