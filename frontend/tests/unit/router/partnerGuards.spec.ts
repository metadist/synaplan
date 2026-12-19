import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { RouteLocationNormalized } from 'vue-router'

const getConfigSync = vi.fn()

vi.mock('@/services/api/httpClient', () => ({
  getConfigSync: () => getConfigSync(),
}))

import {
  distributorRouteGuard,
  partnerCustomersRouteGuard,
  salesPartnersRouteGuard,
} from '@/router/partnerGuards'

function route(path: string): RouteLocationNormalized {
  return { path, query: { from: 'mail' }, hash: '#top' } as unknown as RouteLocationNormalized
}

function notFound(...pathMatch: string[]) {
  return { name: 'not-found', params: { pathMatch }, query: { from: 'mail' }, hash: '#top' }
}

const manager = { slug: 'alpha', name: 'Alpha Schools' }

describe('partner route guards', () => {
  beforeEach(() => {
    getConfigSync.mockReset()
  })

  it('opens the registry in Admin only while the feature is on', () => {
    getConfigSync.mockReturnValue({ features: { iamPartners: true } })
    expect(salesPartnersRouteGuard(route('/admin/sales-partners'))).toBe(true)

    getConfigSync.mockReturnValue({ features: { iamPartners: false } })
    expect(salesPartnersRouteGuard(route('/admin/sales-partners'))).toEqual(
      notFound('admin', 'sales-partners')
    )
  })

  it('opens My partners for a distributor only', () => {
    getConfigSync.mockReturnValue({
      features: { iamPartners: true },
      partnerRole: { distributor: true, manager: null },
    })
    expect(distributorRouteGuard(route('/distributor'))).toBe(true)

    getConfigSync.mockReturnValue({
      features: { iamPartners: true },
      partnerRole: { distributor: false, manager },
    })
    expect(distributorRouteGuard(route('/distributor'))).toEqual(notFound('distributor'))
  })

  it('opens My customers for a manager only', () => {
    getConfigSync.mockReturnValue({
      features: { iamPartners: true },
      partnerRole: { distributor: false, manager },
    })
    expect(partnerCustomersRouteGuard(route('/partner/customers'))).toBe(true)

    getConfigSync.mockReturnValue({
      features: { iamPartners: true },
      partnerRole: { distributor: true, manager: null },
    })
    expect(partnerCustomersRouteGuard(route('/partner/customers'))).toEqual(
      notFound('partner', 'customers')
    )
  })

  it('opens both pages for an account that is a distributor and a manager', () => {
    getConfigSync.mockReturnValue({
      features: { iamPartners: true },
      partnerRole: { distributor: true, manager },
    })

    expect(distributorRouteGuard(route('/distributor'))).toBe(true)
    expect(partnerCustomersRouteGuard(route('/partner/customers'))).toBe(true)
  })

  it('keeps a role page closed while the feature is off, whatever the role says', () => {
    getConfigSync.mockReturnValue({
      features: { iamPartners: false },
      partnerRole: { distributor: true, manager },
    })

    expect(distributorRouteGuard(route('/distributor'))).toEqual(notFound('distributor'))
    expect(partnerCustomersRouteGuard(route('/partner/customers'))).toEqual(
      notFound('partner', 'customers')
    )
  })

  it('keeps every page closed for a config that says nothing about partners', () => {
    getConfigSync.mockReturnValue({ features: {} })

    expect(salesPartnersRouteGuard(route('/admin/sales-partners'))).not.toBe(true)
    expect(distributorRouteGuard(route('/distributor'))).not.toBe(true)
    expect(partnerCustomersRouteGuard(route('/partner/customers'))).not.toBe(true)
  })

  it('answers with the not-found page when called without a route', () => {
    getConfigSync.mockReturnValue({ features: {} })

    expect(distributorRouteGuard()).toEqual({
      name: 'not-found',
      params: { pathMatch: ['distributor'] },
      query: undefined,
      hash: undefined,
    })
  })
})
