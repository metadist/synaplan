import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { h } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'

const endPageTour = vi.fn()
const maybeAutoStart = vi.fn()
vi.mock('@/composables/useTour', () => ({
  useTour: () => ({ endPageTour, maybeAutoStart }),
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ isAuthenticated: true }),
}))

vi.mock('@/tours', () => ({
  resolveRouteTourId: (id: string) => id,
}))

import TourHost from '@/components/help/TourHost.vue'

// Every view renders its own MainLayout, so a page change replaces TourHost.
const view = (name: string) => ({ name, render: () => h('main', [h(TourHost)]) })

async function mountAt(path: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/tasks', component: view('TasksView'), meta: { tour: 'tasks' } },
      { path: '/files', component: view('FilesView'), meta: { tour: 'library' } },
      { path: '/locked', component: view('LockedView'), beforeEnter: () => false },
    ],
  })
  await router.push(path)
  await router.isReady()
  const wrapper = mount({ render: () => h(RouterView) }, { global: { plugins: [router] } })
  await flushPromises()
  return { router, wrapper }
}

describe('TourHost', () => {
  beforeEach(() => {
    endPageTour.mockReset()
    maybeAutoStart.mockReset()
  })

  it('starts the tour of the page it opens on', async () => {
    const { wrapper } = await mountAt('/tasks')

    expect(maybeAutoStart).toHaveBeenCalledWith('tasks')
    expect(endPageTour).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('ends the tour when the person leaves its page for another view', async () => {
    const { router, wrapper } = await mountAt('/tasks')

    await router.push('/files')
    await flushPromises()

    expect(endPageTour).toHaveBeenCalledOnce()
    expect(maybeAutoStart).toHaveBeenLastCalledWith('library')
    wrapper.unmount()
  })

  it('keeps the tour when only the query changes, as a tab switch does', async () => {
    const { router, wrapper } = await mountAt('/tasks')

    await router.push('/tasks?tab=runs')
    await flushPromises()

    expect(endPageTour).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('keeps the tour when a guard stops the navigation', async () => {
    const { router, wrapper } = await mountAt('/tasks')

    await router.push('/locked')
    await flushPromises()

    expect(router.currentRoute.value.path).toBe('/tasks')
    expect(endPageTour).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('keeps the tour when a newer navigation replaces one to another page', async () => {
    const { router, wrapper } = await mountAt('/tasks')

    await Promise.all([router.push('/files'), router.push('/tasks?tab=runs')])
    await flushPromises()

    expect(router.currentRoute.value.fullPath).toBe('/tasks?tab=runs')
    expect(endPageTour).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('stops listening once it is gone', async () => {
    const { router, wrapper } = await mountAt('/tasks')
    wrapper.unmount()

    await router.push('/files')
    await flushPromises()

    expect(endPageTour).not.toHaveBeenCalled()
  })
})
