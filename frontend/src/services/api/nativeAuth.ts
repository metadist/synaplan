/**
 * Native (Capacitor) auth-token storage.
 *
 * The web build authenticates via HttpOnly cookies and NEVER touches this
 * module. The native shell runs cross-origin (`capacitor://localhost`) where
 * cookies are unreliable, so it consumes the Bearer access/refresh tokens the
 * backend returns in the login/refresh JSON body (Epic 3) and replays the
 * access token as `Authorization: Bearer`.
 *
 * STORAGE (Epic 7 hardening): tokens are persisted in platform secure storage
 * — iOS Keychain / Android Keystore-backed (AES-GCM) storage via
 * `@aparajita/capacitor-secure-storage`, NOT plain localStorage/preferences.
 *
 * Because secure storage is asynchronous but the HTTP layer attaches the Bearer
 * header synchronously, we keep an in-memory cache as the synchronous source of
 * truth and treat secure storage as the durable backing store:
 *   - `loadNativeTokens()` hydrates the cache at app boot, and again later when
 *     the first read failed (a locked phone).
 *   - reads (`getNative*`/`hasNativeTokens`) are synchronous against the cache.
 *   - writes (`setNativeTokens`/`clearNativeTokens`) update the cache at once
 *     and resolve when secure storage holds the same. A write that fails is
 *     kept in memory and repeated by `saveUnsavedNativeTokens()`.
 *
 * THE SESSION IS THE REFRESH TOKEN. The access token lives five minutes; a
 * missing or stale one is renewed, it never means "signed out".
 *
 * A READ THAT FINDS NOTHING IS NOT ALWAYS "SIGNED OUT". iOS refuses a Keychain
 * read while the phone is locked, and it can start the app in the background
 * then (CarPlay, a notification). The plugin reports that refusal as "no
 * item", not as an error. So "no item" counts only while the app is in front,
 * which a locked phone never is. Behind a lock screen the answer is "cannot
 * tell": `nativeSessionUnknown()` says so, and the auth check reads again
 * when the person opens the app. For the same reason storage is emptied only
 * of tokens this run has seen (`clearNativeTokens()`).
 *
 * A SIGN-OUT OUTLIVES A DELETE THAT FAILED. Secure storage can refuse a
 * delete or never answer it. The delete is repeated while the app runs, but
 * an app that was closed first found the token again at its next start and
 * was signed in again. So a sign-out is written down first, outside secure
 * storage (`SIGNED_OUT_KEY`). While that note stands, nothing in secure
 * storage counts as a session, and the next start deletes what is left.
 */
import { KeychainAccess, SecureStorage } from '@aparajita/capacitor-secure-storage'
import { getNativeApiBaseUrl, isNativeApp } from '@/services/api/nativeRuntime'

/**
 * MOBILE-APP SEAM (Epic 3 §3.0): per-server identity.
 *
 * The native shell can point the app at any Synaplan server (the in-app server
 * switcher lives in `synaplan-apps`). Tokens are stored keyed by the resolved
 * server URL so server A's Bearer token is NEVER read for server B, and
 * switching back to A restores A's session. The server is fixed for the
 * lifetime of a WebView load (changing it reloads the SPA), so the scope is
 * stable here. Default/web resolves to the production server's scope.
 */
function serverScope(): string {
  // djb2 — tiny, synchronous, stable. Not for security, just key namespacing.
  const url = getNativeApiBaseUrl()
  let hash = 5381
  for (let i = 0; i < url.length; i++) {
    hash = ((hash << 5) + hash + url.charCodeAt(i)) | 0
  }
  return (hash >>> 0).toString(36)
}

const ACCESS_TOKEN_KEY = `syn_native_at_${serverScope()}`
const REFRESH_TOKEN_KEY = `syn_native_rt_${serverScope()}`

/**
 * The note of a sign-out whose delete has not reached secure storage yet (see
 * the module docblock). It is no secret, so it lives in the WebView's
 * localStorage, which answers when the Keychain does not. It goes when secure
 * storage holds no refresh token any more, or the one of a new sign-in. If
 * the note itself is lost, the app is where it was without it.
 */
const SIGNED_OUT_KEY = `syn_native_so_${serverScope()}`
const SIGNED_OUT = '1'

export interface NativeTokens {
  accessToken: string
  refreshToken: string
}

/**
 * Shape of the `tokens` object the backend adds to the login/refresh body for
 * native clients. Extra fields (tokenType, expiresIn) are ignored here.
 */
export interface NativeTokenPayload {
  accessToken?: unknown
  refreshToken?: unknown
}

// Synchronous in-memory cache (see module docblock).
let accessToken: string | null = null
let refreshToken: string | null = null

/**
 * What the last read of secure storage said. `unreadable` means it answered
 * with an error for the refresh token, or with "no item" while the app was
 * not in front: a session may be there.
 */
let storage: 'unread' | 'read' | 'unreadable' = 'unread'

/**
 * Writes and deletes run one after another, each with the cache as it is when
 * its turn comes. A delete that is slower than the sign-in after it cannot
 * empty the new session that way.
 */
let writing: Promise<void> = Promise.resolve()

/**
 * A storage call that never answers must not hold up the sign-in or the
 * sign-out that waits for it. After this long the write counts as failed: the
 * app goes on from memory and writes again later.
 */
const WRITE_MS = 5000

/** Keys whose value in secure storage is behind the cache (a failed write or delete). */
const unsaved = new Set<string>()

/** The refresh token was written in this run, with the access option of this build. */
let refreshTokenSavedThisRun = false

/**
 * Hydrate the in-memory cache from secure storage. Must be awaited once at app
 * boot (main.ts) before the first authenticated request so a restarted app
 * restores its session. Safe to call again, and called again while the app
 * holds no session: it never replaces a token that arrived in the meantime (a
 * sign-in is newer than storage), and it never brings back a token whose
 * delete has not reached storage yet (a sign-out is newer too), whether that
 * sign-out happened in this run or, by its note, in an earlier one. No-op on
 * web.
 */
export async function loadNativeTokens(): Promise<void> {
  if (!isNativeApp()) {
    return
  }
  await keepReadableAfterFirstUnlock()
  await writing
  if (memoryIsNewer()) {
    storage = 'read'
    return
  }
  if (signOutNoted()) {
    // The person signed out and storage has not caught up. What it still
    // holds is no session: this start is signed out, behind a lock screen
    // too, and the delete is repeated without making the start wait for it.
    storage = 'read'
    void save(ACCESS_TOKEN_KEY)
    void save(REFRESH_TOKEN_KEY)
    return
  }

  // In front when the read is asked and when it is answered: a read that was
  // asked behind the lock screen says "no item" whenever its answer arrives.
  const inFront = appInFront()
  const [access, refresh] = await Promise.all([
    readSecure(ACCESS_TOKEN_KEY),
    readSecure(REFRESH_TOKEN_KEY),
  ])
  if (memoryIsNewer()) {
    storage = 'read'
    return
  }
  if (refresh.failed || (null === refresh.value && !(inFront && appInFront()))) {
    storage = 'unreadable'
    return
  }

  storage = 'read'
  refreshToken = refresh.value
  // Without its refresh token a stored access token is a leftover, not a session.
  accessToken = null === refresh.value ? null : (accessToken ?? access.value)
}

/** The cache holds a session, or a sign-out that storage has not caught up with. */
function memoryIsNewer(): boolean {
  return null !== refreshToken || unsaved.has(REFRESH_TOKEN_KEY)
}

/** A phone that shows the app is unlocked, so its Keychain answers truthfully. */
function appInFront(): boolean {
  return 'visible' === document.visibilityState
}

/**
 * Keep the access (and optionally refresh) token from a login/refresh body.
 * The cache is updated at once; the promise resolves when secure storage has
 * the tokens too, so a caller that reloads the WebView next can wait for it.
 */
export async function setNativeTokens(
  payload: NativeTokenPayload | null | undefined
): Promise<void> {
  if (!payload) {
    return
  }

  const writes: Promise<void>[] = []
  if ('string' === typeof payload.accessToken && '' !== payload.accessToken) {
    accessToken = payload.accessToken
    writes.push(save(ACCESS_TOKEN_KEY))
  }
  // A refresh answers with the same refresh token. It is written again only
  // when it changed, when its last write failed, or once per run: that one
  // rewrite moves an item stored by an older build to the Keychain option of
  // this one (`keepReadableAfterFirstUnlock`).
  if ('string' === typeof payload.refreshToken && '' !== payload.refreshToken) {
    const changed = refreshToken !== payload.refreshToken
    refreshToken = payload.refreshToken
    storage = 'read'
    if (changed || !refreshTokenSavedThisRun || unsaved.has(REFRESH_TOKEN_KEY)) {
      writes.push(save(REFRESH_TOKEN_KEY))
    }
  }
  await Promise.all(writes)
}

export function getNativeAccessToken(): string | null {
  return accessToken
}

export function getNativeRefreshToken(): string | null {
  return refreshToken
}

/**
 * True when the app holds a session: its refresh token. The access token is
 * not asked, a missing one is renewed from the refresh token.
 */
export function hasNativeTokens(): boolean {
  return null !== refreshToken
}

/**
 * True when secure storage could not be read and no sign-in has happened
 * since: the app cannot tell whether a session is stored. Not "signed out".
 */
export function nativeSessionUnknown(): boolean {
  return isNativeApp() && 'unreadable' === storage && null === refreshToken
}

/**
 * Drop all native tokens (logout / the server ended the session). The cache is
 * empty at once; the promise resolves when secure storage is empty too.
 *
 * Storage is emptied only of what this run has seen. An app that holds nothing
 * (it may have started behind a lock screen, see the module docblock) leaves
 * storage alone: a request that fails there must not delete a session the app
 * never read.
 *
 * The sign-out is noted before the delete is asked for, so an app that is
 * closed in between, or whose delete fails, is not signed in again at its
 * next start.
 */
export async function clearNativeTokens(): Promise<void> {
  const seen = null !== accessToken || null !== refreshToken || unsaved.size > 0
  accessToken = null
  refreshToken = null
  if (!seen) {
    return
  }
  storage = 'read'
  noteSignOut()
  await Promise.all([save(ACCESS_TOKEN_KEY), save(REFRESH_TOKEN_KEY)])
}

/**
 * Repeat the writes and deletes that did not reach secure storage. Called when
 * the app comes back to the foreground: a token that only lives in memory is
 * gone with the next kill, and a token that should be gone would come back.
 */
export async function saveUnsavedNativeTokens(): Promise<void> {
  await Promise.all([...unsaved].map((key) => save(key)))
}

/**
 * Drop native tokens for EVERY server scope, not just the current one.
 *
 * Used exclusively by the deliberate "change server" flow
 * (`NativeServerControl.vue`): a server change must always require a fresh
 * login, even when switching back to a server that was used (and thus has a
 * still-valid stored token) before. `SecureStorage.clear()` wipes every item
 * under the plugin's storage prefix, which this module is the sole user of in
 * this codebase, so it is safe to call unconditionally.
 */
export async function clearAllNativeTokens(): Promise<void> {
  accessToken = null
  refreshToken = null
  storage = 'read'
  unsaved.clear()
  if (!isNativeApp()) {
    return
  }
  noteSignOut()
  writing = writing.then(() =>
    withinTime(
      SecureStorage.clear().then(forgetSignOut, () => {
        // The cache is empty already. The note keeps this server's tokens
        // from being read as a session until a later start has deleted them.
      })
    )
  )
  await writing
}

// ── The sign-out note (see SIGNED_OUT_KEY) ──────────────────────────────────
// localStorage can be switched off or full. Then there is no note, and the
// delete is still repeated for as long as the app runs.

function noteSignOut(): void {
  try {
    localStorage.setItem(SIGNED_OUT_KEY, SIGNED_OUT)
  } catch {
    // No note (see above).
  }
}

function forgetSignOut(): void {
  try {
    localStorage.removeItem(SIGNED_OUT_KEY)
  } catch {
    // A note that stays costs one more delete at the next start.
  }
}

function signOutNoted(): boolean {
  try {
    return SIGNED_OUT === localStorage.getItem(SIGNED_OUT_KEY)
  } catch {
    return false
  }
}

// ── Secure storage helpers (async, native only) ────────────────────────────
// None of them throws into the auth flow: a failed read is reported, a failed
// write or delete is remembered in `unsaved`.

/**
 * iOS only: store the tokens so they can be read once the phone has been
 * unlocked after a restart, on this device only. The plugin's default
 * (`whenUnlocked`) refuses every read while the screen is locked, which is
 * when iOS starts the app for CarPlay or a notification. Items written by an
 * older build keep their option until they are written again, which the
 * first refresh of a run does. A no-op on Android.
 */
async function keepReadableAfterFirstUnlock(): Promise<void> {
  try {
    await SecureStorage.setDefaultKeychainAccess(KeychainAccess.afterFirstUnlockThisDeviceOnly)
  } catch {
    // The plugin's default stays; reads while locked keep failing and are retried.
  }
}

/** Codes of the plugin that mean "there is no usable item", not "ask again". */
const NO_ITEM_CODES = ['missingKey', 'invalidData']

async function readSecure(key: string): Promise<{ value: string | null; failed: boolean }> {
  if (!isNativeApp()) {
    return { value: null, failed: false }
  }
  try {
    const value = await SecureStorage.getItem(key)
    return { value: 'string' === typeof value ? value : null, failed: false }
  } catch (error) {
    const code = (error as { code?: unknown } | null)?.code
    return { value: null, failed: !NO_ITEM_CODES.includes(String(code)) }
  }
}

/** Make secure storage hold what the cache holds for this key, after the writes before it. */
function save(key: string): Promise<void> {
  writing = writing.then(() => withinTime(write(key), () => unsaved.add(key)))
  return writing
}

/** Wait for a storage call, but not for longer than `WRITE_MS`. */
async function withinTime(call: Promise<void>, onGivingUp: () => void = () => {}): Promise<void> {
  let timer: ReturnType<typeof setTimeout> | undefined
  const givingUp = new Promise<void>((resolve) => {
    timer = setTimeout(() => {
      onGivingUp()
      resolve()
    }, WRITE_MS)
  })
  await Promise.race([call, givingUp])
  clearTimeout(timer)
}

async function write(key: string): Promise<void> {
  if (!isNativeApp()) {
    return
  }
  const value = ACCESS_TOKEN_KEY === key ? accessToken : refreshToken
  try {
    if (null === value) {
      await SecureStorage.removeItem(key)
    } else {
      await SecureStorage.setItem(key, value)
      if (REFRESH_TOKEN_KEY === key) {
        refreshTokenSavedThisRun = true
      }
    }
    unsaved.delete(key)
    if (REFRESH_TOKEN_KEY === key && value === refreshToken) {
      // Storage holds what the cache holds: no refresh token of a session
      // that was signed out. A write that was answered late, after the cache
      // changed, proves nothing of the kind.
      forgetSignOut()
    }
  } catch {
    unsaved.add(key)
  }
}
