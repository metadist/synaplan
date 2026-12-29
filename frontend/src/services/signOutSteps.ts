/**
 * Steps of a sign-out that reach other parts of the app. A store that
 * `auth.ts` does not load anyway is loaded on demand, so `auth.ts` keeps no
 * static dependency on it (the realtime store would put centrifuge-js on
 * every login screen). Each failure is logged and skipped: the sign-out
 * itself always goes on.
 *
 * The imports below are ones `auth.ts` already has, and they are named: the
 * chat widget inlines the auth store, and a dynamic `import('@/i18n')` would
 * keep the whole barrel, with the map of every namespace, in widget.js.
 */
import { useNotification } from '@/composables/useNotification'
import { i18n, isSupportedLanguage, loadNamespaces } from '@/i18n'
import { useConfigStore } from '@/stores/config'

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

/** Long enough to read: the page changes to the sign-in form under it. */
const UNCONFIRMED_SIGN_OUT_MS = 12000

/**
 * The sign-out did not reach the server (authService's `SignOut`). The page
 * looks signed out either way, so the person is told that the session is
 * still open on the server. It matters most on a computer they share.
 */
export async function warnOfUnconfirmedSignOut(): Promise<void> {
  try {
    // The sign-in views load `auth` themselves; a sign-out from any other page must not show a raw key.
    const locale = String(i18n.global.locale.value)
    if (isSupportedLanguage(locale)) await loadNamespaces(locale, ['auth'])
    useNotification().warning(
      i18n.global.t('auth.signOutUnconfirmed', { name: useConfigStore().branding.name }),
      UNCONFIRMED_SIGN_OUT_MS
    )
  } catch (warnErr) {
    console.warn('Unconfirmed sign-out could not be shown', warnErr)
  }
}
