import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h, type Component } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import ProjectsSidebarSection from '@/components/projects/ProjectsSidebarSection.vue'
import { useProjectsStore } from '@/stores/projects'
import { englishI18n, projectItem } from './fixtures'

let signedIn = true

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn() }),
  useRoute: () => ({ params: {} }),
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    get isAuthenticated() {
      return signedIn
    },
    user: { id: ACCOUNT },
  }),
}))

const ACCOUNT = 7
const SECTION = '[data-testid="section-sidebar-projects"]'
const LOADING = '[data-testid="state-sidebar-projects-loading"]'
const FAILED = '[data-testid="state-sidebar-projects-failed"]'
const RETRY = '[data-testid="btn-sidebar-projects-retry"]'

/** What this device kept of the account's last look at its projects. */
function sawProjects(count: number): void {
  localStorage.setItem('projects-last-count', JSON.stringify({ user: ACCOUNT, count }))
}

let loadOnce: ReturnType<typeof vi.spyOn>

/** The section as one account sees it: `available` is what the list call answered. */
function mountSection(
  available: boolean,
  loaded = true,
  component: Component = ProjectsSidebarSection,
  props: { limit?: number } = {}
) {
  const store = useProjectsStore()
  loadOnce = vi.spyOn(store, 'loadOnce').mockResolvedValue(undefined)
  store.available = available
  store.loaded = loaded
  return mount(component, {
    props,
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

  it('holds the place of the list for an account this device has seen with projects', async () => {
    sawProjects(5)
    const wrapper = mountSection(true, false)

    expect(wrapper.get(LOADING).text()).toBe('Loading projects')
    expect(wrapper.findAll(`${LOADING} [aria-hidden="true"]`)).toHaveLength(5)
    expect(wrapper.find('[data-testid="list-sidebar-projects"]').exists()).toBe(false)

    const store = useProjectsStore()
    store.projects = [projectItem({ id: 'p1' })]
    store.loaded = true
    await wrapper.vm.$nextTick()
    expect(wrapper.find(LOADING).exists()).toBe(false)
    expect(wrapper.find('[data-testid="link-sidebar-project-p1"]').exists()).toBe(true)
  })

  it('holds no more rows than the phone menu shows: its first ones and "Show all"', () => {
    sawProjects(28)
    const wrapper = mountSection(true, false, ProjectsSidebarSection, { limit: 3 })

    expect(wrapper.findAll(`${LOADING} [aria-hidden="true"]`)).toHaveLength(4)
  })

  it('holds one row for an account that had no project yet: the place of the hint', () => {
    sawProjects(0)
    const wrapper = mountSection(true, false)

    expect(wrapper.findAll(`${LOADING} [aria-hidden="true"]`)).toHaveLength(1)
  })

  it('says that the list could not be read, and asks again on "Retry"', async () => {
    sawProjects(2)
    const wrapper = mountSection(true, false)
    const store = useProjectsStore()
    store.loadFailed = true
    await wrapper.vm.$nextTick()

    expect(wrapper.get(FAILED).get('p').text()).toBe('Your projects could not be loaded.')
    expect(wrapper.find(LOADING).exists()).toBe(false)

    let answer = (): void => {}
    loadOnce.mockClear()
    loadOnce.mockImplementation(() => {
      // As the store does it: a new call is no failure until it has answered.
      store.loadFailed = false
      return new Promise<void>((resolve) => (answer = resolve))
    })
    await wrapper.get(RETRY).trigger('click')

    expect(loadOnce).toHaveBeenCalledTimes(1)
    expect(wrapper.find(FAILED).exists()).toBe(true)
    expect(wrapper.get(RETRY).attributes('disabled')).toBeDefined()

    store.loadFailed = true
    answer()
    await flushPromises()
    expect(wrapper.get(RETRY).attributes('disabled')).toBeUndefined()

    loadOnce.mockImplementation(async () => {
      store.loaded = true
    })
    await wrapper.get(RETRY).trigger('click')
    await flushPromises()
    expect(wrapper.find(FAILED).exists()).toBe(false)
    expect(wrapper.get('[data-testid="text-sidebar-projects-empty"]').text()).toBe(
      'No projects yet.'
    )
  })

  it('a failure tells nothing to an account this device never saw with projects', async () => {
    const wrapper = mountSection(true, false)
    useProjectsStore().loadFailed = true
    await wrapper.vm.$nextTick()

    expect(wrapper.find(SECTION).exists()).toBe(false)
  })

  it('folds a long list behind "Show all" only where a limit is set', async () => {
    const wrapper = mountSection(true, true, ProjectsSidebarSection, { limit: 3 })
    useProjectsStore().projects = ['a', 'b', 'c', 'd', 'e'].map((id) => projectItem({ id }))
    await wrapper.vm.$nextTick()

    expect(wrapper.findAll('[data-testid^="link-sidebar-project-"]')).toHaveLength(3)
    await wrapper.get('[data-testid="btn-sidebar-projects-show-all"]').trigger('click')
    expect(wrapper.findAll('[data-testid^="link-sidebar-project-"]')).toHaveLength(5)
    expect(wrapper.emitted('update:showAll')).toEqual([[true]])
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
