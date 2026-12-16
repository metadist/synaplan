import type { Page } from '@playwright/test'
import { test, expect } from '../test-setup'

/** A plan as the plan list sends it, with a price id that is plainly no real one. */
function seat(id: string, price: number) {
  return {
    id,
    name: id,
    stripePriceId: `price_test_${id.toLowerCase()}`,
    price,
    appPrice: price,
    currency: 'EUR',
    interval: 'month',
    includedBudget: null,
    features: [],
  }
}

/**
 * Answers the two requests the start page reads as an install that sells
 * through pay first, with the three seats for sale. The test stack has the
 * switch off and a plan list of its own; the page only reads both, so
 * nothing on the server changes and other workers are not affected.
 */
async function sellTheSeatsPayFirst(page: Page): Promise<void> {
  await page.route('**/api/v1/config/runtime**', async (route) => {
    const response = await route.fetch()
    const json = (await response.json()) as { auth?: Record<string, unknown> }
    json.auth = { ...json.auth, payFirst: true }
    await route.fulfill({ response, json })
  })
  await page.route('**/api/v1/subscription/plans', async (route) => {
    await route.fulfill({
      json: {
        plans: [seat('EDU', 10), seat('CORE', 30), seat('PRO', 50)],
        stripeConfigured: true,
        iapConfigured: false,
      },
    })
  })
}

/**
 * Pay first (PF4): the sales pages. The switch is off on the test stack, so
 * /start is absent and sends the visitor to the register page, and a payment
 * the installation does not know says so.
 *
 * Deterministic and provider-free (@ci); read-only.
 */
test.describe('@ci Pay first pages', () => {
  test('the start page is absent while pay first is off', async ({ page }) => {
    await page.goto('/start?plan=EDU')
    // A signed-in visitor is sent on from /register to the chat; a signed-out
    // one stays on /register. Either way the start page itself is gone.
    await expect(page).not.toHaveURL(/\/start/)
    await expect(page.getByTestId('start-email')).toHaveCount(0)
  })

  test('an unknown plan shows the seats', async ({ page }) => {
    await sellTheSeatsPayFirst(page)

    // An old link: Business is a level, and this install does not sell it.
    await page.goto('/start?plan=BUSINESS')
    const seats = page.getByTestId('plan-cards').getByRole('radio')
    await expect(seats).toHaveCount(3)
    await expect(seats.nth(0)).toContainText('EDU')
    await expect(seats.nth(1)).toContainText('CORE')
    await expect(seats.nth(2)).toContainText('PRO')
    await expect(page.getByTestId('start-email')).toHaveCount(0)

    // A pick puts the seat into the address and opens the form on the same page.
    await page.getByTestId('plan-CORE').click()
    await expect(page).toHaveURL(/\/start\?plan=CORE/)
    await expect(page.getByTestId('plan-CORE')).toHaveAttribute('aria-checked', 'true')
    await expect(page.getByTestId('start-email')).toBeVisible()
    await expect(seats).toHaveCount(3)
  })

  test('a start page without a plan shows the seats too', async ({ page }) => {
    await sellTheSeatsPayFirst(page)

    await page.goto('/start')
    await expect(page.getByTestId('plan-cards').getByRole('radio')).toHaveCount(3)
    await expect(page.getByTestId('start-email')).toHaveCount(0)
  })

  test('a welcome page without a payment says it could not be found', async ({ page }) => {
    await page.goto('/welcome')
    await expect(page.getByTestId('welcome-status')).toContainText('could not find this payment')
  })
})
