import { readFileSync } from 'fs'
import path from 'path'
import { fileURLToPath } from 'url'
import { test, expect, type APIRequestContext, type Page } from '@playwright/test'
import { deleteUser, getAuthHeaders, loginViaOidcButton } from '../helpers/auth'
import { selectors } from '../helpers/selectors'
import { CREDENTIALS } from '../config/credentials'
import { TIMEOUTS, getApiUrl } from '../config/config'

/**
 * Sign-in partners (OIDC_PARTNER_ISSUERS): the realms alpha (listed, a
 * button on /login) and beta (unlisted, reached by its link) of the oidc
 * profile's Keycloak, provisioned by _docker/keycloak/setup.sh and configured
 * in docker-compose.test.yml. Realm gamma is in no stack's configuration.
 */

const __filename = fileURLToPath(import.meta.url)
const __dirname = path.dirname(__filename)

const AUTH = JSON.parse(
  readFileSync(path.join(__dirname, '../../../src/i18n/locales/en/auth.json'), 'utf8')
).auth as Record<string, string>

const PASSWORD = 'testpass123'
const ALICE = { user: 'alice', email: 'alice@alpha.example' }
const BOB = { user: 'bob', email: 'bob@beta.example' }
/** carol's email is the seeded local demo account's. */
const CAROL = { user: 'carol', email: 'demo@synaplan.com' }

const partnerButton = (slug: string) => `[data-testid="btn-social-partner/${slug}"]`

type Me = { id: number; email: string; level: string; isAdmin: boolean }
type AdminUser = {
  id: number
  email: string
  providerId: string
  origin: string
  originRef: string | null
  managed: boolean
  emailVerified: boolean
}

/** What a partner sign-in could change on an account; activity times move on their own. */
const identityOf = (u: AdminUser | null) =>
  u && {
    id: u.id,
    providerId: u.providerId,
    origin: u.origin,
    originRef: u.originRef,
    managed: u.managed,
    emailVerified: u.emailVerified,
  }

async function signInAtKeycloak(page: Page, realm: string, user: string) {
  await expect(page).toHaveURL(new RegExp(`/realms/${realm}/`), { timeout: TIMEOUTS.LONG })
  await page.fill(selectors.oidc.keycloakUsername, user)
  await page.fill(selectors.oidc.keycloakPassword, PASSWORD)
  await page.click(selectors.oidc.keycloakSubmit)
}

/** The account this browser is signed in to, or null when it is signed out. */
async function signedInAs(page: Page): Promise<Me | null> {
  const response = await page.request.get(`${getApiUrl()}/api/v1/auth/me`)
  if (401 === response.status()) return null
  expect(response.ok(), `GET /api/v1/auth/me answered ${response.status()}`).toBeTruthy()
  return ((await response.json()) as { user: Me }).user
}

async function findAccount(request: APIRequestContext, email: string): Promise<AdminUser | null> {
  const headers = await getAuthHeaders(request, CREDENTIALS.getAdminCredentials())
  const response = await request.get(
    `${getApiUrl()}/api/v1/admin/users?search=${encodeURIComponent(email)}`,
    { headers }
  )
  expect(response.ok(), 'admin user search').toBeTruthy()
  const { users } = (await response.json()) as { users?: AdminUser[] }
  return users?.find((u) => u.email === email) ?? null
}

/** Deletes the account of the email, so the journey starts with a first sign-in. */
async function withoutAccount(request: APIRequestContext, email: string) {
  await deleteUser(request, email)
  expect(
    await findAccount(request, email),
    `${email} has no account before the first sign-in`
  ).toBeNull()
}

/** Signed out of Synaplan and of every Keycloak realm, as a new visitor. */
async function startOver(page: Page) {
  await page.goto('about:blank')
  await page.context().clearCookies()
}

test.describe('@ci @oidc Sign-in partners', () => {
  test('alice signs in through the Alpha button, and her second visit opens the same account', async ({
    page,
    request,
  }) => {
    await withoutAccount(request, ALICE.email)

    const first = await test.step('First visit: the Alpha button makes an account', async () => {
      await page.goto('/login')
      const alpha = page.locator(partnerButton('alpha'))
      await expect(alpha).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await expect(alpha).toContainText('Alpha')
      // beta is a partner too, but not listed: no button.
      await expect(page.locator(partnerButton('beta'))).toHaveCount(0)

      await alpha.click()
      await signInAtKeycloak(page, 'alpha', ALICE.user)
      await expect(page.locator(selectors.chat.textInput)).toBeVisible({ timeout: TIMEOUTS.LONG })

      const me = await signedInAs(page)
      expect(me?.email).toBe(ALICE.email)
      expect(me?.isAdmin).toBe(false)
      return me as Me
    })

    await test.step('The account belongs to the partner', async () => {
      const account = await findAccount(request, ALICE.email)
      expect(account?.id).toBe(first.id)
      expect(account?.origin).toBe('partner')
      expect(account?.originRef).toBe('alpha')
    })

    await test.step('Second visit: the same account', async () => {
      await startOver(page)
      expect(await signedInAs(page)).toBeNull()

      await page.goto('/login')
      await page.locator(partnerButton('alpha')).click()
      await signInAtKeycloak(page, 'alpha', ALICE.user)
      await expect(page.locator(selectors.chat.textInput)).toBeVisible({ timeout: TIMEOUTS.LONG })

      const again = await signedInAs(page)
      expect(again?.id).toBe(first.id)
      expect(again?.email).toBe(ALICE.email)
    })
  })

  test("bob signs in through beta's link, and his administrator role gives no admin navigation", async ({
    page,
    request,
  }) => {
    // A new account each run, so the role check covers the account being made.
    await withoutAccount(request, BOB.email)

    await page.goto(`${getApiUrl()}/api/v1/auth/partner/beta/login`)
    await signInAtKeycloak(page, 'beta', BOB.user)
    await expect(page.locator(selectors.chat.textInput)).toBeVisible({ timeout: TIMEOUTS.LONG })

    const me = await signedInAs(page)
    expect(me?.email).toBe(BOB.email)
    expect(me?.isAdmin).toBe(false)
    expect(me?.level).not.toBe('ADMIN')

    const account = await findAccount(request, BOB.email)
    expect(account?.id).toBe(me?.id)
    expect(account?.origin).toBe('partner')
    expect(account?.originRef).toBe('beta')

    await expect(page.locator(selectors.nav.sidebarV2ChatNav)).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })
    await expect(page.locator(selectors.nav.sidebarV2Admin)).toHaveCount(0)

    await page.goto('/admin')
    await expect(page).not.toHaveURL(/\/admin/, { timeout: TIMEOUTS.STANDARD })
    await expect(page.locator(selectors.pages.admin)).toHaveCount(0)
  })

  test('carol, whose email has an account, reads one sentence and is not signed in', async ({
    page,
    request,
  }) => {
    const before = await findAccount(request, CAROL.email)
    expect(before, 'the seeded demo account exists').not.toBeNull()

    await page.goto(`${getApiUrl()}/api/v1/auth/partner/beta/login`)
    await signInAtKeycloak(page, 'beta', CAROL.user)

    await expect(page).toHaveURL(/\/auth\/callback\?.*error_code=oidc_not_authorized/, {
      timeout: TIMEOUTS.LONG,
    })
    await expect(page.getByText(AUTH.oidcNotAuthorized)).toBeVisible()
    // Nothing says that the address has an account.
    await expect(page.getByText(CAROL.email)).toHaveCount(0)
    expect(await signedInAs(page)).toBeNull()

    // The existing account is unchanged.
    expect(identityOf(await findAccount(request, CAROL.email))).toEqual(identityOf(before))
  })

  test('an unknown partner link reads the unavailable sentence', async ({ page }) => {
    await page.goto(`${getApiUrl()}/api/v1/auth/partner/nobody/login`)

    await expect(page).toHaveURL(/\/auth\/callback\?.*error_code=oidc_partner_unavailable/, {
      timeout: TIMEOUTS.STANDARD,
    })
    await expect(page.getByText(AUTH.oidcPartnerUnavailable)).toBeVisible()
    expect(await signedInAs(page)).toBeNull()
  })

  test("testuser still signs in through the main provider's button", async ({ page }) => {
    await loginViaOidcButton(page)

    const me = await signedInAs(page)
    expect(me?.email).toBe(process.env.OIDC_USER ?? 'testuser@synaplan.com')
  })
})
