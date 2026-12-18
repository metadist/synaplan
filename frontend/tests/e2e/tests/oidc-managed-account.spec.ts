import { test, expect, type Page } from '@playwright/test'
import { URLS } from '../config/config'
import { loginViaOidcButton } from '../helpers/auth'
import { selectors } from '../helpers/selectors'

/**
 * An account the sign-in manages is changed only after the administrator
 * ticked the box: the next sign-in may overwrite the change. The Keycloak
 * user `demo` signs in once, so its account exists; the administrator
 * (`testuser`) then changes its level.
 */
test.describe('@ci @oidc @oidc-button Ask before changing an account the sign-in manages', () => {
  const demoEmail = 'oidc-demo@synaplan.com'

  async function levelSelectOf(page: Page) {
    const loaded = page.waitForResponse(
      (res) =>
        res.url().includes('/api/v1/admin/users?') && res.url().includes('search=') && res.ok()
    )
    await page.locator(selectors.admin.userSearch).fill(demoEmail)
    await loaded
    const select = page
      .locator('tr', { hasText: demoEmail })
      .locator(selectors.admin.userLevelSelectAny)
    await expect(select).toBeVisible({ timeout: 10_000 })
    return select
  }

  test('cancel changes nothing; ticked and confirmed, the level changes', async ({
    page,
    browser,
  }) => {
    await test.step('Arrange: the demo user signs in once', async () => {
      const context = await browser.newContext({ baseURL: URLS.BASE_URL })
      try {
        await loginViaOidcButton(await context.newPage(), { user: 'demo', pass: 'demo' })
      } finally {
        await context.close()
      }
    })

    await loginViaOidcButton(page)
    await page.goto('/admin/people')
    await expect(page.locator(selectors.pages.people)).toBeVisible({ timeout: 10_000 })

    const select = await levelSelectOf(page)
    const before = await select.inputValue()
    const target = before === 'PRO' ? 'TEAM' : 'PRO'
    const levelCalls: string[] = []
    page.on('request', (req) => {
      if (req.method() === 'PATCH' && req.url().includes('/level')) levelCalls.push(req.url())
    })

    await test.step('Cancel: the dialog warns, and nothing is sent', async () => {
      await select.selectOption(target)
      const dialog = page.locator(selectors.dialog.panel)
      await expect(dialog.locator(selectors.dialog.notice)).toContainText('next sign-in')
      await expect(dialog.locator(selectors.dialog.confirmBtn)).toBeDisabled()
      await dialog.locator(selectors.dialog.cancelBtn).click()

      await expect(dialog).toBeHidden()
      await expect(select).toHaveValue(before)
      expect(levelCalls).toEqual([])
    })

    await test.step('Confirm: the box is ticked, and the change names the account', async () => {
      await select.selectOption(target)
      const dialog = page.locator(selectors.dialog.panel)
      await dialog.locator(selectors.dialog.acknowledge).check()
      const changed = page.waitForResponse(
        (res) => res.request().method() === 'PATCH' && res.url().includes('/level')
      )
      await dialog.locator(selectors.dialog.confirmBtn).click()
      const response = await changed

      expect(response.status()).toBe(200)
      const userId = response.url().match(/\/users\/(\d+)\/level/)?.[1]
      expect(response.request().headers()['x-synaplan-confirm-managed']).toBe(userId)
      await expect(select).toHaveValue(target)
    })

    await test.step('The level stays after a reload', async () => {
      await page.reload()
      await expect(await levelSelectOf(page)).toHaveValue(target)
    })
  })
})
