import type { RouteLocationNormalized, RouteLocationRaw } from 'vue-router'
import { isIamPartnersEnabled } from '@/composables/useIamFeature'
import { isDistributor, isPartnerManager } from '@/composables/usePartnerRole'

/**
 * The three partner pages follow the `/groups` rule: without the flag or the
 * role the page has no data and its API answers 404, so the route is treated
 * as unknown. The navigation already hides the entry; this covers a bookmark
 * or a hand-typed URL. The server checks the role again on every request.
 */
function unknownRoute(to: RouteLocationNormalized | undefined, fallback: string): RouteLocationRaw {
  const path = to?.path.replace(/^\//, '') ?? fallback
  return {
    name: 'not-found',
    params: { pathMatch: path.split('/') },
    query: to?.query,
    hash: to?.hash,
  }
}

/** Admin › Sales partners. The administrator check is the route's `requiresAdmin`. */
export function salesPartnersRouteGuard(to?: RouteLocationNormalized): true | RouteLocationRaw {
  return isIamPartnersEnabled() ? true : unknownRoute(to, 'admin/sales-partners')
}

/** My partners: for a distributor only. */
export function distributorRouteGuard(to?: RouteLocationNormalized): true | RouteLocationRaw {
  return isDistributor() ? true : unknownRoute(to, 'distributor')
}

/** My customers: for the manager of a partner only. */
export function partnerCustomersRouteGuard(to?: RouteLocationNormalized): true | RouteLocationRaw {
  return isPartnerManager() ? true : unknownRoute(to, 'partner/customers')
}
