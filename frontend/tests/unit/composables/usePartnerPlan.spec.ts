import { beforeEach, describe, expect, it, vi } from 'vitest'
import { canBuyPlan, isPlanManagedByPartner, planManager } from '@/composables/usePartnerPlan'

const runtime: { managedBy?: unknown } = {}
let purchaseChannel = true

vi.mock('@/services/api/httpClient', () => ({ getConfigSync: () => runtime }))
vi.mock('@/services/api/nativeServer', () => ({ isPurchaseAllowed: () => purchaseChannel }))

describe('usePartnerPlan', () => {
  beforeEach(() => {
    delete runtime.managedBy
    purchaseChannel = true
  })

  it('knows no partner on a server that sends none, so plans stay on offer', () => {
    expect(planManager()).toBeNull()
    expect(isPlanManagedByPartner()).toBe(false)
    expect(canBuyPlan()).toBe(true)
  })

  it('treats an explicit null like a missing field', () => {
    runtime.managedBy = null

    expect(planManager()).toBeNull()
    expect(canBuyPlan()).toBe(true)
  })

  it('offers no plan to an account whose partner pays', () => {
    runtime.managedBy = { name: 'Alpha Schools', accountUrl: 'https://portal.alpha.example/' }

    expect(planManager()).toEqual({
      name: 'Alpha Schools',
      accountUrl: 'https://portal.alpha.example/',
    })
    expect(isPlanManagedByPartner()).toBe(true)
    expect(canBuyPlan()).toBe(false)
  })

  it('keeps a partner without an account page', () => {
    runtime.managedBy = { name: 'Alpha Schools', accountUrl: null }

    expect(planManager()).toEqual({ name: 'Alpha Schools', accountUrl: null })
  })

  it('offers no plan without a purchase channel, partner or not', () => {
    purchaseChannel = false

    expect(canBuyPlan()).toBe(false)
  })
})
