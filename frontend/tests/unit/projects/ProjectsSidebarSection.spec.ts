import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ProjectsSidebarSection from '@/components/projects/ProjectsSidebarSection.vue'
import { useProjectsStore } from '@/stores/projects'
import { englishI18n } from './fixtures'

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
function mountSection(available: boolean, loaded = true) {
  const store = useProjectsStore()
  loadOnce = vi.spyOn(store, 'loadOnce').mockResolvedValue(undefined)
  store.available = available
  store.loaded = loaded
  return mount(ProjectsSidebarSection, {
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

  it('shows nothing to a guest', () => {
    signedIn = false
    const wrapper = mountSection(true)

    expect(wrapper.find('[data-testid="section-sidebar-projects"]').exists()).toBe(false)
  })
})
