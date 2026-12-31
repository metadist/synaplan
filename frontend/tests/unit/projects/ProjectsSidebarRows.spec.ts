import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { reactive } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import ProjectsSidebarRows from '@/components/projects/ProjectsSidebarRows.vue'
import { useProjectNewsStore } from '@/stores/projectNews'
import { useProjectsStore } from '@/stores/projects'
import { englishI18n, projectItem } from './fixtures'

const route = reactive<{ params: { id?: string } }>({ params: {} })

vi.mock('vue-router', () => ({ useRoute: () => route }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ isAuthenticated: true, user: null }) }))

const ROW = '[data-testid^="link-sidebar-project-"]'
const SHOW_ALL = '[data-testid="btn-sidebar-projects-show-all"]'

/** The rows of an account with these projects, in the order the list gives them. */
function mountRows(names: string[], limit?: number, pinned: string[] = []) {
  useProjectsStore().projects = names.map((name) =>
    projectItem({ id: name.toLowerCase(), name, pinned: pinned.includes(name) })
  )
  return mount(ProjectsSidebarRows, {
    props: { limit },
    global: {
      plugins: [englishI18n()],
      stubs: {
        ProjectRowMenu: true,
        Icon: true,
        RouterLink: { template: '<a><slot /></a>' },
      },
    },
  })
}

describe('ProjectsSidebarRows', () => {
  beforeEach(() => {
    route.params = {}
    localStorage.clear()
    setActivePinia(createPinia())
  })

  it('gives every project its row where no limit is set, as in the sidebar of a computer', () => {
    const wrapper = mountRows(['Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon'])

    expect(wrapper.findAll(ROW)).toHaveLength(5)
    expect(wrapper.find(SHOW_ALL).exists()).toBe(false)
  })

  it('shows the first rows and how many there are, then all of them, then the first again', async () => {
    const wrapper = mountRows(['Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon', 'Zeta'], 3)
    const names = () => wrapper.findAll(ROW).map((row) => row.text())
    const showAll = wrapper.get(SHOW_ALL)

    expect(names()).toEqual(['Alpha', 'Beta', 'Gamma'])
    expect(showAll.text()).toBe('Show all 6 projects')
    expect(showAll.attributes('aria-expanded')).toBe('false')
    expect(showAll.attributes('aria-controls')).toBe(
      wrapper.get('[data-testid="list-sidebar-projects"]').attributes('id')
    )

    await showAll.trigger('click')
    expect(names()).toHaveLength(6)
    expect(showAll.text()).toBe('Show fewer')
    expect(showAll.attributes('aria-expanded')).toBe('true')

    await showAll.trigger('click')
    expect(names()).toEqual(['Alpha', 'Beta', 'Gamma'])
  })

  it('never hides a pinned project', () => {
    const wrapper = mountRows(['Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon', 'Zeta', 'Eta'], 3, [
      'Zeta',
    ])

    expect(wrapper.findAll(ROW).map((row) => row.text())).toEqual([
      'Alpha',
      'Beta',
      'Gamma',
      'Zeta',
    ])
  })

  it('never hides the project on screen, and takes it back out when the page is left', async () => {
    route.params = { id: 'epsilon' }
    const wrapper = mountRows(['Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon', 'Zeta', 'Eta'], 3)
    const names = () => wrapper.findAll(ROW).map((row) => row.text())

    expect(names()).toEqual(['Alpha', 'Beta', 'Gamma', 'Epsilon'])

    route.params = {}
    await wrapper.vm.$nextTick()
    expect(names()).toEqual(['Alpha', 'Beta', 'Gamma'])
  })

  it('shows the whole list where "Show all" would only take the place of the one row it hides', () => {
    const wrapper = mountRows(['Alpha', 'Beta', 'Gamma', 'Delta'], 3)

    expect(wrapper.findAll(ROW)).toHaveLength(4)
    expect(wrapper.find(SHOW_ALL).exists()).toBe(false)
  })

  it('names a pinned project as pinned and says when a row was chosen', async () => {
    const wrapper = mountRows(['Alpha', 'Beta'], undefined, ['Beta'])

    expect(wrapper.findAll('[data-testid="icon-sidebar-project-pinned"]')).toHaveLength(1)
    expect(
      wrapper
        .get('[data-testid="link-sidebar-project-beta"]')
        .get('[data-testid="icon-sidebar-project-pinned"]')
        .attributes('aria-label')
    ).toBe('Pinned')

    await wrapper.get('[data-testid="link-sidebar-project-alpha"]').trigger('click')
    expect(wrapper.emitted('open')).toHaveLength(1)
  })

  it('says whose a project of somebody else is, with a dot until it was opened', () => {
    mountRows(['Alpha'])
    useProjectsStore().projects = [
      projectItem({ id: 'alpha', name: 'Alpha' }),
      projectItem({ id: 'anas', name: 'Kitchen', role: 'member', owner: { id: 7, name: 'Ana' } }),
    ]
    useProjectNewsStore().unopened = new Set(['anas'])
    const wrapper = mount(ProjectsSidebarRows, {
      global: {
        plugins: [englishI18n()],
        stubs: { ProjectRowMenu: true, Icon: true, RouterLink: { template: '<a><slot /></a>' } },
      },
    })
    const own = wrapper.get('[data-testid="link-sidebar-project-alpha"]')
    const theirs = wrapper.get('[data-testid="link-sidebar-project-anas"]')

    expect(own.text()).toBe('Alpha')
    expect(own.find('[data-testid="indicator-sidebar-project-new"]').exists()).toBe(false)
    expect(theirs.text()).toContain('from Ana')
    expect(theirs.find('[data-testid="indicator-sidebar-project-new"]').exists()).toBe(true)
  })
})
