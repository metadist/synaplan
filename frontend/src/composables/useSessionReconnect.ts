import { onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import type { SessionCheck } from '@/services/authService'
import { recheckSession } from '@/services/sessionRecheck'
import { nativeSessionUnknown } from '@/services/api/nativeAuth'
import { hasStoredSession } from '@/services/storedSession'
import { isSafeRedirectPath } from '@/utils/pendingAuthRedirect'

/** Pause before the next try. The last one repeats. */
const WAITS_MS = [2000, 4000, 8000, 15000, 30000]

/** A try can hang on a dead network. After this long the next one is planned anyway. */
const TRY_MS = 8000

/**
 * Tries with the app in front and its secure storage still unreadable before
 * the sign-in form opens. A locked phone is not in front; storage that stays
 * unreadable there is broken, and signing in again writes it anew.
 */
const STORAGE_TRIES = 3

/** The pauses between tries. `plan()` starts the next one, `stop()` forgets it. */
function retryPauses(run: () => void) {
  let tries = 0
  let timer: ReturnType<typeof setTimeout> | null = null

  function stop(): void {
    if (null !== timer) {
      clearTimeout(timer)
      timer = null
    }
  }

  function plan(): void {
    stop()
    const pause = WAITS_MS[Math.min(tries, WAITS_MS.length - 1)]
    tries++
    timer = setTimeout(run, pause)
  }

  return { plan, stop }
}

/** One try. A check that hangs or throws is "cannot tell". */
async function checkWithin(ms: number): Promise<SessionCheck> {
  try {
    return await Promise.race([
      recheckSession(),
      new Promise<SessionCheck>((resolve) => setTimeout(() => resolve('unreachable'), ms)),
    ])
  } catch {
    return 'unreachable'
  }
}

/**
 * The ways off the reconnect screen: on to the page the person asked for, or
 * to the sign-in form.
 *
 * @param onBackHere The router answered a navigation with this screen again.
 */
function reconnectExits(onBackHere: () => void) {
  const router = useRouter()
  const route = useRoute()
  const here = route.name
  /** On the way to another page. No try starts and no button answers meanwhile. */
  let left = false
  let unmounted = false

  /** The page the person asked for. Never this screen again. */
  function wanted(): string {
    const redirect = route.query.redirect
    if (!isSafeRedirectPath(redirect) || router.resolve(redirect).name === route.name) {
      return '/'
    }
    return redirect
  }

  /**
   * The router may answer a navigation with this screen again (the page asked
   * for still gets no answer about the session). The screen stays mounted
   * then, so it has to go on trying instead of waiting for a page that never
   * opens.
   */
  function backHere(): void {
    if (unmounted || here !== router.currentRoute.value.name) return
    left = false
    onBackHere()
  }

  function leave(to: Parameters<typeof router.replace>[0]): void {
    if (left) return
    left = true
    void router.replace(to).then(backHere, backHere)
  }

  function signIn(sessionEnded = false): void {
    const query: Record<string, string> = {}
    if (cameForAPage()) query.redirect = wanted()
    if (sessionEnded) query.reason = 'session_expired'
    leave({ name: 'login', query })
  }

  /** The router sent the person here from a page, which is kept in the address. */
  function cameForAPage(): boolean {
    return 'string' === typeof route.query.redirect
  }

  function unmount(): void {
    unmounted = true
    left = true
  }

  return { leave, signIn, wanted, cameForAPage, unmount, hasLeft: () => left }
}

/**
 * The reconnect screen's work: ask again who is signed in until the server
 * answers, then go on to the page the person wanted.
 *
 * Tries at once, after each pause, when the browser reports a connection, and
 * when the tab or the app comes back to the front. "Signed in" goes on and
 * "cannot tell" waits for the next try.
 *
 * "Signed out" depends on what this device knew. A session it held was ended
 * by the server: the sign-in form says so. Where it only could not rule a
 * session out (a browser without the hint, secure storage that could not be
 * read), nobody was signed in to begin with: the page asked for opens, and the
 * router gives a visitor what it always does (guest chat, the landing page,
 * the app's welcome page, or the sign-in form).
 */
export function useSessionReconnect() {
  const auth = useAuthStore()

  /** A try is running. */
  const checking = ref(false)
  /** The first try has answered: the screen may say that the connection is missing. */
  const tried = ref(false)
  /** This device holds a session. Without one the screen must not promise that a sign-in is kept. */
  const sessionKnown = ref(hasStoredSession())

  let storageTries = 0
  const pauses = retryPauses(() => void tryNow())
  const exits = reconnectExits(() => pauses.plan())

  function leave(to: Parameters<typeof exits.leave>[0]): void {
    pauses.stop()
    exits.leave(to)
  }

  function signIn(sessionEnded = false): void {
    pauses.stop()
    exits.signIn(sessionEnded)
  }

  async function tryNow(): Promise<void> {
    if (checking.value || exits.hasLeft()) return
    checking.value = true
    pauses.stop()
    // Asked before the check: a "signed out" answer forgets the session it ends.
    const sessionWasKnown = hasStoredSession()
    const check = await checkWithin(TRY_MS)
    checking.value = false
    tried.value = true
    if (exits.hasLeft()) return

    if (auth.isAuthenticated) {
      leave(exits.wanted())
      return
    }
    if ('signed-out' === check) {
      if (sessionWasKnown) {
        // Sent here by the router for a session this device held: the server ended it.
        signIn(exits.cameForAPage())
      } else {
        leave(exits.wanted())
      }
      return
    }
    sessionKnown.value = hasStoredSession()
    if (nativeSessionUnknown() && 'visible' === document.visibilityState) {
      storageTries++
      if (storageTries >= STORAGE_TRIES) {
        signIn()
        return
      }
    }
    pauses.plan()
  }

  function onVisible(): void {
    if ('visible' === document.visibilityState) void tryNow()
  }

  function onOnline(): void {
    void tryNow()
  }

  // A try that outlived its time limit can still sign the person in.
  const stopWatching = watch(
    () => auth.isAuthenticated,
    (signedIn) => {
      if (signedIn) leave(exits.wanted())
    }
  )

  onMounted(() => {
    window.addEventListener('online', onOnline)
    document.addEventListener('visibilitychange', onVisible)
    void tryNow()
  })

  onUnmounted(() => {
    exits.unmount()
    pauses.stop()
    stopWatching()
    window.removeEventListener('online', onOnline)
    document.removeEventListener('visibilitychange', onVisible)
  })

  return { checking, tried, sessionKnown, tryNow, signIn }
}
