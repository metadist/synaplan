import { getConfigSync } from '@/services/api/httpClient'
import { isPurchaseAllowed } from '@/services/api/nativeServer'

type RuntimeManagedBy = NonNullable<ReturnType<typeof getConfigSync>['managedBy']>

/** The partner that pays for the signed-in account and sets its plan. */
export interface PlanManager {
  name: string
  /** The partner's own account page, when the partner gave one. */
  accountUrl: string | null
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
 */
export function planManager(): PlanManager | null {
  const managedBy: RuntimeManagedBy | null = getConfigSync().managedBy ?? null
  if (!managedBy) {
    return null
  }
  return { name: managedBy.name, accountUrl: managedBy.accountUrl ?? null }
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
