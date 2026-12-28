import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import ProjectRowMenu from '@/components/projects/ProjectRowMenu.vue'
import { englishI18n, projectItem } from './fixtures'

vi.mock('@/composables/useProjectActions', () => ({ useProjectActions: () => ({}) }))

describe('the menu of a project row', () => {
  afterEach(() => {
    document.body.innerHTML = ''
  })

  it('closes alone on Escape: the phone menu underneath leaves that key be', async () => {
    document.body.innerHTML = '<div id="app"><div id="host"></div></div>'
    const wrapper = mount(ProjectRowMenu, {
      props: { project: projectItem() },
      attachTo: document.getElementById('host') as HTMLElement,
      global: { plugins: [englishI18n()] },
    })
    const press = () => {
      const event = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true })
      document.body.dispatchEvent(event)
      return event
    }
    const button = wrapper.get('[data-testid="btn-sidebar-project-menu"]')
    await button.trigger('click')
    await flushPromises()
    expect(document.querySelector('[role="menu"]')).not.toBeNull()

    expect(press().defaultPrevented).toBe(true)
    await flushPromises()
    expect(document.querySelector('[role="menu"]')).toBeNull()
    expect(document.activeElement).toBe(button.element)

    expect(press().defaultPrevented).toBe(false)
    wrapper.unmount()
  })
})
