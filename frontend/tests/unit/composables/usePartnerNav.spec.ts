import { beforeEach, describe, expect, it, vi } from 'vitest'

const getConfigSync = vi.fn()

vi.mock('@/services/api/httpClient', () => ({
  getConfigSync: () => getConfigSync(),
}))

import { isIamPartnersEnabled } from '@/composables/useIamFeature'
import { partnerRoleLinks, salesPartnerNavEntries } from '@/composables/usePartnerNav'
import { isDistributor, isPartnerManager, managedPartner } from '@/composables/usePartnerRole'

const manager = { slug: 'alpha', name: 'Alpha Schools' }
const label = (key: string) => key

function runtime(iamPartners: boolean, distributor: boolean, managed: typeof manager | null) {
  getConfigSync.mockReturnValue({
    features: { iamPartners },
    partnerRole: { distributor, manager: managed },
  })
}

describe('partner roles from the runtime config', () => {
  beforeEach(() => {
    getConfigSync.mockReset()
  })

  it('has no role when the config says nothing', () => {
    getConfigSync.mockReturnValue({ features: {} })

    expect(isIamPartnersEnabled()).toBe(false)
    expect(isDistributor()).toBe(false)
    expect(isPartnerManager()).toBe(false)
    expect(managedPartner()).toBeNull()
  })

  it('reads a distributor and a manager', () => {
    runtime(true, true, manager)

    expect(isIamPartnersEnabled()).toBe(true)
    expect(isDistributor()).toBe(true)
    expect(isPartnerManager()).toBe(true)
    expect(managedPartner()).toEqual(manager)
  })

  it('counts a role only while the feature is on', () => {
    runtime(false, true, manager)

    expect(isDistributor()).toBe(false)
    expect(isPartnerManager()).toBe(false)
    expect(managedPartner()).toBeNull()
  })
})

describe('partner navigation entries', () => {
  beforeEach(() => {
    getConfigSync.mockReset()
  })

  it('lists Sales partners in Admin only while the feature is on', () => {
    runtime(true, false, null)
    expect(salesPartnerNavEntries('Sales partners')).toMatchObject([
      { key: 'admin-sales-partners', path: '/admin/sales-partners', label: 'Sales partners' },
    ])

    runtime(false, false, null)
    expect(salesPartnerNavEntries('Sales partners')).toEqual([])
  })

  it('gives a distributor My partners and nothing else', () => {
    runtime(true, true, null)

    expect(partnerRoleLinks(label)).toMatchObject([
      { key: 'my-partners', path: '/distributor', label: 'nav.myPartners' },
    ])
  })

  it('gives a manager My customers and nothing else', () => {
    runtime(true, false, manager)

    expect(partnerRoleLinks(label)).toMatchObject([
      { key: 'my-customers', path: '/partner/customers', label: 'nav.myCustomers' },
    ])
  })

  it('gives an account with both roles both entries', () => {
    runtime(true, true, manager)

    expect(partnerRoleLinks(label).map((link) => link.key)).toEqual(['my-partners', 'my-customers'])
  })

  it('gives an account without a role no entry', () => {
    runtime(true, false, null)
    expect(partnerRoleLinks(label)).toEqual([])
  })

  it('gives no entry while the feature is off', () => {
    runtime(false, true, manager)
    expect(partnerRoleLinks(label)).toEqual([])
  })
})
