import { getConfigSync } from '@/services/api/httpClient'
import { isIamPartnersEnabled } from './useIamFeature'

type RuntimePartnerRole = NonNullable<ReturnType<typeof getConfigSync>['partnerRole']>

/** The partner whose customers the signed-in account may read. */
export type ManagedPartner = NonNullable<RuntimePartnerRole['manager']>

/**
 * What the signed-in account is in the partner hierarchy besides a customer
 * (`partnerRole` of the runtime config). The server leaves both roles empty
 * for an anonymous client and while the registry is off. A role counts only
 * together with the flag, so both rules read the same way as the Admin entry.
 *
 * These only decide what the navigation and the route guards show. Every
 * route behind the pages checks the role again on the server.
 *
 * getConfigSync() reads a reactive ref, so calls inside computed() or template
 * expressions re-evaluate when the runtime config is reloaded after sign-in.
 */
export function isDistributor(): boolean {
  return isIamPartnersEnabled() && getConfigSync().partnerRole?.distributor === true
}

export function managedPartner(): ManagedPartner | null {
  if (!isIamPartnersEnabled()) {
    return null
  }
  return getConfigSync().partnerRole?.manager ?? null
}

export function isPartnerManager(): boolean {
  return managedPartner() !== null
}
