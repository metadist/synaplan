/**
 * Steps of a sign-out that reach other stores. Each is loaded on demand, so
 * `auth.ts` keeps no static dependency on them (the realtime store would put
 * centrifuge-js on every login screen), and each failure is logged and
 * skipped: the sign-out itself always goes on.
 */

/**
 * An incognito chat ends with the sign-out. Runs before the teardown starts:
 * the session is deleted while the sign-in still lets the tab ask for it.
 */
export async function endIncognitoSession(): Promise<void> {
  try {
    const { useIncognitoStore } = await import('@/stores/incognito')
    await useIncognitoStore().endSession()
  } catch (incognitoErr) {
    console.warn('Incognito session was not ended during logout', incognitoErr)
  }
}

/**
 * Tear down the realtime client before the server-side session is
 * invalidated. Otherwise the client keeps trying to refresh its connection
 * token with a stale (or absent) auth cookie, generating a noisy reconnect
 * loop until the page reloads.
 */
export async function disconnectRealtime(): Promise<void> {
  try {
    const { useRealtimeStore } = await import('@/stores/realtime')
    await useRealtimeStore().disconnect()
  } catch (realtimeErr) {
    console.warn('Realtime disconnect failed during logout', realtimeErr)
  }
}
