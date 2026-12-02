import { createServer } from 'node:http'
import type { AddressInfo } from 'node:net'
import { request as playwrightRequest, type APIRequestContext } from '@playwright/test'
import { test, expect, LOGGED_OUT, type Page } from '../test-setup'
import { loginViaApi } from '../helpers/auth'
import { selectors } from '../helpers/selectors'
import { CREDENTIALS } from '../config/credentials'
import { TIMEOUTS, getApiUrl } from '../config/config'

/**
 * /connect/desktop — the page Synaplan Desktop opens to connect a computer.
 *
 * The spec plays the app: it waits on a loopback port the way the app does,
 * opens the page with that port and a state, and exchanges the pairing code
 * the page hands over. A paid account connects; a free account on an install
 * that sells plans is led to the plans and continues once it has one; a
 * visitor signs in and comes back; a link the app did not make is refused.
 *
 * Deterministic and provider-free (@ci). Every device and account it makes is
 * removed again.
 */
const STATE = 'e2eDesktopConnect_0123456789-abcdefghijklmnop'
const COMPUTER = 'E2E Box'

interface AppStandIn {
  port: number
  /** The callback the browser made, once it arrives. */
  callback: Promise<URL>
  close: () => Promise<void>
}

/** What Synaplan Desktop does while it waits: answer `/callback` on loopback. */
async function startAppStandIn(): Promise<AppStandIn> {
  let arrived!: (url: URL) => void
  const callback = new Promise<URL>((resolve) => {
    arrived = resolve
  })
  const server = createServer((req, res) => {
    const url = new URL(req.url ?? '/', 'http://127.0.0.1')
    if (url.pathname !== '/callback') {
      res.writeHead(404).end()
      return
    }
    res.writeHead(200, { 'content-type': 'text/html; charset=utf-8' })
    res.end('<!doctype html><title>Synaplan Desktop</title><p id="app-answer">Connected</p>')
    arrived(url)
  })
  await new Promise<void>((listening) => server.listen(0, '127.0.0.1', listening))
  return {
    port: (server.address() as AddressInfo).port,
    callback,
    close: () => new Promise<void>((closed) => server.close(() => closed())),
  }
}

function connectPath(port: number): string {
  return `/connect/desktop?port=${port}&state=${STATE}&name=${encodeURIComponent(COMPUTER)}`
}

/** Take the session of an API login into the page, without the login form. */
async function useSession(page: Page, signedIn: APIRequestContext): Promise<void> {
  await page.context().clearCookies()
  await page.context().addCookies((await signedIn.storageState()).cookies)
  await page.addInitScript(() => {
    localStorage.setItem('sh', '1')
  })
}

async function billingEnabled(page: Page): Promise<boolean> {
  const runtime = await page.request.get(`${getApiUrl()}/api/v1/config/runtime`)
  expect(runtime.ok()).toBeTruthy()
  return ((await runtime.json()) as { billing?: { enabled?: boolean } }).billing?.enabled === true
}

test.describe('@ci Desktop connect', () => {
  test('a paid account connects a computer and the app gets a usable code', async ({
    page,
    request,
  }) => {
    const admin = CREDENTIALS.getAdminCredentials()
    const cookie = await loginViaApi(request, admin)
    await useSession(page, request)
    const app = await startAppStandIn()
    // The app has no session of its own; it only ever holds the code.
    const appRequests = await playwrightRequest.newContext()
    let deviceId: number | undefined

    try {
      await page.goto(connectPath(app.port))
      await expect(page.getByTestId('section-ready')).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await expect(page.getByTestId('text-computer')).toHaveText(COMPUTER)
      await expect(page.getByTestId('text-account')).toHaveText(admin.user)

      await page.getByTestId('btn-connect').click()

      // The browser ends on the app's own page, on this computer.
      const callback = await app.callback
      await expect(page.locator('#app-answer')).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      expect(new URL(page.url()).host).toBe(`127.0.0.1:${app.port}`)
      expect(callback.searchParams.get('state')).toBe(STATE)
      const code = callback.searchParams.get('code') ?? ''
      expect(code).toMatch(/^[A-Z0-9]{6,}$/)

      // The app exchanges the code for its key. The key never passed the browser.
      const paired = await appRequests.post(`${getApiUrl()}/api/v1/desktop/pair`, {
        data: { code, deviceName: COMPUTER, capabilities: ['skill.run'] },
      })
      expect(paired.status()).toBe(201)
      const body = (await paired.json()) as { deviceId?: number; key?: string; account?: string }
      deviceId = body.deviceId
      expect(body.key).toMatch(/^sk_/)
      expect(body.account).toBe(admin.user)

      const again = await appRequests.post(`${getApiUrl()}/api/v1/desktop/pair`, {
        data: { code, deviceName: COMPUTER, capabilities: ['skill.run'] },
      })
      expect(again.status(), 'a pairing code works once').toBe(400)
    } finally {
      await appRequests.dispose()
      await app.close()
      if (deviceId) {
        // Disconnect, then remove the row: nothing of this run stays behind.
        const device = `${getApiUrl()}/api/v1/desktop/devices/${deviceId}`
        await request.delete(device, { headers: { Cookie: cookie } })
        await request.delete(device, { headers: { Cookie: cookie } })
      }
    }
  })

  test('a free account is led to the plans and continues once it has one', async ({
    page,
    request,
  }) => {
    const cookie = await loginViaApi(request, CREDENTIALS.getAdminCredentials())
    const admin = { headers: { Cookie: cookie } }
    const email = `desktop-connect-e2e-${Date.now()}@synaplan.test`
    const password = 'DesktopConnect1'
    const created = await request.post(`${getApiUrl()}/api/v1/admin/users/accounts`, {
      ...admin,
      data: { email, display_name: 'Desktop connect', level: 'NEW', password },
    })
    expect(created.ok()).toBeTruthy()
    const userId = ((await created.json()) as { user?: { id?: number } }).user?.id
    expect(userId).toBeTruthy()

    try {
      const session = await playwrightRequest.newContext()
      await loginViaApi(session, { user: email, pass: password })
      await useSession(page, session)
      await session.dispose()

      await page.goto(connectPath(50123))

      if (!(await billingEnabled(page))) {
        // An install that sells no plans connects every account.
        await expect(page.getByTestId('btn-connect')).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        return
      }

      await expect(page.getByTestId('notice-plan')).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await expect(page.getByTestId('btn-connect')).toHaveCount(0)

      // The plans open next to this page, which stays where it is.
      const [plans] = await Promise.all([
        page.context().waitForEvent('page'),
        page.getByTestId('link-see-plans').click(),
      ])
      await expect(plans).toHaveURL(/\/subscription/)
      await plans.close()
      await expect(page.getByTestId('notice-plan')).toBeVisible()

      // The purchase, as far as this page can see it: the account has a plan.
      const upgraded = await request.patch(`${getApiUrl()}/api/v1/admin/users/${userId}/level`, {
        ...admin,
        data: { level: 'PRO' },
      })
      expect(upgraded.ok()).toBeTruthy()

      await page.getByTestId('btn-check-again').click()
      await expect(page.getByTestId('btn-connect')).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await expect(page.getByTestId('notice-plan')).toHaveCount(0)
      await expect(page.getByTestId('text-account')).toHaveText(email)
    } finally {
      await request.delete(`${getApiUrl()}/api/v1/admin/users/${userId}`, admin)
    }
  })

  test('a link the app did not make is refused', async ({ page }) => {
    await page.goto(`/connect/desktop?port=80&state=${STATE}`)
    await expect(page.getByTestId('error-message')).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    await expect(page.getByTestId('btn-connect')).toHaveCount(0)

    await page.goto('/connect/desktop?port=50123&state=short')
    await expect(page.getByTestId('error-message')).toBeVisible({ timeout: TIMEOUTS.STANDARD })
    await expect(page.getByTestId('btn-connect')).toHaveCount(0)
  })
})

test.describe('@ci Desktop connect, signed out', () => {
  test.use(LOGGED_OUT)

  test('a visitor signs in and is back on the connect page', async ({ page }) => {
    const admin = CREDENTIALS.getAdminCredentials()
    const path = connectPath(50123)

    await page.goto(path)
    await expect(page.getByTestId('section-signed-out')).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })
    await expect(page.getByTestId('btn-connect')).toHaveCount(0)

    await page.getByTestId('btn-sign-in').click()
    await expect(page).toHaveURL(/\/login\?/)
    await page.locator(selectors.login.email).fill(admin.user)
    await page.locator(selectors.login.password).fill(admin.pass)
    await page.locator(selectors.login.submit).click()

    await expect(page.getByTestId('section-ready')).toBeVisible({ timeout: TIMEOUTS.VERY_LONG })
    await expect(page.getByTestId('text-computer')).toHaveText(COMPUTER)
    expect(page.url().endsWith(path)).toBe(true)
  })

  test('a first sign-in in another tab leads back to the connect page', async ({ page }) => {
    const admin = CREDENTIALS.getAdminCredentials()
    const path = connectPath(50124)

    // A new person leaves the connect page to create an account ...
    await page.goto(path)
    await page.getByTestId('btn-create-account').click()
    await expect(page).toHaveURL(/\/register\?/)

    // ... and the link in the confirmation mail opens a tab of its own, which
    // knows nothing of the tab they came from.
    const mailTab = await page.context().newPage()
    await mailTab.goto('/login')
    await mailTab.locator(selectors.login.email).fill(admin.user)
    await mailTab.locator(selectors.login.password).fill(admin.pass)
    await mailTab.locator(selectors.login.submit).click()

    await expect(mailTab.getByTestId('section-ready')).toBeVisible({ timeout: TIMEOUTS.VERY_LONG })
    expect(mailTab.url().endsWith(path)).toBe(true)

    // Once only: the next plain sign-in lands where it always did.
    await mailTab.goto('/')
    await expect(mailTab).not.toHaveURL(/\/connect\/desktop/)
  })
})
