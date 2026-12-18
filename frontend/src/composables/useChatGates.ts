import { ref } from 'vue'
import { useLimitCheck, type LimitCheckResult } from '@/composables/useLimitCheck'
import { paywallReasonForLimit, usePaywallPrompt } from '@/composables/usePaywallPrompt'

/**
 * What stops a message in the chat: a usage limit, the upgrade paywall, the
 * guest sign-up offer, and the hint for a feature a guest cannot use.
 * `ChatGateModals` shows all of them.
 */
export function useChatGates(hasUsedTheApp: () => boolean) {
  const { showLimitModal, limitData, checkAndShowLimit, closeLimitModal } = useLimitCheck()
  const { isPaywallOpen, paywallReason, shouldRemind, openPaywall, closePaywall } =
    usePaywallPrompt()

  /** The block that opened the paywall, kept so the fallback modal can show it. */
  const blockedLimit = ref<LimitCheckResult | null>(null)
  const guestSignupOpen = ref(false)
  const featureGateOpen = ref(false)
  const featureGateKey = ref('general')

  /**
   * A blocked message either opens the upgrade paywall or the plain
   * informational limit modal — `paywallReasonForLimit` owns which block
   * deserves which.
   */
  function showLimitOrPaywall(result: LimitCheckResult): void {
    blockedLimit.value = result
    const reason = paywallReasonForLimit(result)

    if (reason && openPaywall(reason)) {
      return
    }
    checkAndShowLimit(result)
  }

  /**
   * The paywall has nothing to sell (catalogue unreachable, or every tier
   * above this user deactivated). Hand the user back to the modal the paywall
   * replaced so a blocked message still explains itself; a mere reminder just
   * goes away.
   */
  function fallBackFromPaywall(): void {
    const reason = paywallReason.value
    closePaywall()

    if ('guest_limit' === reason) {
      guestSignupOpen.value = true
      return
    }
    if ('reminder' === reason) return
    if (blockedLimit.value) checkAndShowLimit(blockedLimit.value)
    blockedLimit.value = null
  }

  /** A guest used up the free messages. Without a purchase channel the upgrade sheet is not eligible. */
  function offerGuestSignup(): void {
    if (!openPaywall('guest_limit')) {
      guestSignupOpen.value = true
    }
  }

  /**
   * Opportunistic upgrade reminder, throttled to once a day by
   * `usePaywallPrompt`. Skipped in a brand-new session so nothing pops up
   * right after onboarding — the user has to have sent something first.
   */
  function maybeRemindAboutUpgrade(): void {
    if (!hasUsedTheApp() || !shouldRemind()) return
    openPaywall('reminder')
  }

  /** A guest tapped a feature that needs an account. */
  function openFeatureGate(key: string): void {
    featureGateKey.value = key
    featureGateOpen.value = true
  }

  return {
    showLimitModal,
    limitData,
    closeLimitModal,
    isPaywallOpen,
    paywallReason,
    closePaywall,
    guestSignupOpen,
    featureGateOpen,
    featureGateKey,
    showLimitOrPaywall,
    fallBackFromPaywall,
    offerGuestSignup,
    maybeRemindAboutUpgrade,
    openFeatureGate,
    closeGuestSignup: () => {
      guestSignupOpen.value = false
    },
    closeFeatureGate: () => {
      featureGateOpen.value = false
    },
  }
}

export type ChatGates = ReturnType<typeof useChatGates>
