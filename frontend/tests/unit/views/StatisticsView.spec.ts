/**
 * The usage page: the budget and its reloads come first, above the usage
 * figures, so a person finds them without another page or another click.
 */
import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import StatisticsView from '@/views/StatisticsView.vue'

const router = vi.hoisted(() => ({ replace: vi.fn(), hash: '' }))

vi.mock('vue-router', () => ({
  useRoute: () => ({ hash: router.hash }),
  useRouter: () => ({ replace: router.replace }),
}))

function mountView() {
  return mount(StatisticsView, {
    global: {
      stubs: {
        MainLayout: { template: '<main><slot /></main>' },
        PageHeader: { template: '<header />' },
        BillingReloadPanel: { template: '<div data-testid="stub-reload-panel" />' },
        UsageStatistics: { template: '<div data-testid="stub-usage" />' },
      },
    },
  })
}

describe('StatisticsView', () => {
  it('shows the budget and its reloads above the usage figures', () => {
    const view = mountView()

    const order = view
      .findAll('[data-testid="section-header"], [data-testid^="stub-"]')
      .map((part) => part.attributes('data-testid'))

    expect(order).toEqual(['section-header', 'stub-reload-panel', 'stub-usage'])
  })

  it('still sends the old chat list address to the chats page', () => {
    router.hash = '#chats'

    mountView()

    expect(router.replace).toHaveBeenCalledWith({ path: '/chats' })
  })
})
