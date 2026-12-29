import type { LocationQuery } from 'vue-router'
import { isSafeRedirectPath } from '@/utils/pendingAuthRedirect'

/**
 * Auth pages that only make sense while signed out. A signed-in visitor who
 * types `/login` (or follows an old bookmark) belongs in the app, not on a
 * second sign-in form.
 */
export const GUEST_ONLY_ROUTE_NAMES = ['login', 'register'] as const

export function isGuestOnlyAuthRoute(routeName: string | symbol | null | undefined): boolean {
  return (
    'string' === typeof routeName &&
    (GUEST_ONLY_ROUTE_NAMES as readonly string[]).includes(routeName)
  )
}

/**
 * Where a signed-in visitor on a guest-only page wanted to go: the page the
 * sign-in form was opened for (`?redirect=`), when it is a path inside the
 * app. They reach that form while signed in when the first session check
 * answered late; the start page would lose the page they asked for.
 */
export function wantedAfterSignIn(query: LocationQuery): string | null {
  const { redirect } = query
  return isSafeRedirectPath(redirect) ? redirect : null
}
