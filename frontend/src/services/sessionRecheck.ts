import { authService, type SessionCheck } from '@/services/authService'
import { useAuthStore } from '@/stores/auth'
import { useConfigStore } from '@/stores/config'

let foundSomeone = false

/**
 * True once a recheck has signed the person in, their config included. The
 * router then has nothing left to wait for, even while the first session
 * check of this page is still on its way (lateSessionCheck.ts).
 */
export function signedInByRecheck(): boolean {
  return foundSomeone
}

/**
 * Ask again who is signed in, after a check that could not reach the server
 * (the reconnect screen, and the app when it returns to the front). While the
 * answer is still "cannot tell" the store stays as it is.
 *
 * The first check loads the config together with the user, and it found
 * nobody. So the config is loaded here, before the store shows the person as
 * signed in: the page that opens on that reads it (the plugins, for one).
 */
export async function recheckSession(): Promise<SessionCheck> {
  const auth = useAuthStore()
  if (auth.isAuthenticated) {
    await auth.refreshUser()
  } else if (await authService.getCurrentUser()) {
    await useConfigStore().reload()
    auth.adoptCurrentSession()
    foundSomeone = true
  }
  return authService.getSessionCheck().value
}
