import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { customer } from '../components/sales-partners/fixtures'

const customers = vi.fn()

vi.mock('@/services/api/salesPartnersApi', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/salesPartnersApi')>()),
  salesPartnersApi: {
    customers: (...args: unknown[]) => customers(...args),
  },
}))

import PartnerCustomersView from '@/views/PartnerCustomersView.vue'

function page(overrides: Record<string, unknown> = {}) {
  return {
    partner: { slug: 'alpha', name: 'Alpha Schools', status: 'active' },
    users: [
      customer({ email: 'amy@example.com', name: 'Amy', role: 'manager', lastActive: 1766000000 }),
      customer({ email: 'arno@example.com', name: '', via: 'admin' }),
    ],
    total: 2,
    page: 1,
    perPage: 50,
    ...overrides,
  }
}

async function mountView() {
  const wrapper = mount(PartnerCustomersView, {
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

describe('PartnerCustomersView', () => {
  beforeEach(() => {
    customers.mockReset()
  })

  it('shows a spinner while the list loads', async () => {
    customers.mockReturnValue(new Promise(() => {}))
    const wrapper = await mountView()

    expect(wrapper.find('[data-testid="partner-customers-loading"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="table-partner-people"]').exists()).toBe(false)
  })

  it('says why the list is missing and loads it again on retry', async () => {
    customers.mockRejectedValueOnce(new Error('offline'))
    const wrapper = await mountView()

    expect(wrapper.get('[data-testid="partner-customers-error"]').text()).toContain(
      'Your customers could not be loaded.'
    )

    customers.mockResolvedValue(page())
    await wrapper.get('[data-testid="btn-partner-customers-retry"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="table-partner-people"]').exists()).toBe(true)
  })

  it('names the partner and says the list is read only, also when it is empty', async () => {
    customers.mockResolvedValue(page({ users: [], total: 0 }))
    const wrapper = await mountView()

    expect(wrapper.get('[data-testid="text-partner-name"]').text()).toBe('Alpha Schools')
    expect(wrapper.get('[data-testid="text-partner-customers-read-only"]').text()).toBe(
      'This list is read only. An administrator changes accounts and roles.'
    )
    expect(wrapper.get('[data-testid="partner-customers-empty"]').text()).toContain(
      'This partner has no customers yet.'
    )
    expect(wrapper.find('[data-testid="table-partner-people"]').exists()).toBe(false)
  })

  it('lists each customer with status, door and role', async () => {
    customers.mockResolvedValue(page())
    const wrapper = await mountView()

    expect(customers).toHaveBeenCalledWith(1)
    expect(wrapper.get('h1').text()).toBe('My customers')
    expect(wrapper.get('[data-testid="text-partner-total"]').text()).toBe('Customers: 2')

    const amy = wrapper.get('[data-testid="row-partner-person-0"]')
    expect(amy.text()).toContain('amy@example.com')
    expect(amy.text()).toContain('Amy')
    expect(amy.text()).toContain('Active')
    expect(amy.get('[data-door="oidc"]').text()).toBe('Partner sign-in')
    expect(amy.get('[data-role="manager"]').text()).toBe('Manager')

    const arno = wrapper.get('[data-testid="row-partner-person-1"]')
    expect(arno.get('[data-door="admin"]').text()).toBe('Administrator')
    expect(arno.get('[data-role="customer"]').text()).toBe('Customer')
  })

  it('offers no action on a customer', async () => {
    customers.mockResolvedValue(page())
    const wrapper = await mountView()

    expect(wrapper.findAll('button')).toHaveLength(0)
    expect(wrapper.findAll('a')).toHaveLength(0)
    expect(wrapper.findAll('input, select, textarea')).toHaveLength(0)
    expect(wrapper.text()).not.toContain('Actions')
    expect(wrapper.findAll('th')).toHaveLength(7)
  })

  it('pages through a long list and has no other control', async () => {
    customers.mockResolvedValue(page({ total: 120 }))
    const wrapper = await mountView()

    expect(wrapper.get('[data-testid="text-partner-people-page"]').text()).toBe('Page 1 of 3')
    expect(wrapper.findAll('button').map((button) => button.attributes('data-testid'))).toEqual([
      'btn-partner-people-prev',
      'btn-partner-people-next',
    ])

    customers.mockResolvedValue(page({ total: 120, page: 2 }))
    await wrapper.get('[data-testid="btn-partner-people-next"]').trigger('click')
    await flushPromises()

    expect(customers).toHaveBeenLastCalledWith(2)
    expect(wrapper.get('[data-testid="text-partner-people-page"]').text()).toBe('Page 2 of 3')
  })

  it('shows the last page that holds customers when the list shrank past the asked page', async () => {
    customers.mockResolvedValueOnce(page({ total: 51 }))
    const wrapper = await mountView()

    // A customer left the partner: page 2 is past the end now.
    customers
      .mockResolvedValueOnce(page({ users: [], total: 50, page: 2 }))
      .mockResolvedValueOnce(page({ total: 50 }))
    await wrapper.get('[data-testid="btn-partner-people-next"]').trigger('click')
    await flushPromises()

    expect(customers.mock.calls.map(([at]) => at)).toEqual([1, 2, 1])
    expect(wrapper.find('[data-testid="partner-customers-empty"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="table-partner-people"]').text()).toContain('amy@example.com')
  })
})
