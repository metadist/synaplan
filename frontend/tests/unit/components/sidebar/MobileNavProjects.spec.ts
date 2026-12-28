import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { nextTick, ref } from 'vue'

const phone = ref(true)
const auth = { isAuthenticated: true }

vi.mock('@/composables/usePhoneChrome', () => ({
  usePhoneChrome: () => ({ isPhoneChrome: phone }),
}))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => auth }))
vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn() }),
  useRoute: () => ({ params: {} }),
}))

import MobileNavProjects from '@/components/sidebar/MobileNavProjects.vue'
import { useProjectsStore } from '@/stores/projects'
import { useSidebarStore } from '@/stores/sidebar'
import { englishI18n, projectItem } from '../../projects/fixtures'

const SECTION = '[data-testid="section-sidebar-projects"]'
const SHOW_ALL = '[data-testid="btn-sidebar-projects-show-all"]'

/** The phone menu's projects as one account sees them once the list has answered. */
function mountProjects({ available = true, loaded = true } = {}) {
  const store = useProjectsStore()
  const loadOnce = vi.spyOn(store, 'loadOnce').mockResolvedValue(undefined)
  store.available = available
  store.loaded = loaded
  store.projects = available
    ? [projectItem({ id: 'p1', name: 'Kitchen', pinned: true }), projectItem({ id: 'p2' })]
    : []
  const wrapper = mount(MobileNavProjects, {
    global: {
      plugins: [englishI18n()],
      stubs: { ProjectRowMenu: true, RouterLink: { template: '<a><slot /></a>' } },
    },
  })
  return { wrapper, loadOnce }
}

describe('MobileNavProjects', () => {
  beforeEach(() => {
    phone.value = true
    auth.isAuthenticated = true
    localStorage.clear()
    setActivePinia(createPinia())
  })

  it('shows the list, the Beta note and New project to an account with projects', () => {
    const { wrapper } = mountProjects()

    expect(wrapper.findAll('[data-testid^="link-sidebar-project-"]')).toHaveLength(2)
    expect(wrapper.get('[data-testid="badge-sidebar-projects-beta"]').text()).toBe('Beta')
    expect(wrapper.get('[data-testid="btn-sidebar-project-new"]').attributes('aria-label')).toBe(
      'New project'
    )
  })

  it('shows nothing where projects are off for the server or the account', () => {
    expect(mountProjects({ available: false }).wrapper.find(SECTION).exists()).toBe(false)
  })

  it('shows nothing to a guest and never asks for their projects', async () => {
    auth.isAuthenticated = false
    const { wrapper, loadOnce } = mountProjects({ loaded: false })
    useSidebarStore().openMobileDrawer()
    await nextTick()

    expect(wrapper.find(SECTION).exists()).toBe(false)
    expect(loadOnce).not.toHaveBeenCalled()
  })

  it('is not in the page on a computer, where the sidebar has the section', async () => {
    phone.value = false
    const { wrapper } = mountProjects()
    expect(wrapper.find(SECTION).exists()).toBe(false)

    phone.value = true
    await nextTick()
    expect(wrapper.find(SECTION).exists()).toBe(true)
  })

  it('closes the menu when a project is chosen, also the one on screen', async () => {
    const { wrapper } = mountProjects()
    const sidebar = useSidebarStore()
    sidebar.openMobileDrawer()

    await wrapper.get('[data-testid="link-sidebar-project-p1"]').trigger('click')

    expect(sidebar.mobileDrawerOpen).toBe(false)
  })

  it('shows the first three of many projects, so the chats underneath stay in reach', async () => {
    const { wrapper } = mountProjects()
    useProjectsStore().projects = ['a', 'b', 'c', 'd', 'e', 'f'].map((id) => projectItem({ id }))
    await nextTick()

    expect(wrapper.findAll('[data-testid^="link-sidebar-project-"]')).toHaveLength(3)
    expect(wrapper.get(SHOW_ALL).text()).toBe('Show all 6 projects')
  })

  it('opens the same way every time: a list shown in full is the first three again', async () => {
    const { wrapper } = mountProjects()
    const sidebar = useSidebarStore()
    useProjectsStore().projects = ['a', 'b', 'c', 'd', 'e', 'f'].map((id) => projectItem({ id }))
    sidebar.openMobileDrawer()
    await nextTick()
    await wrapper.get(SHOW_ALL).trigger('click')
    expect(wrapper.findAll('[data-testid^="link-sidebar-project-"]')).toHaveLength(6)

    sidebar.closeMobileDrawer()
    await nextTick()
    sidebar.openMobileDrawer()
    await nextTick()

    expect(wrapper.findAll('[data-testid^="link-sidebar-project-"]')).toHaveLength(3)
  })

  it('asks again for a list that failed when the menu opens', async () => {
    const { loadOnce } = mountProjects({ loaded: false })
    loadOnce.mockClear()

    useSidebarStore().openMobileDrawer()
    await nextTick()

    expect(loadOnce).toHaveBeenCalledTimes(1)
  })
})
