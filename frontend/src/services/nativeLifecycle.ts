/**
 * Native app-lifecycle handling (Epic 7.2).
 *
 * Mobile OSes freeze a backgrounded WebView: timers pause, the realtime socket
 * can die silently, and the access token may expire while the app is away. When
 * the user returns we therefore:
 *   1. re-validate the session (this transparently refreshes the Bearer token
 *      via httpClient's 401 handling), and
 *   2. nudge an existing realtime connection back to life.
 *
 * To avoid hammering the backend on quick app switches we only run this when the
 * app was backgrounded for at least RESUME_RECHECK_AFTER_MS. Web is unaffected
 * (no Capacitor App plugin, no listener registered).
 */
import { isNativeApp } from '@/services/api/nativeRuntime'
import {
  hasNativeTokens,
  loadNativeTokens,
  saveUnsavedNativeTokens,
} from '@/services/api/nativeAuth'
import { isGuestOnlyAuthRoute } from '@/router/guestOnlyAuth'

const RESUME_RECHECK_AFTER_MS = 30_000

let registered = false
let backgroundedAt: number | null = null

/** Register the resume handler once. No-op on web or if already registered. */
export async function initNativeLifecycle(): Promise<void> {
  if (registered || !isNativeApp()) {
    return
  }
  registered = true

  const { App: CapacitorApp } = await import('@capacitor/app')

  await CapacitorApp.addListener('appStateChange', ({ isActive }) => {
    // A token whose write to secure storage failed lives in memory only and is
    // gone with the next kill. Write it again on the way out and on the way in.
    const saved = saveUnsavedNativeTokens()

    if (!isActive) {
      backgroundedAt = Date.now()
      return
    }
    void saved.then(restoreStoredSession)

    // Only act on a genuine resume after a meaningful time away.
    if (null === backgroundedAt) {
      return
    }
    const awayMs = Date.now() - backgroundedAt
    backgroundedAt = null
    if (awayMs >= RESUME_RECHECK_AFTER_MS) {
      void handleResume()
    }
  })
}

/**
 * An app that iOS started behind a lock screen could not read its Keychain and
 * may look signed out (nativeAuth.ts). In front the phone is unlocked: read
 * again, and when the session is there after all, sign the person in and take
 * them off the sign-in form. Costs one read per return while signed out.
 */
async function restoreStoredSession(): Promise<void> {
  if (hasNativeTokens()) {
    return
  }
  try {
    await loadNativeTokens()
    if (!hasNativeTokens()) {
      return
    }
    const [{ recheckSession }, { default: router }] = await Promise.all([
      import('@/services/sessionRecheck'),
      import('@/router'),
    ])
    if ('signed-in' !== (await recheckSession())) {
      return
    }
    const { name, path, query, hash } = router.currentRoute.value
    if (isGuestOnlyAuthRoute(name)) {
      // The same page again, so the router sends a signed-in person on.
      await router.replace({ path, query, hash, force: true })
    }
  } catch (err) {
    console.error('Session restore on return failed', err)
  }
}

async function handleResume(): Promise<void> {
  // 1) Re-validate the session for authenticated users. refreshUser() hits
  //    /auth/me, which triggers a token refresh on 401 (httpClient) and clears
  //    the user if the session is truly gone.
  try {
    const { useAuthStore } = await import('@/stores/auth')
    const auth = useAuthStore()
    if (auth.isAuthenticated) {
      await auth.refreshUser()
    }
  } catch (err) {
    console.error('Resume session re-check failed', err)
  }

  // 2) Reconnect realtime if it was in use (no-op otherwise).
  try {
    const { useRealtimeStore } = await import('@/stores/realtime')
    await useRealtimeStore().reconnect()
  } catch (err) {
    console.error('Resume realtime reconnect failed', err)
  }
}
