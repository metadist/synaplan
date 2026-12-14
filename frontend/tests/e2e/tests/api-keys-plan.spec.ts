import { randomBytes } from 'node:crypto'
import { request as playwrightRequest } from '@playwright/test'
import { test, expect, type Page } from '../test-setup'
import { deleteUser, login, provisionUser } from '../helpers/auth'
import { CREDENTIALS } from '../config/credentials'
import { TIMEOUTS, getApiUrl } from '../config/config'

/**
 * Apps → API: API keys are part of a paid plan while the install sells
 * subscriptions (#2762). The worker user is a fresh NEW account, so it sees
 * the plan panel with a way to the plans instead of the create form; the
 * seeded admin keeps the create form, and so does an account on EDU, the
 * lowest seat. An install without billing keeps API
 * keys for every account, so the free-account expectation follows the
 * runtime config instead of assuming the CI stack's Stripe setup.
 *
 * Deterministic and provider-free (@ci). The EDU test creates one account
 * and deletes it again; the rest is read-only.
 */
async function expectApiAddresses(page: Page): Promise<void> {
  await expect(page.getByTestId('section-api-usage')).toBeVisible({ timeout: TIMEOUTS.STANDARD })
  await expect(page.getByTestId('text-api-url-openai')).toHaveText(/\/v1$/)
  await expect(page.getByTestId('text-api-url-chat')).toHaveText(/\/v1\/chat\/completions$/)
  await expect(page.getByTestId('text-api-url-mcp')).toHaveText(/\/mcp$/)
}

test.describe('@ci API keys plan', () => {
  test('a free account is pointed to the plans instead of a key form', async ({
    page,
    request,
  }) => {
    const runtime = await request.get(`${getApiUrl()}/api/v1/config/runtime`)
    expect(runtime.ok()).toBeTruthy()
    const billingEnabled = ((await runtime.json()) as { billing?: { enabled?: boolean } }).billing
      ?.enabled

    await page.goto('/apps/api')
    await expectApiAddresses(page)

    if (!billingEnabled) {
      await expect(page.getByTestId('section-create-key')).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
      return
    }

    await expect(page.getByTestId('section-plan-required')).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })
    await expect(page.getByTestId('section-create-key')).toHaveCount(0)
    await expect(page.getByTestId('section-keys-table')).toHaveCount(0)

    await page.getByTestId('link-see-plans').click()
    await expect(page).toHaveURL(/\/subscription/)
  })

  test('an EDU account keeps the key form', async ({ page }) => {
    const run = randomBytes(4).toString('hex')
    const person = { user: `e2e-edu-${run}@test.synaplan.com`, pass: `Edu-${run}-Pass1!` }
    const adminApi = await playwrightRequest.newContext()

    try {
      await provisionUser(adminApi, { email: person.user, password: person.pass, level: 'EDU' })
      await login(page, person)
      await page.goto('/apps/api')
      await expectApiAddresses(page)

      await expect(page.getByTestId('section-create-key')).toBeVisible({
        timeout: TIMEOUTS.STANDARD,
      })
      await expect(page.getByTestId('section-plan-required')).toHaveCount(0)
    } finally {
      await deleteUser(adminApi, person.user, CREDENTIALS.getAdminCredentials())
      await adminApi.dispose()
    }
  })

  test('a paid account keeps the key form', async ({ page }) => {
    await login(page, CREDENTIALS.getAdminCredentials())
    await page.goto('/apps/api')
    await expectApiAddresses(page)

    await expect(page.getByTestId('section-create-key')).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })
    await expect(page.getByTestId('section-plan-required')).toHaveCount(0)
  })
})
