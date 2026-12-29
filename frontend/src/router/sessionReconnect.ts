import type { RouteLocationNormalized, RouteLocationRaw, RouteRecordRaw } from 'vue-router'
import { authService } from '@/services/authService'
import { mayHoldSession } from '@/services/storedSession'

/**
 * A stored session that cannot be checked right now is not a signed-out
 * visitor.
 *
 * The session check has three answers: signed in, signed out, and "cannot
 * tell" (no network, a 5xx, a check that takes longer than the router waits,
 * a Keychain that is locked). For the third one the login form is the wrong
 * screen, and so is the guest chat: the person is signed in and would be asked
 * for a password the server never asked for. They get the reconnect screen,
 * which tries again by itself and goes on to the page they wanted.
 *
 * Public pages (sign-in, sign-up, password reset, shared chats) open as they
 * are: they work without a session, and the sign-in form must stay reachable
 * as the way out.
 */
export const RECONNECT_ROUTE = 'reconnect'

export const reconnectRoutes: RouteRecordRaw[] = [
  {
    path: '/reconnect',
    name: RECONNECT_ROUTE,
    component: () => import('@/views/ReconnectView.vue'),
    meta: {
      requiresAuth: false,
      public: true,
      titleKey: 'pageTitles.reconnect',
      i18n: ['auth'],
    },
  },
]

type Destination = Pick<RouteLocationNormalized, 'name' | 'meta' | 'fullPath'>

interface ReconnectInput {
  to: Destination
  authenticated: boolean
  /** The session check said "cannot tell", or has not answered in time. */
  undecided: boolean
  /** This device holds a session, or cannot rule one out (see storedSession.ts). */
  holdsSession: boolean
}

/** The reconnect screen as a navigation target, or null when the navigation goes on. */
export function resolveReconnect(input: ReconnectInput): RouteLocationRaw | null {
  const { to, authenticated, undecided, holdsSession } = input
  if (authenticated || !undecided || !holdsSession) {
    return null
  }
  if (true === to.meta.public || RECONNECT_ROUTE === to.name) {
    return null
  }

  return { name: RECONNECT_ROUTE, query: { redirect: to.fullPath } }
}

/** `resolveReconnect` for the session check as it stands after it answered. */
export function reconnectIfUnreachable(
  to: Destination,
  authenticated: boolean
): RouteLocationRaw | null {
  return resolveReconnect({
    to,
    authenticated,
    undecided: 'unreachable' === authService.getSessionCheck().value,
    holdsSession: mayHoldSession(),
  })
}
