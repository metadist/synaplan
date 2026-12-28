/**
 * HTTP Client - Cookie-based authentication
 * All requests include credentials for HttpOnly cookies
 */

import { shallowRef } from 'vue'
import { z } from 'zod'
import { GetApiConfigRuntimeConfigResponseSchema } from '@/generated/api-schemas'
import { clearSessionHint } from '@/services/sessionHint'
import { readStoredSession } from '@/services/storedSession'
import { refusalCode } from '@/services/api/refreshVerdict'
import { isNativeApp } from '@/services/api/nativeRuntime'
import { readResponseBody, type ResponseType } from '@/services/api/responseBody'
import {
  getNativeAccessToken,
  getNativeRefreshToken,
  setNativeTokens,
  clearNativeTokens,
} from '@/services/api/nativeAuth'

/**
 * Credentials mode for backend requests.
 *
 * Web runs same-origin and authenticates via HttpOnly cookies → `include`.
 * The native shell runs cross-origin (`capacitor://localhost`) where the
 * backend's wildcard CORS (`Access-Control-Allow-Origin: *`) is incompatible
 * with credentialed requests, and third-party cookies are unreliable in the
 * WebView. Native therefore omits cookies and authenticates via a Bearer token
 * (Epic 3); public endpoints (runtime config, guest trial) work immediately.
 */
function getCredentialsMode(): RequestCredentials {
  return isNativeApp() ? 'omit' : 'include'
}

/**
 * Structured error thrown by httpClient on a non-OK response.
 *
 * Extends `Error` so every existing `catch (err) { if (err instanceof Error)
 * ... }` consumer keeps working unchanged: `.message` is set to the
 * human-readable text the backend chose (preferring `message`, falling back
 * to the legacy `error` code, falling back to the bare HTTP status line).
 *
 * Consumers that want to differentiate between failure modes (e.g. show a
 * specific upgrade CTA for `requires_premium` 403s — issue #883) can narrow
 * with `instanceof ApiError` and inspect `.status`, `.code` and `.details`.
 */
export class ApiError extends Error {
  public readonly name = 'ApiError'

  public constructor(
    public readonly status: number,
    message: string,
    public readonly code?: string,
    public readonly details?: Record<string, unknown>,
    public readonly debug?: string
  ) {
    super(message)
  }
}

// API base URL - lazy initialized on first use
// For admin UI: empty string (same-origin)
// For cross-origin scenarios: full URL could be set
let API_BASE_URL: string | null = null

/**
 * Get API base URL (lazy initialization)
 * Returns empty string for same-origin (admin UI)
 */
function getApiBaseUrl(): string {
  if (API_BASE_URL === null) {
    // For admin UI, API is always same-origin
    // Frontend and backend are served together, so use relative URLs
    API_BASE_URL = ''
  }
  return API_BASE_URL
}

/**
 * Set API base URL (for testing or special deployments)
 */
export function setApiBaseUrl(url: string): void {
  API_BASE_URL = url
}

// Runtime config cache.
//
// Reactive (shallowRef) so every consumer of getConfigSync() — including Vue
// `computed`s such as the usage-taximeter `active` gate — re-evaluates when the
// config finishes loading or is reloaded. Without this, a computed could latch
// onto the pre-load default (e.g. `usageTaximeter.enabled ?? true`) and never
// see the real admin value, making the in-chat toggle appear to do nothing.
// The object is always replaced wholesale (never deep-mutated), so a shallow ref
// tracks exactly the assignments we care about at negligible cost.
type RuntimeConfig = z.infer<typeof GetApiConfigRuntimeConfigResponseSchema>
const runtimeConfigRef = shallowRef<RuntimeConfig | null>(null)
let configPromise: Promise<RuntimeConfig> | null = null
let lastUnavailableProviders: string[] = []
let configEpoch = 0
let activeConfigAbort: AbortController | null = null

/**
 * One attempt may outlive a cold provider probe on the server (cached ~30s).
 * The old 2s abort fired first, the payload was discarded, and every feature
 * gate then read the empty default as "off" for the rest of the page.
 *
 * A second attempt runs only when the first was a timeout or a dropped
 * connection. A 4xx or a schema mismatch cannot change on retry, and three
 * full timeouts would block the first navigation for 24s.
 */
const RUNTIME_CONFIG_ATTEMPTS = 2
const RUNTIME_CONFIG_ATTEMPT_TIMEOUT_MS = 8_000

function runtimeConfigFallback(): RuntimeConfig {
  return {
    recaptcha: {
      enabled: false,
      siteKey: '',
    },
    features: {
      memoryService: false,
      officeConvertEnabled: false,
      documentToolsEnabled: false,
      computeEnabled: false,
      computeWorkspacesEnabled: false,
    },
    googleTag: {
      enabled: false,
      tagId: '',
    },
    marketingNews: {
      enabled: false,
    },
    usageTaximeter: {
      enabled: true,
    },
    build: {
      version: 'unknown',
      ip: 'dev',
    },
  }
}

function isRetriableConfigError(error: unknown): boolean {
  if (!(error instanceof Error)) {
    return false
  }
  // fetch() rejects with TypeError when the connection fails. AbortError is our
  // own timeout. Anything we throw ourselves (HTTP status, Zod) is not retried.
  return error.name === 'AbortError' || error instanceof TypeError
}

async function fetchRuntimeConfigOnce(epoch: number): Promise<RuntimeConfig> {
  const controller = new AbortController()
  activeConfigAbort = controller
  const timeoutId = setTimeout(() => controller.abort(), RUNTIME_CONFIG_ATTEMPT_TIMEOUT_MS)
  try {
    const response = await fetch(`${getApiBaseUrl()}/api/v1/config/runtime`, {
      credentials: getCredentialsMode(),
      signal: controller.signal,
    })

    if (!response.ok) {
      throw new Error(`Failed to load runtime config: ${response.status}`)
    }

    const data = await response.json()
    const validated = GetApiConfigRuntimeConfigResponseSchema.parse(data)
    // A login reload can overlap the anonymous load that was already in flight.
    // The slower one must not publish over the newer payload.
    if (epoch !== configEpoch) {
      return runtimeConfigRef.value ?? runtimeConfigFallback()
    }
    lastUnavailableProviders = Array.isArray(data.unavailableProviders)
      ? data.unavailableProviders
      : []
    runtimeConfigRef.value = validated
    return validated
  } finally {
    clearTimeout(timeoutId)
  }
}

/**
 * Hit the network. A failed attempt is not written into the reactive ref, so
 * gates keep the previous payload (or stay "unknown") instead of flipping
 * every flag off. The next call tries again.
 */
async function requestRuntimeConfig(): Promise<RuntimeConfig> {
  const epoch = ++configEpoch
  activeConfigAbort?.abort()
  activeConfigAbort = null
  let lastError: unknown
  for (let attempt = 0; attempt < RUNTIME_CONFIG_ATTEMPTS; attempt++) {
    if (epoch !== configEpoch) {
      return runtimeConfigRef.value ?? runtimeConfigFallback()
    }
    try {
      return await fetchRuntimeConfigOnce(epoch)
    } catch (error) {
      if (epoch !== configEpoch) {
        return runtimeConfigRef.value ?? runtimeConfigFallback()
      }
      lastError = error
      if (!isRetriableConfigError(error)) {
        break
      }
    }
  }

  if (epoch !== configEpoch) {
    return runtimeConfigRef.value ?? runtimeConfigFallback()
  }
  console.error('Failed to load runtime config', lastError)
  // Do not cache the fallback. A failed load after `app:setup:reset` (backend
  // briefly unreachable) must not permanently hide `setup.wizardRequired`.
  return runtimeConfigRef.value ?? runtimeConfigFallback()
}

function trackConfigRequest(pending: Promise<RuntimeConfig>): Promise<RuntimeConfig> {
  const tracked = pending.finally(() => {
    if (configPromise === tracked) {
      configPromise = null
    }
  })
  configPromise = tracked
  return tracked
}

/**
 * Load runtime configuration from backend API
 * This is separate from the config store to avoid circular dependency
 */
async function loadRuntimeConfig(): Promise<RuntimeConfig> {
  if (runtimeConfigRef.value) {
    return runtimeConfigRef.value
  }

  if (configPromise) {
    return configPromise
  }

  return trackConfigRequest(requestRuntimeConfig())
}

/** Drops the cached payload. Tests use this so one case cannot leak into the next. */
export function clearRuntimeConfigCache(): void {
  configEpoch += 1
  activeConfigAbort?.abort()
  activeConfigAbort = null
  runtimeConfigRef.value = null
  configPromise = null
}

/**
 * Get runtime config (async)
 * Call this before rendering to ensure config is loaded
 */
export async function getConfig(): Promise<RuntimeConfig> {
  return loadRuntimeConfig()
}

/**
 * Reload runtime config (clears cache and fetches fresh data)
 * Call this after login to get user-specific config like plugins
 */
export async function reloadConfig(): Promise<RuntimeConfig> {
  // Keep the live payload until the replacement arrives. Nulling it first made
  // every gate read the empty default for the whole round trip.
  return trackConfigRequest(requestRuntimeConfig())
}

/**
 * Get unavailable AI providers (extracted from last runtime config response)
 */
export function getUnavailableProviders(): string[] {
  return lastUnavailableProviders
}

/**
 * Get runtime config (sync)
 * Returns cached value or default. Call getConfig() first to ensure it's loaded.
 */
export function getConfigSync(): RuntimeConfig {
  return runtimeConfigRef.value ?? runtimeConfigFallback()
}

interface HttpClientOptions<S extends z.Schema | undefined = undefined> extends RequestInit {
  params?: Record<string, string>
  /** Skip auto-refresh on 401 (for auth endpoints) */
  skipAuth?: boolean
  /** Response type to parse. Defaults to 'json' */
  responseType?: ResponseType
  /** Skip retry on 401 (internal use) */
  _isRetry?: boolean
  /** Zod schema for response validation */
  schema?: S
}

// Track if we're currently refreshing
let isRefreshing = false
let refreshPromise: Promise<RefreshResult> | null = null

// --- Auth-mutation lock -----------------------------------------------------
// A deliberate cookie rewrite (login, admin impersonation start/stop) must be
// the last writer of the session cookies. While it runs, the automatic 401 ->
// refresh path must NOT fire its own /auth/refresh: a refresh that still
// carries the PRE-swap cookies either mints a token for the old principal
// (impersonation banner never mounts) or 401s and tears down a login that
// just succeeded. The lock is inert outside those windows.
let authMutationPromise: Promise<void> | null = null
let authMutationResolve: (() => void) | null = null
let authMutationTimer: ReturnType<typeof setTimeout> | null = null
let authMutationDepth = 0

/**
 * Safety net: never let a swap that forgot to release (unexpected throw before
 * `endAuthMutation`, navigation mid-swap) suspend the refresh path forever.
 */
const AUTH_MUTATION_MAX_MS = 15000

/**
 * Open the auth-mutation critical section. While open, `refreshAccessToken`
 * waits for it to close instead of issuing a competing refresh. Reentrant:
 * balanced with `endAuthMutation`.
 */
function beginAuthMutation(): void {
  authMutationDepth++
  if (authMutationPromise) return
  authMutationPromise = new Promise<void>((resolve) => {
    authMutationResolve = resolve
  })
  authMutationTimer = setTimeout(() => {
    console.warn('Auth-mutation lock auto-released after timeout')
    forceReleaseAuthMutation()
  }, AUTH_MUTATION_MAX_MS)
}

/** Close the auth-mutation critical section (balanced with `beginAuthMutation`). */
function endAuthMutation(): void {
  if (authMutationDepth === 0) return
  authMutationDepth--
  if (authMutationDepth > 0) return
  forceReleaseAuthMutation()
}

function forceReleaseAuthMutation(): void {
  authMutationDepth = 0
  if (authMutationTimer) {
    clearTimeout(authMutationTimer)
    authMutationTimer = null
  }
  const resolve = authMutationResolve
  authMutationPromise = null
  authMutationResolve = null
  resolve?.()
}

/**
 * The refresh currently in flight, if any. Callers starting a principal swap
 * await this so an already-running refresh settles BEFORE the swap request is
 * sent, guaranteeing the swap response is the last writer of the session cookie.
 */
function getInFlightRefresh(): Promise<RefreshResult> | null {
  return refreshPromise
}

/** True while login / impersonation holds the cookie-swap lock. */
function isAuthMutationInProgress(): boolean {
  return null !== authMutationPromise
}

/**
 * Await the open auth-mutation critical section, if any. Independent
 * `/auth/refresh` pools (chatApi, authService, legacy apiService)
 * await this before they record an in-flight fetch so they don't fire with
 * pre-swap cookies during an impersonation swap and clobber the new session.
 * Resolves immediately when no swap is in progress. The in-flight promise
 * they expose afterwards is only the fetch itself, so a swap holder can
 * join it without deadlocking on this lock.
 */
async function awaitAuthMutation(): Promise<void> {
  if (authMutationPromise) {
    await authMutationPromise
  }
}

// Track auth failures to prevent redirect loops
let authFailureCount = 0
let lastAuthFailureTime = 0
const AUTH_FAILURE_WINDOW_MS = 5000 // 5 second window
const MAX_AUTH_FAILURES_IN_WINDOW = 2

/**
 * Refresh result - indicates if refresh was successful and if OIDC session expired
 */
interface RefreshResult {
  success: boolean
  oidcSessionExpired?: boolean
  /** True when /auth/refresh failed for a reason that is not "cookie is dead". */
  transient?: boolean
}

/**
 * Check if we're in a potential auth failure loop
 */
function isInAuthFailureLoop(): boolean {
  const now = Date.now()

  // Reset counter if outside window
  if (now - lastAuthFailureTime > AUTH_FAILURE_WINDOW_MS) {
    authFailureCount = 0
  }

  return authFailureCount >= MAX_AUTH_FAILURES_IN_WINDOW
}

/**
 * Record an auth failure for loop detection
 */
function recordAuthFailure(): void {
  const now = Date.now()

  // Reset counter if outside window
  if (now - lastAuthFailureTime > AUTH_FAILURE_WINDOW_MS) {
    authFailureCount = 0
  }

  authFailureCount++
  lastAuthFailureTime = now
}

/**
 * Refresh access token using refresh token cookie.
 * For OIDC users, this refreshes against Keycloak.
 * If Keycloak rejects the refresh (user logged out), returns oidcSessionExpired: true
 *
 * Short-circuits without a network call when no session hint is present
 * (e.g. first visit, incognito, after clearing storage). This prevents the
 * 401 cascade that issue #204 documented on a fresh visit, and makes the
 * refresh path safe to invoke from any code path without leaking misleading
 * "session expired" noise into the console for users who never had a
 * session in the first place.
 */
async function refreshAccessToken(
  options: { bypassMutationLock?: boolean } = {}
): Promise<RefreshResult> {
  // A principal swap (impersonation start/stop) is rewriting the session
  // cookies out-of-band. An automatic refresh triggered by a request still
  // carrying the PRE-swap cookies would clobber the freshly installed cookie,
  // so wait for the swap to finish — then fall through to a REAL refresh
  // against the now-stable cookies.
  //
  // We must NOT short-circuit with a synthetic success here: if the swap
  // failed and this 401 was a genuinely expired token, the caller's retry
  // would 401 again and hit handleAuthFailure(), logging the admin out. A real
  // refresh against the stable post-swap cookies recovers cleanly instead.
  //
  // `bypassMutationLock` lets the swap itself mint a fresh pre-swap token while
  // it holds the lock, without deadlocking by waiting on its own promise.
  if (authMutationPromise && !options.bypassMutationLock) {
    await authMutationPromise
  }

  // Native gates on a stored refresh token (no cookie). Secure storage that
  // cannot be read is "cannot tell", never "signed out". Web tries the
  // refresh cookie unless this browser has written down that nobody is
  // signed in: a missing hint is unknown, and the cookie may still be there.
  const stored = await readStoredSession()
  const native = isNativeApp()
  if ('unknown' === stored && native) return { success: false, transient: true }
  if ('none' === stored) return { success: false }

  if (isRefreshing && refreshPromise) {
    return refreshPromise as Promise<RefreshResult>
  }

  isRefreshing = true
  refreshPromise = (async (): Promise<RefreshResult> => {
    try {
      const sent = native ? getNativeRefreshToken() : null
      const response = await fetch(`${getApiBaseUrl()}/api/v1/auth/refresh`, {
        method: 'POST',
        credentials: getCredentialsMode(),
        // Native has no refresh cookie → send the stored refresh token in the body.
        ...(native
          ? {
              headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify({ refreshToken: sent }),
            }
          : {}),
      })
      // Signed out, or in anew, while this was on its way: the answer belongs to nobody.
      if (native && sent !== getNativeRefreshToken()) {
        return { success: null !== getNativeRefreshToken() }
      }

      if (response.ok) {
        // Reset failure counter on success
        authFailureCount = 0
        if (native) await keepNativeTokens(response, sent)
        return { success: true }
      }

      // Only Synaplan's own refusal ends the session (see refreshVerdict.ts).
      // A restarting backend answers 502/503/504 (or 429), and a proxy, a
      // captive portal or a bot filter answers 403 with a page of its own.
      // None of that is a dead session: keep the hint and the app's tokens
      // and let the caller retry.
      const refusal = await refusalCode(response)
      if (null === refusal) {
        return { success: false, transient: true }
      }

      // The server ended the session - the stored cookie or token is dead.
      // Clear the hint so future visits don't keep retrying against a closed
      // session. Skip during login / impersonation: those flows are about to
      // write (or just wrote) a new hint, and wiping it makes /auth/me look empty.
      if (!isAuthMutationInProgress()) {
        clearSessionHint()
        if (native && sent === getNativeRefreshToken()) {
          await clearNativeTokens()
        }
      }

      // Check if this was an OIDC session expiry (user logged out from Keycloak)
      if ('OIDC_SESSION_EXPIRED' === refusal) {
        return { success: false, oidcSessionExpired: true }
      }

      return { success: false }
    } catch (error) {
      console.error('Token refresh error:', error)
      return { success: false, transient: true }
    } finally {
      isRefreshing = false
      refreshPromise = null
    }
  })()

  return refreshPromise as Promise<RefreshResult>
}

/**
 * The app receives its renewed tokens in the refresh body and keeps them. A
 * missing or non-JSON body must not fail the refresh (web ignores it).
 */
async function keepNativeTokens(response: Response, sent: string | null): Promise<void> {
  try {
    const data = await response.json()
    // Signed out, or in anew, while the body arrived: the tokens belong to nobody.
    if (sent === getNativeRefreshToken()) {
      await setNativeTokens(data?.tokens)
    }
  } catch {
    // The tokens the app holds stay as they are.
  }
}

/**
 * Handle authentication failure - clear state and redirect using router (not full page reload)
 */
async function handleAuthFailure(): Promise<never> {
  if (import.meta.env.DEV) console.debug('Authentication failed - logging out user')

  // Record this failure for loop detection
  recordAuthFailure()

  // Check for loop before redirecting
  if (isInAuthFailureLoop()) {
    console.error('🛑 Auth failure loop detected - not redirecting')
    throw new Error('Authentication failed (loop detected)')
  }

  // Use Vue Router instead of window.location.href to avoid full page reload loops
  // Support subfolder deployments via BASE_URL (from vite.config base option)
  const basePath = import.meta.env.BASE_URL.replace(/\/$/, '')
  const publicAuthPaths = [
    `${basePath}/login`,
    `${basePath}/register`,
    `${basePath}/verify-email`,
    `${basePath}/forgot-password`,
    `${basePath}/reset-password`,
    `${basePath}/logged-out`,
    `${basePath}/setup`,
  ]
  const isOnPublicAuthPage = publicAuthPaths.some((p) => window.location.pathname.startsWith(p))

  // A 401 that started before login / impersonation took the cookie-swap
  // lock must not call logout(): that clears the session hint and the user,
  // so the session the swap just wrote looks logged out. The request that
  // failed simply loses; the swap's own /auth/me settles the real state.
  if (isAuthMutationInProgress()) {
    throw new Error('Authentication required')
  }

  const { useAuthStore } = await import('@/stores/auth')
  const authStore = useAuthStore()

  // Logout handles all user-scoped state cleanup (SSE tokens, chats,
  // memories, feedback, realtime) plus the server-side session teardown.
  // Using silent=true avoids a network call — the session is already dead.
  await authStore.logout(true)

  let sendToSetup = true === getConfigSync().setup?.wizardRequired
  try {
    const { ensureWizardRequired } = await import('@/router/setupGate')
    sendToSetup = await ensureWizardRequired({ fresh: true, probe: true })
  } catch {
    // Keep the runtime-config answer when the dedicated probe cannot run.
  }

  if (sendToSetup) {
    await redirectToSetupWizard()
  } else if (!isOnPublicAuthPage) {
    try {
      const { default: router } = await import('@/router')
      router.push({ name: 'login', query: { reason: 'session_expired' } })
    } catch {
      window.location.href = `${basePath}/login?reason=session_expired`
    }
  }

  // Throw error to stop the request chain
  throw new Error('Authentication required')
}

/**
 * A 503 SETUP_REQUIRED means the backend has closed the whole API because this
 * installation has never had an administrator. Every call except the wizard's own
 * endpoints answers that way, so the only useful reaction is to go to the wizard.
 *
 * Not treated as an auth failure on purpose: there is no session to tear down,
 * and running the logout path would clear the native token store of an app that
 * is merely pointed at a fresh server.
 *
 * Exported because not every call site goes through this client: the guest store
 * talks to the API with a raw `fetch` and would otherwise turn SETUP_REQUIRED
 * into its own "trial unavailable" card — a dead end on the one installation
 * where reaching the wizard matters most.
 */
export async function redirectToSetupWizard(): Promise<void> {
  const basePath = import.meta.env.BASE_URL.replace(/\/$/, '')

  if (window.location.pathname.startsWith(`${basePath}/setup`)) {
    return
  }

  try {
    const { default: router } = await import('@/router')
    await router.push({ name: 'setup' })
  } catch {
    window.location.href = `${basePath}/setup`
  }
}

/** True when a successful response has no body that JSON.parse can consume. */
function isEmptySuccessBody(response: Response): boolean {
  if (response.status === 204 || response.status === 205) {
    return true
  }
  return response.headers?.get('content-length') === '0'
}

// Overload: with schema
async function httpClient<S extends z.Schema>(
  endpoint: string,
  options: HttpClientOptions<S> & { schema: S }
): Promise<z.infer<S>>

// Overload: without schema (legacy)
async function httpClient<T = unknown>(
  endpoint: string,
  options?: HttpClientOptions<undefined>
): Promise<T>

// Implementation
async function httpClient<T = unknown, S extends z.Schema | undefined = undefined>(
  endpoint: string,
  options: HttpClientOptions<S> = {}
): Promise<T | z.infer<NonNullable<S>>> {
  const {
    params,
    skipAuth = false,
    responseType = 'json',
    _isRetry = false,
    schema,
    ...fetchOptions
  } = options

  // Validate schema usage
  if (schema && responseType !== 'json') {
    throw new Error('Schema validation can only be used with responseType: "json"')
  }

  let url = `${getApiBaseUrl()}${endpoint}`

  if (params) {
    const queryString = new URLSearchParams(params).toString()
    url += `?${queryString}`
  }

  const headers: Record<string, string> = {
    ...(options.headers as Record<string, string>),
  }

  // Only set Content-Type for JSON if body is not FormData
  if (!(fetchOptions.body instanceof FormData)) {
    headers['Content-Type'] = 'application/json'
  }

  // Web authenticates via HttpOnly cookies. The native shell is cross-origin
  // and cookie-less, so it replays the stored access token as a Bearer header
  // (the backend's CookieTokenAuthenticator accepts both — Epic 3).
  if (isNativeApp() && !('Authorization' in headers)) {
    const nativeToken = getNativeAccessToken()
    if (nativeToken) {
      headers['Authorization'] = `Bearer ${nativeToken}`
    }
  }

  const response = await fetch(url, {
    ...fetchOptions,
    headers,
    credentials: getCredentialsMode(),
  })

  if (!response.ok) {
    // Handle 401 - try to refresh token
    if (response.status === 401 && !skipAuth && !_isRetry) {
      const refreshResult = await refreshAccessToken()

      // If OIDC session expired (user logged out from Keycloak), immediately logout
      if (refreshResult.oidcSessionExpired) {
        return handleAuthFailure()
      }

      if (refreshResult.success) {
        // Brief delay to allow the refreshed cookie to propagate before retrying.
        // Without this, a rapid retry can reach the server before the new access-token
        // cookie is visible, causing an immediate second 401 that wrongly triggers
        // the auth-failure loop detector (issue #635).
        await new Promise((resolve) => setTimeout(resolve, 100))
        // @ts-expect-error - Recursive call with same types
        return httpClient(endpoint, { ...options, _isRetry: true })
      }

      if (refreshResult.transient) {
        throw new ApiError(503, 'Authentication temporarily unavailable', 'AUTH_TRANSIENT')
      }

      // Refresh failed - logout
      return handleAuthFailure()
    }

    // Already retried or skipAuth - handle as normal error
    if (response.status === 401 && !skipAuth) {
      return handleAuthFailure()
    }

    let errorMessage = `HTTP ${response.status}: ${response.statusText}`
    let errorCode: string | undefined
    let errorDetails: Record<string, unknown> | undefined
    let debugInfo: string | undefined
    try {
      const errorData = await response.json()
      // Prefer the human-readable `message` field when the backend sends a
      // structured `{ error: 'code', message: 'human text', ... }` shape (used
      // by ConfigController premium gate, memory-service unavailable, etc.).
      // Fall back to bare `error` so legacy single-field responses keep their
      // current text. Issue #883: surface "Switching the embedding model
      // requires an active paid subscription..." instead of "requires_premium".
      errorMessage = errorData.message || errorData.error || errorMessage
      if (typeof errorData.error === 'string') {
        errorCode = errorData.error
      }
      // Machine-readable `code` wins when the backend sends both, so callers can
      // switch on SETUP_REQUIRED instead of matching prose.
      if (typeof errorData.code === 'string') {
        errorCode = errorData.code
      }
      if (errorData && typeof errorData === 'object') {
        errorDetails = errorData as Record<string, unknown>
      }
      // Capture debug info if present (only sent to admins by backend)
      debugInfo = errorData.debug
    } catch {
      // Use default error message
    }
    if (response.status === 503 && errorCode === 'SETUP_REQUIRED') {
      await redirectToSetupWizard()
    }

    // Include debug info in error message if present
    const fullMessage = debugInfo ? `${errorMessage}\n[Debug] ${debugInfo}` : errorMessage
    throw new ApiError(response.status, fullMessage, errorCode, errorDetails, debugInfo)
  }

  // 204/205 and Content-Length: 0 have no body. response.json() throws
  // SyntaxError on the empty payload, which turned DELETE /agents/{id} (the
  // only 204 endpoint) into a false "Could not delete" toast. Keep blob/text
  // parsers on the native empty representation instead of returning undefined.
  if (isEmptySuccessBody(response) && responseType === 'json') {
    return undefined as T
  }

  const data = await readResponseBody(response, responseType)

  // Validate with schema if provided
  if (schema && responseType === 'json') {
    try {
      return schema.parse(data) as z.output<NonNullable<S>>
    } catch (error) {
      console.error('Schema validation failed for endpoint:', endpoint)
      if (import.meta.env.DEV) {
        console.error('Response data:', data)
        console.error('Validation error:', error)
      }
      if (error instanceof z.ZodError) {
        const zodError = error
        const errors = zodError.issues || []
        if (import.meta.env.DEV) {
          console.error('Zod errors:', errors)
        }
        throw new Error(
          `Invalid API response format: ${errors.map((e) => `${e.path.join('.')}: ${e.message}`).join(', ')}`,
          { cause: error }
        )
      }
      throw new Error('Invalid API response format', { cause: error })
    }
  }

  return data as T
}

export {
  httpClient,
  getApiBaseUrl,
  refreshAccessToken,
  beginAuthMutation,
  endAuthMutation,
  getInFlightRefresh,
  isAuthMutationInProgress,
  awaitAuthMutation,
}
