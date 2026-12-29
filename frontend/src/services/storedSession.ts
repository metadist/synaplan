/**
 * What this device holds of a session, for web and app alike.
 *
 * Web: the HttpOnly refresh cookie is invisible to script, so the session hint
 * stands in for it. App: the refresh token in secure storage.
 *
 * Neither answer is the session itself. They only say whether asking the
 * server is worth a request (`hasStoredSession`) and whether the login form
 * would be the wrong thing to show while the server cannot be asked
 * (`mayHoldSession`).
 */
import { hasSessionHint, sessionRuledOut } from '@/services/sessionHint'
import { isNativeApp } from '@/services/api/nativeRuntime'
import { hasNativeTokens, loadNativeTokens, nativeSessionUnknown } from '@/services/api/nativeAuth'

/** True when a refresh has something to work with. */
export function hasStoredSession(): boolean {
  return isNativeApp() ? hasNativeTokens() : hasSessionHint()
}

/**
 * True when a session is stored, or when this device cannot rule one out.
 *
 * Web: a missing hint is unknown, not "signed out". Safari deletes
 * script-writable storage and keeps the HttpOnly refresh cookie, so the
 * login form is the wrong screen until the server has answered.
 * App: secure storage that could not be read is the same "cannot tell".
 */
export function mayHoldSession(): boolean {
  if (isNativeApp()) {
    return hasNativeTokens() || nativeSessionUnknown()
  }
  return !sessionRuledOut()
}

/** `unknown`: the app's secure storage cannot be read, so nothing is ruled out. */
export type StoredSession = 'held' | 'none' | 'unknown'

/**
 * Look for the stored session before a request that needs one. Secure storage
 * that could not be read at boot (a locked phone) is read again here; while it
 * stays unreadable the answer is "cannot tell", never "signed out".
 */
export async function readStoredSession(): Promise<StoredSession> {
  if (nativeSessionUnknown()) {
    await loadNativeTokens()
    if (nativeSessionUnknown()) {
      return 'unknown'
    }
  }
  if (isNativeApp()) {
    return hasNativeTokens() ? 'held' : 'none'
  }
  if (hasSessionHint()) {
    return 'held'
  }
  // Missing hint: the cookie may still be there. Only a written "nobody is
  // signed in here" skips the refresh.
  return sessionRuledOut() ? 'none' : 'unknown'
}
