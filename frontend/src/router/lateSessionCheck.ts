import type { RouteLocationNormalized, RouteLocationRaw, Router } from 'vue-router'
import { authReady, useAuthStore } from '@/stores/auth'
import { signedInByRecheck } from '@/services/sessionRecheck'
import { mayHoldSession } from '@/services/storedSession'
import { resolveReconnect } from '@/router/sessionReconnect'

/** How long a navigation waits for the first session check. */
const FIRST_CHECK_WAIT_MS = 10000

/** A navigation of this page load has waited that long already. */
let waitedOut = false

/**
 * The router's wait for the first session check, which loads the person's
 * config with them. Rejects when the check takes longer than a navigation may
 * wait and nobody is signed in by then.
 *
 * Two answers do not come from the first check. The reconnect screen (or the
 * app on its return to the front) can sign the person in while it is still on
 * its way: that is an answer at once, config included. And whoever is signed
 * in after the full wait (the sign-in form was faster than the check) goes on
 * through the guard as signed in, not back to a screen that asks again.
 *
 * It does not end the moment the store shows a user: the first check sets the
 * user before it has loaded their config, and a page that opened then would
 * read the config of a visitor.
 *
 * The full wait happens once per page load. The navigation it ends in (to the
 * reconnect screen or the sign-in form) asks again, and a second full wait
 * kept the page blank for twice as long.
 */
export function sessionAnswer(waitMs: number = FIRST_CHECK_WAIT_MS): Promise<void> {
  const auth = useAuthStore()
  if (signedInByRecheck() && auth.isAuthenticated) {
    return Promise.resolve()
  }

  return new Promise<void>((resolve, reject) => {
    const timer = setTimeout(
      () => {
        waitedOut = true
        if (auth.isAuthenticated) resolve()
        else reject(new Error('Auth check timeout'))
      },
      waitedOut ? 0 : waitMs
    )
    void authReady.then(() => {
      clearTimeout(timer)
      resolve()
    })
  })
}

/**
 * Where a navigation goes when the first session check has not answered by the
 * time the router stops waiting for it.
 *
 * A check that takes this long is a weak network, not a sign-out. A device
 * that holds a session gets the reconnect screen. Without one, pages that work
 * signed out open, and the rest get the sign-in form, which remembers the page
 * that was asked for.
 */
export interface LateCheck {
  /** The place to go instead. Null: the navigation goes on as asked. */
  target: RouteLocationRaw | null
  /** The target is the sign-in form of a page that needs a session. */
  signIn: boolean
}

/**
 * @param setupGate `release`: the setup wizard is open on an installation that
 *                  does not need it, so the navigation leaves it for the sign-in form.
 */
export function resolveLateCheck(
  to: Pick<RouteLocationNormalized, 'name' | 'meta' | 'fullPath'>,
  setupGate: 'force' | 'release' | null,
  guestChatEnabled: boolean,
  holdsSession: boolean = mayHoldSession()
): LateCheck {
  if ('release' === setupGate) {
    return { target: { name: 'login' }, signIn: false }
  }

  const reconnect = resolveReconnect({ to, authenticated: false, undecided: true, holdsSession })
  if (reconnect) {
    return { target: reconnect, signIn: false }
  }

  // Guest-allowed routes count as protected while the trial is disabled.
  const guestTrialOff = true === to.meta.allowGuest && !guestChatEnabled
  if (to.meta.public || (false === to.meta.requiresAuth && !guestTrialOff)) {
    return { target: null, signIn: false }
  }

  return {
    target: { name: 'login', query: { redirect: to.fullPath, reason: 'auth_timeout' } },
    signIn: true,
  }
}

/**
 * The late check goes on in the background. When it finds a session after all,
 * the person must not be left on the sign-in form: take them to the page they
 * asked for.
 */
export function leaveSignInOnceSignedIn(router: Router, wanted: string): void {
  void authReady.then(() => {
    if (useAuthStore().isAuthenticated && 'login' === router.currentRoute.value.name) {
      void router.replace(wanted)
    }
  })
}
