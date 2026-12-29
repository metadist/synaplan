/**
 * Session Hint - lightweight client-side flag indicating whether the user
 * has ever successfully authenticated in this browser profile.
 *
 * NOT security-sensitive: the cookie-based session is the source of truth.
 * The hint is purely a UX optimization that prevents this cascade of
 * 401 noise on a fresh visit (incognito / cleared storage):
 *
 *     GET  /api/v1/auth/me        → 401
 *     POST /api/v1/auth/refresh   → 401
 *     "Token refresh failed, logging out"
 *     POST /api/v1/auth/logout    → 401
 *     → forced redirect to /login?reason=session_expired
 *
 * Without the hint, ANY API call that gets a 401 (auth/me, SSE token,
 * any protected endpoint) would unconditionally try to refresh — even
 * for users who have never logged in. With the hint, refresh attempts
 * short-circuit immediately when no prior session is known.
 *
 * THE HINT DOES NOT DECIDE THE SESSION. It has three states:
 *   - `1`: a session was seen here (login, getCurrentUser, refresh, OAuth
 *     callback). Refreshes are worth a request.
 *   - `0`: nobody is signed in here. Written on logout (silent or not), when
 *     the server ends the session, and when the server answers the one
 *     question below with "no session". Nothing is asked.
 *   - missing: unknown. Either nobody ever signed in, or the browser deleted
 *     script-writable storage on its own (Safari after seven days without a
 *     visit, privacy modes) and kept the HttpOnly refresh cookie. A page that
 *     starts like this asks `POST /auth/refresh` once
 *     (`authService.getCurrentUser()`) and writes the answer down.
 *
 * A page that has seen its session keeps that in memory, so storage that is
 * emptied under an open tab does not stop the next refresh. A `0` written by
 * another tab (a sign-out there) wins over that memory.
 *
 * Related: https://github.com/metadist/synaplan/issues/204
 */

const SESSION_HINT_KEY = 'sh'
const SEEN = '1'
const RULED_OUT = '0'

/** What this page load knows, for when storage is empty or does not answer. */
let known: typeof SEEN | typeof RULED_OUT | null = null

/** The stored state. `undefined`: storage cannot be read at all. */
function stored(): string | null | undefined {
  try {
    return localStorage.getItem(SESSION_HINT_KEY)
  } catch {
    return undefined
  }
}

function store(state: typeof SEEN | typeof RULED_OUT): void {
  known = state
  try {
    localStorage.setItem(SESSION_HINT_KEY, state)
  } catch {
    // localStorage unavailable (private mode quotas, disabled storage) -
    // graceful degradation: this page load remembers, the next one asks.
  }
}

/**
 * Mark the current browser as having an active (or recently active) session.
 * Subsequent visits will then attempt auth bootstrap; without it we skip
 * the whole refresh dance.
 */
export function setSessionHint(): void {
  store(SEEN)
}

/**
 * Write down that nobody is signed in here. Called on logout and whenever the
 * server refuses a refresh (the cookie is dead — don't pretend the user still
 * has a session, and don't ask again on every page).
 */
export function clearSessionHint(): void {
  store(RULED_OUT)
}

/**
 * True when this browser has seen a session that nothing has ended since.
 * Returns `true` if localStorage is unavailable, so we never accidentally
 * lock a working session out just because storage is sandboxed.
 */
export function hasSessionHint(): boolean {
  const state = stored()
  if (undefined === state) {
    return true
  }
  if (SEEN === state || RULED_OUT === state) {
    return SEEN === state
  }
  return SEEN === known
}

/**
 * True when this browser knows that nobody is signed in: a sign-out, a session
 * the server ended, or a "no session" answer. False when it cannot know
 * (storage that was emptied or never written), which is when asking the
 * server once is worth it.
 */
export function sessionRuledOut(): boolean {
  const state = stored()
  if (SEEN === state || RULED_OUT === state) {
    return RULED_OUT === state
  }
  return undefined !== state && RULED_OUT === known
}
