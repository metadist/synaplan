import { beforeEach, describe, expect, it, vi } from 'vitest'
import {
  canBuyPlan,
  canOpenSubscription,
  isPlanManagedByPartner,
  planManager,
} from '@/composables/usePartnerPlan'

const runtime: { managedBy?: unknown } = {}
let purchaseChannel = true
let signedIn = true

vi.mock('@/services/api/httpClient', () => ({ getConfigSync: () => runtime }))
vi.mock('@/services/api/nativeServer', () => ({ isPurchaseAllowed: () => purchaseChannel }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ isAuthenticated: signedIn }) }))

describe('usePartnerPlan', () => {
  beforeEach(() => {
    delete runtime.managedBy
    purchaseChannel = true
    signedIn = true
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
      ownPlan: false,
    })
    expect(isPlanManagedByPartner()).toBe(true)
    expect(canBuyPlan()).toBe(false)
  })

  it('keeps a partner without an account page', () => {
    runtime.managedBy = { name: 'Alpha Schools', accountUrl: null }

    expect(planManager()).toEqual({ name: 'Alpha Schools', accountUrl: null, ownPlan: false })
  })

  it('offers no plan without a purchase channel, partner or not', () => {
    purchaseChannel = false

    expect(canBuyPlan()).toBe(false)
    expect(canOpenSubscription()).toBe(false)
  })

  it('forgets the partner of the last session once nobody is signed in', () => {
    runtime.managedBy = { name: 'Alpha Schools', accountUrl: 'https://portal.alpha.example/' }
    signedIn = false

    expect(planManager()).toBeNull()
    expect(canBuyPlan()).toBe(true)
  })

  it('closes the subscription page for an account whose partner pays', () => {
    runtime.managedBy = { name: 'Alpha Schools', accountUrl: null, ownPlan: false }

    expect(canOpenSubscription()).toBe(false)
  })

  it('keeps the subscription page open while the account holds a plan of its own', () => {
    runtime.managedBy = { name: 'Alpha Schools', accountUrl: null, ownPlan: true }

    expect(planManager()?.ownPlan).toBe(true)
    expect(canOpenSubscription()).toBe(true)
    expect(canBuyPlan()).toBe(false)
  })
})
