import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'

const getConfigSync = vi.fn()
const route = { path: '/' }

vi.mock('@/services/api/httpClient', () => ({
  getConfigSync: () => getConfigSync(),
}))

vi.mock('vue-router', () => ({ useRoute: () => route }))

import MobileNavRoleLink from '@/components/sidebar/MobileNavRoleLink.vue'

function runtime(distributor: boolean, manager: { slug: string; name: string } | null) {
  getConfigSync.mockReturnValue({
    features: { iamPartners: true },
    partnerRole: { distributor, manager },
  })
}

describe('MobileNavRoleLink', () => {
  beforeEach(() => {
    getConfigSync.mockReset()
    route.path = '/'
  })

  it('renders nothing for an account without the role', () => {
    runtime(false, null)

    const wrapper = mount(MobileNavRoleLink, { props: { linkKey: 'my-partners' } })

    expect(wrapper.find('button').exists()).toBe(false)
  })

  it('shows My partners to a distributor and asks the drawer to open the page', async () => {
    runtime(true, null)

    const wrapper = mount(MobileNavRoleLink, { props: { linkKey: 'my-partners' } })
    const row = wrapper.get('[data-testid="btn-mobile-more-my-partners"]')

    expect(row.text()).toBe('My partners')
    expect(row.attributes('data-nav-active')).toBeUndefined()
    await row.trigger('click')
    expect(wrapper.emitted('open')).toEqual([['/distributor']])
  })

  it('shows My customers to a manager only, marked on its own page', () => {
    runtime(false, { slug: 'alpha', name: 'Alpha Schools' })
    route.path = '/partner/customers'

    const customers = mount(MobileNavRoleLink, { props: { linkKey: 'my-customers' } })
    const partners = mount(MobileNavRoleLink, { props: { linkKey: 'my-partners' } })

    const row = customers.get('[data-testid="btn-mobile-more-my-customers"]')
    expect(row.text()).toBe('My customers')
    expect(row.attributes('data-nav-active')).toBe('true')
    expect(partners.find('button').exists()).toBe(false)
  })
})
