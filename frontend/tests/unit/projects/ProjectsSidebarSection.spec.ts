import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, h, type Component } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import ProjectsSidebarSection from '@/components/projects/ProjectsSidebarSection.vue'
import { useProjectsStore } from '@/stores/projects'
import { englishI18n, projectItem } from './fixtures'

let signedIn = true

vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }) }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    get isAuthenticated() {
      return signedIn
    },
  }),
}))

let loadOnce: ReturnType<typeof vi.spyOn>

/** The section as one account sees it: `available` is what the list call answered. */
function mountSection(
  available: boolean,
  loaded = true,
  component: Component = ProjectsSidebarSection
) {
  const store = useProjectsStore()
  loadOnce = vi.spyOn(store, 'loadOnce').mockResolvedValue(undefined)
  store.available = available
  store.loaded = loaded
  return mount(component, {
    global: {
      plugins: [englishI18n()],
      stubs: { ProjectRowMenu: true, RouterLink: true },
    },
  })
}

describe('ProjectsSidebarSection', () => {
  beforeEach(() => {
    signedIn = true
    localStorage.clear()
    setActivePinia(createPinia())
  })

  it('marks Projects as beta beside its name, inside the button that folds the section', () => {
    const wrapper = mountSection(true)

    const toggle = wrapper.get('[data-testid="btn-sidebar-projects-toggle"]')
    const badge = toggle.get('[data-testid="badge-sidebar-projects-beta"]')
    expect(badge.text()).toBe('Beta')
    expect(badge.attributes('title')).toBe('Projects are new. Some things may still change.')
    expect(toggle.text().replace(/\s+/g, ' ')).toBe('Projects Beta')
  })

  it('shows neither the section nor the note to an account without projects', () => {
    const wrapper = mountSection(false)

    expect(wrapper.find('[data-testid="section-sidebar-projects"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="badge-sidebar-projects-beta"]').exists()).toBe(false)
  })

  it('waits for the list to answer, so an account without projects never sees the section flash', async () => {
    const wrapper = mountSection(true, false)
    expect(wrapper.find('[data-testid="section-sidebar-projects"]').exists()).toBe(false)

    useProjectsStore().loaded = true
    await wrapper.vm.$nextTick()
    expect(wrapper.find('[data-testid="section-sidebar-projects"]').exists()).toBe(true)
  })

  it('asks for the list when it was not asked for, and again after the store was emptied', async () => {
    const wrapper = mountSection(true, false)
    expect(loadOnce).toHaveBeenCalledTimes(1)

    useProjectsStore().loaded = true
    await wrapper.vm.$nextTick()
    expect(loadOnce).toHaveBeenCalledTimes(1)

    useProjectsStore().loaded = false
    await wrapper.vm.$nextTick()
    expect(loadOnce).toHaveBeenCalledTimes(2)
  })

  it('says when a project was chosen, so the phone menu can close', async () => {
    const wrapper = mountSection(true)
    useProjectsStore().projects = [projectItem({ id: 'p1' })]
    await wrapper.vm.$nextTick()

    await wrapper.get('[data-testid="link-sidebar-project-p1"]').trigger('click')

    expect(wrapper.emitted('open')).toHaveLength(1)
  })

  it('folds its own list when the sidebar and the phone menu are both in the page', () => {
    const Both = defineComponent(() => () => [h(ProjectsSidebarSection), h(ProjectsSidebarSection)])
    const wrapper = mountSection(true, true, Both)

    const lists = wrapper
      .findAll('[data-testid="btn-sidebar-projects-toggle"]')
      .map((toggle) => toggle.attributes('aria-controls'))
    expect(new Set(lists).size).toBe(2)
    for (const id of lists) expect(wrapper.find(`[id="${id}"]`).exists()).toBe(true)
  })

  it('shows nothing to a guest', () => {
    signedIn = false
    const wrapper = mountSection(true)

    expect(wrapper.find('[data-testid="section-sidebar-projects"]').exists()).toBe(false)
  })
})
