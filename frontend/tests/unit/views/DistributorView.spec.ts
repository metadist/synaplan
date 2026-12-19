import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const distributorOverview = vi.fn()

vi.mock('@/services/api/salesPartnersApi', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/salesPartnersApi')>()),
  salesPartnersApi: {
    distributorOverview: (...args: unknown[]) => distributorOverview(...args),
  },
}))

import DistributorView from '@/views/DistributorView.vue'

const overview = {
  partners: [
    { slug: 'alpha', name: 'Alpha Schools', status: 'active', customers: 3, activeCustomers: 2 },
    { slug: 'beta', name: 'Beta Works', status: 'paused', customers: 1, activeCustomers: 0 },
  ],
  totals: { partners: 2, customers: 4, activeCustomers: 2 },
  activeDays: 30,
}

async function mountView() {
  const wrapper = mount(DistributorView, {
    global: {
      stubs: {
        MainLayout: { template: '<div><slot /></div>' },
        RouterLink: { template: '<a><slot /></a>' },
        PageHeader: {
          props: ['title', 'subtitle'],
          template: '<header><h1>{{ title }}</h1><p>{{ subtitle }}</p></header>',
        },
      },
    },
  })
  await flushPromises()
  return wrapper
}

describe('DistributorView', () => {
  beforeEach(() => {
    distributorOverview.mockReset()
  })

  it('shows a spinner while the numbers load', async () => {
    distributorOverview.mockReturnValue(new Promise(() => {}))
    const wrapper = await mountView()

    expect(wrapper.find('[data-testid="distributor-loading"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="table-distributor-partners"]').exists()).toBe(false)
  })

  it('says why the numbers are missing and loads them again on retry', async () => {
    distributorOverview.mockRejectedValueOnce(new Error('offline'))
    const wrapper = await mountView()

    expect(wrapper.get('[data-testid="distributor-error"]').text()).toContain(
      'Your partners could not be loaded.'
    )

    distributorOverview.mockResolvedValue(overview)
    await wrapper.get('[data-testid="btn-distributor-retry"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="table-distributor-partners"]').exists()).toBe(true)
  })

  it('explains an empty list', async () => {
    distributorOverview.mockResolvedValue({
      partners: [],
      totals: { partners: 0, customers: 0, activeCustomers: 0 },
      activeDays: 30,
    })
    const wrapper = await mountView()

    const empty = wrapper.get('[data-testid="distributor-empty"]')
    expect(empty.text()).toContain('No partner is listed under you yet.')
    expect(wrapper.find('[data-testid="distributor-totals"]').exists()).toBe(false)
  })

  it('shows the three totals and one row of numbers per partner', async () => {
    distributorOverview.mockResolvedValue(overview)
    const wrapper = await mountView()

    expect(wrapper.get('h1').text()).toBe('My partners')
    expect(wrapper.get('[data-testid="distributor-total-partners"]').text()).toBe('Partners2')
    expect(wrapper.get('[data-testid="distributor-total-customers"]').text()).toBe('Customers4')
    expect(wrapper.get('[data-testid="distributor-total-active-customers"]').text()).toBe(
      'Active customers2'
    )

    const alpha = wrapper.get('[data-testid="row-distributor-partner-alpha"]')
    expect(alpha.text()).toContain('Alpha Schools')
    expect(alpha.get('[data-testid="pill-partner-status"]').text()).toBe('Active')
    expect(alpha.findAll('td').map((cell) => cell.text())).toEqual(
      expect.arrayContaining(['3', '2'])
    )
    const beta = wrapper.get('[data-testid="row-distributor-partner-beta"]')
    expect(beta.get('[data-testid="pill-partner-status"]').text()).toBe('Paused')
    expect(wrapper.get('[data-testid="distributor-note"]').text()).toBe(
      'An active customer used the account in the last 30 days.'
    )
  })

  it('is numbers only: nothing to press and nothing that leads to an account', async () => {
    distributorOverview.mockResolvedValue(overview)
    const wrapper = await mountView()

    expect(wrapper.findAll('button')).toHaveLength(0)
    expect(wrapper.findAll('a')).toHaveLength(0)
    expect(wrapper.findAll('input, select, textarea')).toHaveLength(0)
    expect(wrapper.text()).not.toContain('@')
  })
})
