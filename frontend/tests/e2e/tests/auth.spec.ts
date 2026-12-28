import { test, expect, LOGGED_OUT } from '../test-setup'
import { deleteUser, login, provisionUser } from '../helpers/auth'
import { selectors } from '../helpers/selectors'
import { TIMEOUTS } from '../config/config'

// These tests exercise the login flow itself, so they must start without the
// worker storageState that all other specs inherit.
test.use(LOGGED_OUT)

test.describe('@ci @auth Authentication', () => {
  // @crossbrowser: form submit + session cookie handling has real
  // Gecko-vs-Blink cookie/security edges; login is the gate to everything.
  test('@crossbrowser @smoke should successfully login', async ({ page, credentials }) => {
    await test.step('Act: login with credentials', async () => {
      await login(page, credentials)
    })

    await test.step('Assert: chat input is visible after login', async () => {
      await expect(page.locator(selectors.chat.textInput)).toBeVisible({ timeout: 10_000 })
    })
  })

  test('@smoke logout should clear session', async ({ page, credentials }) => {
    await test.step('Arrange: login', async () => {
      await login(page, credentials)
    })

    await test.step('Act: logout via user menu', async () => {
      await page.locator(selectors.userMenu.button).waitFor({ state: 'visible' })
      await page.locator(selectors.userMenu.button).click()
      await page.locator(selectors.userMenu.logoutBtn).click()
    })

    await test.step('Assert: redirected to login or logged-out page', async () => {
      // After logout the user lands on /logged-out (OIDC) or /login (standard).
      // Accept either destination as proof that the session was cleared.
      await expect(
        page.locator(`${selectors.login.email}, ${selectors.loggedOut.page}`).first()
      ).toBeVisible({ timeout: 15_000 })
      await expect(page).toHaveURL(/login|logged-out/)
    })

    await test.step('Assert: navigating to protected route does not restore session', async () => {
      // Resolve as soon as the /profile document commits: booting the app fires
      // a store request that 401s and hard-redirects via window.location to
      // /login?reason=auth_required. Waiting for `load` races that redirect and
      // aborts the navigation (NS_BINDING_ABORTED / "interrupted by another
      // navigation"). `commit` decouples goto from the follow-up redirect; the
      // assertions below verify we actually land on the logged-out surface.
      await page.goto('/profile', { waitUntil: 'commit' })
      await expect(
        page.locator(`${selectors.login.email}, ${selectors.loggedOut.page}`).first()
      ).toBeVisible({ timeout: 15_000 })
      await expect(page).toHaveURL(/login|logged-out/)
    })
  })

  test('@smoke deleted user cannot login', async ({ page, request }) => {
    const email = `deleted-user-${Date.now()}@example.test`
    const password = 'DeleteMe123!'

    await test.step('Arrange: provision a verified user via admin API', async () => {
      await provisionUser(request, { email, password })
    })

    await test.step('Arrange: verify the new user can login', async () => {
      await login(page, { user: email, pass: password })
      await expect(page.locator(selectors.chat.textInput)).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })

      await page.locator(selectors.userMenu.button).click()
      await page.locator(selectors.userMenu.logoutBtn).click()
      await expect(page.locator(selectors.login.email)).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
    })

    await test.step('Act: delete the user via admin API', async () => {
      const deleted = await deleteUser(request, email)
      expect(deleted, 'Admin API must delete the user so login can be asserted').toBe(true)
    })

    await test.step('Assert: login attempt shows invalid credentials error', async () => {
      await page.goto('/login')
      await page.fill(selectors.login.email, email)
      await page.fill(selectors.login.password, password)
      const answer = page.waitForResponse('**/api/v1/auth/login')
      await page.locator(selectors.login.submit).click()

      const refused = await answer
      expect(refused.status()).toBe(401)
      expect((await refused.json()).code).toBe('INVALID_CREDENTIALS')
      await expect(page.locator(selectors.login.errorAlert)).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
      await expect(page).toHaveURL(/login/)
    })
  })
})
