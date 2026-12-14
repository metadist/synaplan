import { beforeEach, describe, expect, it, vi } from 'vitest'
import { i18n } from '@/i18n'

/**
 * Each channel lists the plans it can buy: the native shell a store product,
 * the web a Stripe price.
 *
 * The server answers per channel. An older server sends one list for both,
 * so the composable keeps the plans of its own channel too: a newer app
 * against an older server lists no plan a tap could not buy, and registers
 * only store products with the store.
 */

const session = vi.hoisted(() => ({ native: false }))
const getPlans = vi.hoisted(() => vi.fn())
const initNativeIap = vi.hoisted(() => vi.fn())

vi.mock('@/services/api/subscriptionApi', () => ({
  subscriptionApi: { getPlans, getReload: vi.fn() },
}))

vi.mock('@/services/api/nativeRuntime', () => ({
  isNativeApp: () => session.native,
}))

vi.mock('@/services/nativeIap', () => ({
  getStorePrice: () => null,
  initNativeIap,
  isNativeIapAvailable: () => session.native,
  purchaseProduct: vi.fn(),
  restoreNativePurchases: vi.fn(),
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ user: null, refreshUser: vi.fn() }),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ alert: vi.fn() }),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn() }),
}))

// The composable reads `useI18n()`, which needs a component around it. The
// global instance stands in: it is the one every component gets.
vi.mock('vue-i18n', async (importOriginal) => {
  const actual = await importOriginal<typeof import('vue-i18n')>()
  return { ...actual, useI18n: () => i18n.global }
})

import { useSubscriptionPurchase } from '@/composables/useSubscriptionPurchase'

function plan(id: string, stripePriceId: string | null, iapProductId: string | null) {
  return {
    id,
    name: id,
    seat: false,
    stripePriceId,
    iapProductId,
    price: 10,
    appPrice: 12.99,
    currency: 'EUR',
    interval: 'month',
    features: ['from the server'],
  }
}

/** One list for both channels, as a server before the per-channel answer sends it. */
const BOTH_CHANNELS = [
  plan('EDU', 'price_test_edu', null),
  plan('LPRO', null, 'store_test_pro'),
  plan('TEAM', 'price_test_team', 'store_test_team'),
  plan('BUSINESS', 'price_test_business', null),
]

describe('useSubscriptionPurchase: the plans of the channel', () => {
  beforeEach(() => {
    session.native = false
    getPlans.mockReset().mockResolvedValue({
      plans: BOTH_CHANNELS,
      stripeConfigured: true,
      iapConfigured: true,
    })
    initNativeIap.mockReset().mockResolvedValue(true)
  })

  it('keeps the plans with a store product in the native shell', async () => {
    session.native = true
    const { plans, loadPlans } = useSubscriptionPurchase()

    await loadPlans()

    expect(plans.value.map((entry) => entry.id)).toEqual(['LPRO', 'TEAM'])
    expect(initNativeIap).toHaveBeenCalledWith(['store_test_pro', 'store_test_team'])
  })

  it('keeps the plans with a Stripe price on the web', async () => {
    const { plans, loadPlans } = useSubscriptionPurchase()

    await loadPlans()

    expect(plans.value.map((entry) => entry.id)).toEqual(['EDU', 'TEAM', 'BUSINESS'])
    expect(initNativeIap).not.toHaveBeenCalled()
  })
})
