import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { getErrorMessage } from '@/utils/errorMessage'
import { subscriptionApi, type SubscriptionPlan } from '@/services/api/subscriptionApi'
import { useAuthStore } from '@/stores/auth'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { isNativeApp } from '@/services/api/nativeRuntime'
import {
  getStorePrice,
  initNativeIap,
  isNativeIapAvailable,
  purchaseProduct,
  restoreNativePurchases,
  type IapPurchaseOutcome,
} from '@/services/nativeIap'
import { usePlanBenefits } from '@/composables/usePlanBenefits'
import { hasPaidOrAdminLevel, planRank } from '@/utils/accountLevels'
import { formatPlanPrice } from '@/utils/formatPrice'

type PurchaseError = Extract<IapPurchaseOutcome, { status: 'error' }>['code']

interface UseSubscriptionPurchaseOptions {
  /**
   * Invoked after the server-side entitlement may have changed (successful
   * purchase or restore), so the caller can refresh anything it renders from
   * the subscription status.
   */
  onEntitlementChange?: () => Promise<void> | void
}

/** What the person reads when the store purchase did not go through. */
function purchaseErrorKey(code: PurchaseError): string {
  switch (code) {
    case 'impersonating':
      return 'subscription.native.purchaseImpersonating'
    case 'ownership_conflict':
      return 'subscription.native.purchaseConflict'
    case 'not_available':
      return 'subscription.native.purchaseUnavailable'
    default:
      return 'subscription.native.purchaseFailed'
  }
}

/**
 * The plans this channel can buy: the native shell buys a store product, the
 * web a Stripe price. The server already answers per channel; this keeps a
 * newer app right against an older server, which sends one list for both.
 */
function plansForChannel(all: SubscriptionPlan[], native: boolean): SubscriptionPlan[] {
  return all.filter((plan) => Boolean(native ? plan.iapProductId : plan.stripePriceId))
}

/**
 * Shared purchase flow for every surface that sells a plan (the subscription
 * page and the paywall modal).
 *
 * MOBILE-APP SEAM (Epic 5.2 / 5.3): the channel split lives here exactly once.
 * The native shell buys through store IAP with server-side verification and
 * must never reach the Stripe web checkout (Apple 3.1.1 / Google Play); the web
 * keeps the Stripe redirect.
 */
export function useSubscriptionPurchase(options: UseSubscriptionPurchaseOptions = {}) {
  const { t, te } = useI18n()
  const authStore = useAuthStore()
  const dialog = useDialog()
  const { success } = useNotification()
  const { planBenefits, loadAutoReload } = usePlanBenefits()

  const isNative = isNativeApp()

  const plans = ref<SubscriptionPlan[]>([])
  const stripeConfigured = ref(true)
  const loadingPlans = ref(false)
  const isProcessing = ref(false)
  /** Set once the native store catalogue is loaded (native shell only). */
  const storePricesReady = ref(false)

  const currentLevel = computed(() => authStore.user?.level)
  const hasActivePlan = computed(() => hasPaidOrAdminLevel(currentLevel.value))

  async function loadPlans(): Promise<void> {
    loadingPlans.value = true
    try {
      const response = await subscriptionApi.getPlans()
      plans.value = plansForChannel(response.plans, isNative)
      stripeConfigured.value = response.stripeConfigured
      void loadStorePrices(plans.value)
      void loadAutoReload()
    } catch (error) {
      console.error('Failed to load plans:', error)
    } finally {
      loadingPlans.value = false
    }
  }

  /** Fetch the store's localized prices (native shell only, non-blocking). */
  async function loadStorePrices(loadedPlans: SubscriptionPlan[]): Promise<void> {
    if (!isNativeIapAvailable()) return
    const productIds = loadedPlans
      .map((plan) => plan.iapProductId)
      .filter((id): id is string => 'string' === typeof id && '' !== id)
    storePricesReady.value = await initNativeIap(productIds)
  }

  /**
   * Price shown to the user, channel-aware:
   * - Native app: the store's own localized price wins (that is what Apple/Google
   *   actually charge); until the catalogue is loaded, `appPrice` (web price plus
   *   the store-commission markup) is the fallback so the app never advertises
   *   the cheaper web price (anti-steering).
   * - Web: always the plain server-configured `price`.
   */
  function displayPrice(plan: SubscriptionPlan): string {
    if (isNative) {
      if (storePricesReady.value) {
        const storePrice = getStorePrice(plan.iapProductId)
        if (storePrice) return storePrice
      }
      return formatPlanPrice(plan.appPrice, plan.currency)
    }
    return formatPlanPrice(plan.price, plan.currency)
  }

  /**
   * The tier name falls back to what the server sent for a tier this build has
   * no copy for — `t()` would otherwise print the raw key path,
   * e.g. `subscription.plans.studio`, as the card heading.
   */
  function planName(plan: SubscriptionPlan): string {
    const key = `subscription.plans.${plan.id.toLowerCase()}`
    return te(key) ? t(key) : plan.name
  }

  function isCurrentPlan(planId: string): boolean {
    return currentLevel.value === planId
  }

  /**
   * Whether `planId` ranks below the tier the user already has, which the
   * surfaces dim. A tier missing from the level order — a new or custom
   * one from the backend — is deliberately not ranked: it stays fully offered
   * rather than being dimmed away as if it were a downgrade.
   */
  function isLowerPlan(planId: string): boolean {
    if (!currentLevel.value) return false
    const currentIndex = planRank(currentLevel.value)
    const planIndex = planRank(planId)
    if (0 > currentIndex || 0 > planIndex) return false
    return planIndex < currentIndex
  }

  async function selectPlan(planId: string): Promise<void> {
    // MOBILE-APP SEAM (Epic 5.2): never open the Stripe web checkout in the app.
    if (isNative) {
      await startNativePurchase(planId)
      return
    }

    if (!stripeConfigured.value) {
      await dialog.alert({
        title: t('subscription.serviceNotAvailable'),
        message: t('subscription.serviceNotConfigured'),
      })
      return
    }

    isProcessing.value = true
    try {
      const response = await subscriptionApi.createCheckoutSession(planId)
      // Redirect to Stripe Checkout
      window.location.href = response.url
    } catch (error: unknown) {
      console.error('Failed to create checkout session:', error)

      if (
        getErrorMessage(error)?.includes('unavailable') ||
        getErrorMessage(error)?.includes('STRIPE_NOT_CONFIGURED')
      ) {
        await dialog.alert({
          title: t('subscription.serviceNotAvailable'),
          message: t('subscription.serviceNotConfigured'),
        })
      } else {
        await dialog.alert({
          title: t('common.error'),
          message: t('subscription.checkoutFailed'),
        })
      }

      isProcessing.value = false
    }
  }

  /**
   * MOBILE-APP SEAM (Epic 5.3): start a native in-app purchase for the selected
   * tier via the store billing plugin (StoreKit 2 / Play Billing). The purchase
   * is verified server-side (`/api/v1/iap/verify`) before any tier is granted;
   * this never falls back to the web checkout (Apple 3.1.1 / Google Play).
   */
  async function startNativePurchase(planId: string): Promise<void> {
    const plan = plans.value.find((p) => p.id === planId)
    const productId = plan?.iapProductId

    if (!productId || !isNativeIapAvailable()) {
      await dialog.alert({
        title: t('subscription.native.purchaseTitle'),
        message: t('subscription.native.purchaseUnavailable'),
      })
      return
    }

    isProcessing.value = true
    try {
      const outcome = await purchaseProduct(productId)

      switch (outcome.status) {
        case 'granted':
          await refreshEntitlement()
          success(t('subscription.native.purchaseSuccess'))
          break
        case 'pending':
          await dialog.alert({
            title: t('subscription.native.purchaseTitle'),
            message: t('subscription.native.purchasePending'),
          })
          break
        case 'cancelled':
          // The user closed the store sheet — no message needed.
          break
        case 'error':
          await dialog.alert({
            title: t('subscription.native.purchaseTitle'),
            message: t(purchaseErrorKey(outcome.code)),
          })
          break
      }
    } finally {
      isProcessing.value = false
    }
  }

  /**
   * MOBILE-APP SEAM (Epic 9.4): Apple requires a "Restore Purchases" path so a
   * user who reinstalls or switches devices can recover an active subscription.
   * Restored transactions run through the same server-side verification as a
   * fresh purchase; the refreshed server status is the source of truth.
   */
  async function restorePurchases(): Promise<void> {
    isProcessing.value = true
    try {
      const ran = await restoreNativePurchases()
      if (!ran) {
        await dialog.alert({
          title: t('subscription.native.restoreTitle'),
          message: t(
            purchaseErrorKey(authStore.isImpersonating ? 'impersonating' : 'not_available')
          ),
        })
        return
      }

      await refreshEntitlement()
      if (hasActivePlan.value) {
        success(t('subscription.native.restoreDone'))
      } else {
        await dialog.alert({
          title: t('subscription.native.restoreTitle'),
          message: t('subscription.native.restoreNone'),
        })
      }
    } finally {
      isProcessing.value = false
    }
  }

  async function refreshEntitlement(): Promise<void> {
    await Promise.all([
      authStore.refreshUser(),
      options.onEntitlementChange?.() ?? Promise.resolve(),
    ])
  }

  return {
    isNative,
    plans,
    stripeConfigured,
    storePricesReady,
    loadingPlans,
    isProcessing,
    currentLevel,
    hasActivePlan,
    loadPlans,
    displayPrice,
    planName,
    planBenefits,
    isCurrentPlan,
    isLowerPlan,
    selectPlan,
    restorePurchases,
  }
}
