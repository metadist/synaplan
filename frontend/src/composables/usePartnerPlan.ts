import { getConfigSync } from '@/services/api/httpClient'
import { isPurchaseAllowed } from '@/services/api/nativeServer'
import { useAuthStore } from '@/stores/auth'

type RuntimeManagedBy = NonNullable<ReturnType<typeof getConfigSync>['managedBy']>

/** The partner that pays for the signed-in account and sets its plan. */
export interface PlanManager {
  name: string
  /** The partner's own account page, when the partner gave one. */
  accountUrl: string | null
  /** The account still holds a plan it bought itself and must stay able to end it. */
  ownPlan: boolean
}

/**
 * The partner that manages the plan of the signed-in account (`managedBy` of
 * the runtime config). Null for every other account, for an anonymous client
 * and on a server that has no sign-in partner who pays, so a self-hosted
 * install never sees a difference.
 *
 * This only decides what the app offers. The server refuses a plan purchase
 * for such an account on its own (409 MANAGED_BY_PARTNER).
 *
 * getConfigSync() reads a reactive ref, so calls inside computed() or template
 * expressions re-evaluate when the runtime config is reloaded after sign-in.
 * The runtime config can outlive the session it was loaded for (a sign-out in
 * another tab, a revoked session), so nobody is managed while signed out.
 */
export function planManager(): PlanManager | null {
  if (!useAuthStore().isAuthenticated) {
    return null
  }
  const managedBy: RuntimeManagedBy | null = getConfigSync().managedBy ?? null
  if (!managedBy) {
    return null
  }
  return {
    name: managedBy.name,
    accountUrl: managedBy.accountUrl ?? null,
    ownPlan: managedBy.ownPlan === true,
  }
}

export function isPlanManagedByPartner(): boolean {
  return planManager() !== null
}

/**
 * True when the app may offer a plan: the purchase channel exists
 * (`isPurchaseAllowed`) and no partner manages the plan of this account.
 * Buying more usage (the top-up) does not depend on this.
 */
export function canBuyPlan(): boolean {
  return isPurchaseAllowed() && !isPlanManagedByPartner()
}

/**
 * True when the subscription page may open: for everybody who may buy a plan,
 * and for an account whose partner pays while it still holds a plan it bought
 * itself. That person must stay able to manage and end it.
 */
export function canOpenSubscription(): boolean {
  if (!isPurchaseAllowed()) {
    return false
  }
  const manager = planManager()
  return manager === null || manager.ownPlan
}
