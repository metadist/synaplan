import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import { useChatGates } from '@/composables/useChatGates'
import type { LimitCheckResult } from '@/composables/useLimitCheck'
import type { PaywallReason } from '@/composables/usePaywallPrompt'

const paywall = {
  isPaywallOpen: ref(false),
  paywallReason: ref<PaywallReason>('reminder'),
  shouldRemind: vi.fn(() => true),
  openPaywall: vi.fn((reason: PaywallReason) => {
    paywall.paywallReason.value = reason
    paywall.isPaywallOpen.value = paywall.canSell
    return paywall.canSell
  }),
  closePaywall: vi.fn(() => {
    paywall.isPaywallOpen.value = false
  }),
  canSell: true,
  reasonForLimit: 'free_limit' as PaywallReason | null,
}

vi.mock('@/composables/usePaywallPrompt', () => ({
  usePaywallPrompt: () => paywall,
  paywallReasonForLimit: () => paywall.reasonForLimit,
}))

const limit = (overrides: Partial<LimitCheckResult> = {}): LimitCheckResult => ({
  allowed: false,
  limitType: 'lifetime',
  actionType: 'MESSAGES',
  used: 5,
  limit: 5,
  remaining: 0,
  userLevel: 'NEW',
  phoneVerified: false,
  ...overrides,
})

describe('useChatGates', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    paywall.isPaywallOpen.value = false
    paywall.canSell = true
    paywall.reasonForLimit = 'free_limit'
  })

  it('opens the paywall for a block it can sell and keeps the limit modal shut', () => {
    const gates = useChatGates(() => true)
    gates.showLimitOrPaywall(limit())
    expect(paywall.openPaywall).toHaveBeenCalledWith('free_limit')
    expect(gates.showLimitModal.value).toBe(false)
  })

  it('shows the limit modal when the block is not for the paywall', () => {
    paywall.reasonForLimit = null
    const gates = useChatGates(() => true)
    gates.showLimitOrPaywall(limit({ limitType: 'hourly' }))
    expect(paywall.openPaywall).not.toHaveBeenCalled()
    expect(gates.showLimitModal.value).toBe(true)
    expect(gates.limitData.value?.limitType).toBe('hourly')
  })

  it('falls back to the limit modal when the paywall has nothing to sell', () => {
    const gates = useChatGates(() => true)
    gates.showLimitOrPaywall(limit())
    gates.fallBackFromPaywall()
    expect(paywall.closePaywall).toHaveBeenCalled()
    expect(gates.showLimitModal.value).toBe(true)
  })

  it('falls back to the guest sign-up for a guest limit', () => {
    const gates = useChatGates(() => true)
    paywall.canSell = false
    gates.offerGuestSignup()
    expect(gates.guestSignupOpen.value).toBe(true)
    gates.closeGuestSignup()
    paywall.canSell = true
    gates.offerGuestSignup()
    gates.fallBackFromPaywall()
    expect(gates.guestSignupOpen.value).toBe(true)
    expect(gates.showLimitModal.value).toBe(false)
  })

  it('lets a reminder just go away', () => {
    const gates = useChatGates(() => true)
    gates.maybeRemindAboutUpgrade()
    expect(paywall.openPaywall).toHaveBeenCalledWith('reminder')
    gates.fallBackFromPaywall()
    expect(gates.showLimitModal.value).toBe(false)
    expect(gates.guestSignupOpen.value).toBe(false)
  })

  it('does not remind before the app was used or while throttled', () => {
    useChatGates(() => false).maybeRemindAboutUpgrade()
    paywall.shouldRemind.mockReturnValueOnce(false)
    useChatGates(() => true).maybeRemindAboutUpgrade()
    expect(paywall.openPaywall).not.toHaveBeenCalled()
  })

  it('opens and closes the guest feature hint', () => {
    const gates = useChatGates(() => true)
    gates.openFeatureGate('attach')
    expect(gates.featureGateOpen.value).toBe(true)
    expect(gates.featureGateKey.value).toBe('attach')
    gates.closeFeatureGate()
    expect(gates.featureGateOpen.value).toBe(false)
  })
})
