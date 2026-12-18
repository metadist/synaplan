import type { Page, APIRequestContext } from '@playwright/test'
import { selectors } from '../helpers/selectors'
import { TIMEOUTS, getApiUrl } from '../config/config'
import { CREDENTIALS } from '../config/credentials'

/** Base URL for API requests (backend port). Use this for all /api/* calls. */
function apiBaseUrl(): string {
  return getApiUrl()
}

const KEYCLOAK_URL = process.env.KEYCLOAK_URL || 'http://host.docker.internal:8080'
const KEYCLOAK_REALM = 'synaplan'
const KEYCLOAK_TOKEN_ENDPOINT = `${KEYCLOAK_URL}/realms/${KEYCLOAK_REALM}/protocol/openid-connect/token`

/**
 * Retrieve an OIDC access token via direct access grant (resource owner password).
 * Used for API-only tests that need an OIDC token without browser interaction.
 */
export async function retrieveOidcAccessToken(options: {
  clientId: string
  username: string
  password: string
  grantType?: string
  /** Space separated; the client's default scopes when left out. */
  scope?: string
}): Promise<string> {
  const response = await fetch(KEYCLOAK_TOKEN_ENDPOINT, {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({
      grant_type: options.grantType ?? 'password',
      client_id: options.clientId,
      username: options.username,
      password: options.password,
      ...(options.scope ? { scope: options.scope } : {}),
    }),
  })

  if (!response.ok) {
    const body = await response.text()
    throw new Error(`Failed to retrieve OIDC access token: ${response.status} ${body}`)
  }

  const data = await response.json()
  return data.access_token
}

/**
 * Exchange an OIDC token for a different-audience token via RFC 8693 token exchange.
 */
export async function exchangeOidcToken(options: {
  subjectToken: string
  clientId: string
  clientSecret: string
  audience: string
  subjectTokenType?: string
  grantType?: string
}): Promise<string> {
  const response = await fetch(KEYCLOAK_TOKEN_ENDPOINT, {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({
      grant_type: options.grantType ?? 'urn:ietf:params:oauth:grant-type:token-exchange',
      subject_token: options.subjectToken,
      subject_token_type:
        options.subjectTokenType ?? 'urn:ietf:params:oauth:token-type:access_token',
      audience: options.audience,
      client_id: options.clientId,
      client_secret: options.clientSecret,
    }),
  })

  if (!response.ok) {
    const body = await response.text()
    throw new Error(`Token exchange failed: ${response.status} ${body}`)
  }

  const data = await response.json()
  return data.access_token
}

interface AdminUserSummary {
  id: number
  email: string | null
  emailVerified: boolean
}

interface AdminUsersResponse {
  users?: AdminUserSummary[]
}

/**
 * Create a ready-to-use, email-verified user via the admin provisioning API
 * (POST /api/v1/admin/users). No MailHog roundtrip needed — the user can log
 * in with email/password immediately. Idempotent on (source, external_id),
 * so re-running with the same email is safe.
 */
export async function provisionUser(
  request: APIRequestContext,
  options: {
    email: string
    password: string
    level?: 'NEW' | 'EDU' | 'CORE' | 'PRO' | 'LPRO' | 'TEAM' | 'BUSINESS'
  }
): Promise<void> {
  const headers = await getAuthHeaders(request, CREDENTIALS.getAdminCredentials())
  const response = await request.post(`${apiBaseUrl()}/api/v1/admin/users`, {
    headers,
    data: {
      source: 'e2e',
      external_id: options.email,
      email: options.email,
      password: options.password,
      level: options.level ?? 'NEW',
    },
  })
  if (!response.ok()) {
    const body = await response.text()
    throw new Error(`User provisioning failed for ${options.email}: ${response.status()} ${body}`)
  }
}

/**
 * Open the app as an already-authenticated user (worker storageState from
 * test-setup.ts). Replaces the UI login as the Arrange step for tests that
 * are not themselves about authentication.
 *
 * Waits for the initial GET /api/v1/chats to resolve before returning:
 * interacting earlier races against `ensureValidActiveChat()`, which resets
 * the active-chat selection when the chat list response lands (e.g. a chat
 * created by the test would be deselected again). The slower UI login used
 * to mask this race.
 *
 * Two details carry most of this suite's recorded flakiness, because almost
 * every spec runs through here:
 *
 * 1. The wait must survive a cold stack. This is the first request of the
 *    first test in a worker, against a backend that shares four runner cores
 *    with MariaDB, Qdrant, the stubs and four browsers. STANDARD (10s) was
 *    the single most frequent first-attempt signature
 *    ("page.waitForResponse: Timeout 10000ms exceeded") and it showed up in
 *    navigation, multitask, memories, mcp-config and chats-archive alike —
 *    different specs, one shared wait. VERY_LONG costs nothing once the stack
 *    is warm: waitForResponse returns as soon as the response lands.
 * 2. The predicate must require a usable response. Without `res.ok()` an
 *    expired access cookie satisfies the wait with its 401; the app then
 *    refreshes and re-fetches, and we return into exactly the
 *    `ensureValidActiveChat()` race this helper exists to prevent.
 */
export async function openApp(page: Page): Promise<void> {
  const chatsLoaded = page.waitForResponse(
    (res) =>
      new URL(res.url()).pathname.endsWith('/api/v1/chats') &&
      res.request().method() === 'GET' &&
      res.ok(),
    { timeout: TIMEOUTS.VERY_LONG }
  )
  await page.goto('/')
  await chatsLoaded
  await page.waitForSelector(selectors.chat.textInput, { timeout: TIMEOUTS.STANDARD })
}

/**
 * Sign in through the UI, typically to become somebody else (the admin) than
 * the worker user every context is already signed in as.
 *
 * Drops the existing session first: the sign-in form is a guest-only route, so
 * a context that still carries the worker's cookies is sent to the app and the
 * form never renders. The session hint left in localStorage needs no cleanup —
 * the refresh it triggers fails without the cookies and clears it, and a
 * successful sign-in writes a fresh one.
 */
export async function login(page: Page, credentials?: { user: string; pass: string }) {
  if (process.env.AUTH_METHOD === 'oidc') {
    return loginViaOidcButton(page, credentials)
  }

  const creds = CREDENTIALS.getCredentials(credentials)

  // Leave the current page first so an in-flight authenticated response cannot
  // Set-Cookie after clearCookies and bounce /login (guest-only) away from the
  // form. page.fill would then wait on #email until the whole test timed out.
  await page.goto('about:blank')
  await page.context().clearCookies()
  await page.goto('/login')
  await page.locator(selectors.login.email).waitFor({
    state: 'visible',
    timeout: TIMEOUTS.STANDARD,
  })

  await page.fill(selectors.login.email, creds.user)
  await page.fill(selectors.login.password, creds.pass)
  await page.click(selectors.login.submit)

  try {
    await page.waitForSelector(selectors.chat.textInput, { timeout: TIMEOUTS.VERY_LONG })
  } catch (cause) {
    // Never relabel this as "Login failed" without checking which of the two
    // things went wrong. The sign-in form is a guest-only route, so an
    // app-root URL in the message means the sign-in SUCCEEDED and only the
    // composer had not rendered yet. The old wording claimed the opposite and
    // sent CI investigations at the wrong subsystem — including flakes booked
    // against impersonation that were this wait. The original Playwright error
    // stays attached as `cause` so the failing selector survives in the report.
    const signInFormStillUp = await page.locator(selectors.login.submit).isVisible()
    throw new Error(
      signInFormStillUp
        ? `Sign-in did not complete — still on the sign-in form at ${page.url()}`
        : `Signed in, but the chat composer never rendered at ${page.url()}`,
      { cause }
    )
  }
}

export async function loginViaOidcButton(page: Page, credentials?: { user: string; pass: string }) {
  const user = credentials?.user ?? process.env.OIDC_USER ?? 'testuser@synaplan.com'
  const pass = credentials?.pass ?? process.env.OIDC_PASS ?? 'testpass123'

  await page.goto('/login')
  await page.click(selectors.oidc.keycloakButton)

  // Keycloak login form
  await page.fill(selectors.oidc.keycloakUsername, user)
  await page.fill(selectors.oidc.keycloakPassword, pass)
  await page.click(selectors.oidc.keycloakSubmit)

  // Wait for redirect back + auth
  await page.waitForSelector(selectors.chat.textInput, { timeout: 15_000 })
}

export async function loginViaOidcRedirect(
  page: Page,
  credentials?: { user: string; pass: string }
) {
  const user = credentials?.user ?? process.env.OIDC_USER ?? 'testuser@synaplan.com'
  const pass = credentials?.pass ?? process.env.OIDC_PASS ?? 'testpass123'

  await page.goto('/login')

  // Should auto-redirect to Keycloak - wait for Keycloak login form
  await page.waitForSelector(selectors.oidc.keycloakSubmit, { timeout: 15_000 })

  await page.fill(selectors.oidc.keycloakUsername, user)
  await page.fill(selectors.oidc.keycloakPassword, pass)
  await page.click(selectors.oidc.keycloakSubmit)

  await page.waitForSelector(selectors.chat.textInput, { timeout: 15_000 })
}

/**
 * Login via API and return cookie header string for authenticated requests
 */
export async function loginViaApi(
  request: APIRequestContext,
  credentials?: { user?: string; pass?: string }
): Promise<string> {
  const creds = CREDENTIALS.getCredentials(credentials)

  const response = await request.post(`${apiBaseUrl()}/api/v1/auth/login`, {
    data: {
      email: creds.user,
      password: creds.pass,
    },
  })

  if (!response.ok()) {
    throw new Error(`Login failed with status ${response.status()}`)
  }

  const setCookieHeaders = response.headers()['set-cookie'] || []
  const cookieHeaders = Array.isArray(setCookieHeaders) ? setCookieHeaders : [setCookieHeaders]
  const cookies = cookieHeaders
    .map((header) => {
      const match = header.match(/^([^=]+)=([^;]+)/)
      return match ? `${match[1]}=${match[2]}` : null
    })
    .filter((cookie): cookie is string => cookie !== null)

  return cookies.join('; ')
}

/**
 * Get headers with auth cookie for API requests (e.g. in API-only tests).
 * Calls loginViaApi and returns { Cookie: '...' } for use with request.get/post etc.
 */
export async function getAuthHeaders(
  request: APIRequestContext,
  credentials?: { user?: string; pass?: string }
): Promise<{ Cookie: string }> {
  const cookie = await loginViaApi(request, credentials)
  return { Cookie: cookie }
}

/**
 * Delete user by email via admin API (uses admin credentials for the request)
 */
export async function deleteUser(
  request: APIRequestContext,
  userEmail: string,
  adminCredentials?: { user: string; pass: string }
): Promise<boolean> {
  try {
    const creds = adminCredentials ?? CREDENTIALS.getAdminCredentials()
    const cookieHeader = await loginViaApi(request, creds)
    const usersResponse = await request.get(
      `${apiBaseUrl()}/api/v1/admin/users?search=${encodeURIComponent(userEmail)}`,
      {
        headers: {
          Cookie: cookieHeader,
        },
      }
    )

    if (!usersResponse.ok()) {
      console.warn(`Failed to fetch users: ${usersResponse.status()}`)
      return false
    }

    const usersData: AdminUsersResponse = await usersResponse.json()
    const targetUser = usersData.users?.find((u) => u.email === userEmail)

    if (!targetUser) {
      console.log(`User ${userEmail} not found - may already be deleted`)
      return false
    }

    // Cleanup deletes on purpose, so it confirms the account even when its
    // sign-in manages it (an OIDC account answers 409 MANAGED_ACCOUNT
    // without this header). A local account ignores the header.
    const deleteResponse = await request.delete(
      `${apiBaseUrl()}/api/v1/admin/users/${targetUser.id}`,
      {
        headers: {
          Cookie: cookieHeader,
          'X-Synaplan-Confirm-Managed': String(targetUser.id),
        },
      }
    )

    if (deleteResponse.status() === 200) {
      console.log(`User ${userEmail} successfully deleted`)
      return true
    } else {
      console.warn(`Failed to delete user: ${deleteResponse.status()}`)
      return false
    }
  } catch (error) {
    console.warn(`Error deleting user ${userEmail}:`, error)
    return false
  }
}
