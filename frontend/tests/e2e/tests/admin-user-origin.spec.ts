import { test, expect } from '../test-setup'
import type { Page } from '@playwright/test'
import { selectors } from '../helpers/selectors'
import { loginViaApi } from '../helpers/auth'
import { CREDENTIALS } from '../config/credentials'
import { TIMEOUTS, getApiUrl } from '../config/config'

/**
 * People → Users says where each account came from. An account an
 * administrator adds there reads "Admin", and the origin filter keeps the
 * list to one kind of door.
 */
test.describe('@ci Admin account origin', () => {
  test('an account added in People → Users reads Admin and the filter finds it', async ({
    page,
    request,
  }) => {
    const admin = CREDENTIALS.getAdminCredentials()
    const cookie = await loginViaApi(request, admin)
    const email = `origin-e2e-${Date.now()}@synaplan.test`

    // The worker session is a non-admin. Take the administrator cookies from
    // the API login instead of signing in through the form.
    const state = await request.storageState()
    await page.context().clearCookies()
    await page.context().addCookies(state.cookies)
    await page.addInitScript(() => {
      localStorage.setItem('sh', '1')
    })

    let userId: number | undefined
    try {
      await page.goto('/admin/people')
      await expect(page.locator(selectors.pages.people)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      await expect(page.locator(selectors.admin.userLevelSelectAny).first()).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })

      await page.locator(selectors.admin.addUser).click()
      await page.locator(selectors.admin.addUserEmail).fill(email)
      await page.locator(selectors.admin.addUserPassword).fill('OriginWalk1')
      const created = page.waitForResponse(
        (res) =>
          res.url().includes('/api/v1/admin/users/accounts') && res.request().method() === 'POST'
      )
      const reloaded = page.waitForResponse(
        (res) => /\/api\/v1\/admin\/users\?/.test(res.url()) && res.ok()
      )
      await page.locator(selectors.admin.addUserSubmit).click()
      const response = await created
      expect(response.ok()).toBeTruthy()
      userId = ((await response.json()) as { user?: { id?: number } }).user?.id
      expect(userId).toBeTruthy()
      await reloaded

      const origin = originOf(page, userId!)
      await expect(origin).toHaveAttribute('data-origin', 'admin', { timeout: TIMEOUTS.STANDARD })
      await expect(origin.locator('.pill')).toHaveText('Admin')

      await pickOrigin(page, 'oidc')
      await expect(page.locator(selectors.admin.userLevelSelect(userId!))).toHaveCount(0)

      await pickOrigin(page, 'admin')
      await expect(originOf(page, userId!)).toHaveAttribute('data-origin', 'admin', {
        timeout: TIMEOUTS.STANDARD,
      })
      await expect(
        page.locator(`${selectors.admin.userOrigin}:not([data-origin="admin"])`)
      ).toHaveCount(0)
    } finally {
      if (userId) {
        await request.delete(`${getApiUrl()}/api/v1/admin/users/${userId}`, {
          headers: { Cookie: cookie },
        })
      }
    }
  })
})

function originOf(page: Page, userId: number) {
  return page
    .locator('tr', { has: page.locator(selectors.admin.userLevelSelect(userId)) })
    .locator(selectors.admin.userOrigin)
}

async function pickOrigin(page: Page, origin: string): Promise<void> {
  const loaded = page.waitForResponse(
    (res) =>
      res.url().includes('/api/v1/admin/users?') &&
      res.url().includes(`origin=${origin}`) &&
      res.ok()
  )
  await page.locator(selectors.admin.userOriginFilter).selectOption(origin)
  await loaded
}
