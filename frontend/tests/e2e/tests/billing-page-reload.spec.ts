/**
 * The budget and the reloads of a seat, as the person walks them: what is
 * left of the budget, another reload amount, one reload by hand with its
 * invoice row, and the automated reload that is switched on with a ticked
 * consent and off with one click. The person chooses how much is added,
 * at how much budget left, and how often in one billing month. The usage
 * page shows the same panel at its top, without another click. A reload
 * the card declines stays on the page until the person tries again or
 * ends it.
 *
 * Each test buys EDU through the plan picker for a fresh account, so the
 * account is one Stripe bills. The payment gateway of the test stack is a
 * fake that calls nobody: it pays for any customer and knows a saved card,
 * and declines the card of a customer whose id holds `decline`.
 * The amount, the charge, the credit and the consent are the server's own.
 *
 * The automated reload is an operator switch the test stack leaves off, so
 * the server says it is not on offer. The second test answers that one
 * field as an install with the switch on does, and nothing else: the
 * consent it then stores is the real one. When a low budget starts a reload,
 * and every reason it does not, is covered in PHPUnit.
 */
import { randomUUID } from 'crypto'
import type { APIRequestContext, Page } from '@playwright/test'
import { test, expect } from '../test-setup'
import { login } from '../helpers/auth'
import { getApiUrl, TIMEOUTS } from '../config/config'
import {
  activatePlanViaUi,
  authBundle,
  registerFreshUser,
  type AuthBundle,
} from '../helpers/billing'

const id = (name: string): string => `[data-testid="${name}"]`
const RELOAD_SETTINGS = '**/api/v1/subscription/reload'

interface StoredReload {
  amount_eur: number
  /** The budget left at which a reload starts, as it applies to the account. */
  trigger_eur: number
  /** The most automated reloads in one billing month, as it applies to the account. */
  cap: number
  state: string
  auto: boolean
  consent_at: number | null
  replaces_topup: boolean
}

/** The reload settings as the server stores them, read past anything the page is shown. */
async function storedReload(request: APIRequestContext, bundle: AuthBundle): Promise<StoredReload> {
  const response = await request.get(`${getApiUrl()}/api/v1/subscription/reload`, {
    headers: bundle.headers,
  })
  expect(response.ok(), 'GET subscription/reload').toBeTruthy()

  return (await response.json()) as StoredReload
}

/** The reload credit the account holds, as the budget endpoint reports it. */
async function creditOf(request: APIRequestContext, bundle: AuthBundle): Promise<number> {
  const response = await request.get(`${getApiUrl()}/api/v1/subscription/budget`, {
    headers: bundle.headers,
  })
  expect(response.ok(), 'GET subscription/budget').toBeTruthy()

  return Number(((await response.json()) as { credit_balance: string }).credit_balance)
}

/** Shows the page the reload settings of an install whose operator switched the automated reload on. */
async function offerTheAutomaticReload(page: Page): Promise<void> {
  await page.route(RELOAD_SETTINGS, async (route) => {
    if (route.request().method() !== 'GET') {
      await route.continue()
      return
    }
    const response = await route.fetch()
    const settings = (await response.json()) as Record<string, unknown>
    await route.fulfill({ response, json: { ...settings, auto_available: true } })
  })
}

/** Buys EDU. The fake gateway reads how the card behaves from the customer id. */
async function buyEdu(
  page: Page,
  request: APIRequestContext,
  bundle: AuthBundle,
  customerId = `cus_${randomUUID()}`
): Promise<void> {
  await activatePlanViaUi(page, request, bundle, {
    customerId,
    subscriptionId: `sub_${randomUUID()}`,
    plan: 'EDU',
  })
}

test.describe('@ci @subscription Billing page: budget and reloads', () => {
  test('a seat sees its budget, changes the amount and reloads by hand', async ({
    page,
    request,
  }) => {
    const fresh = await registerFreshUser()

    try {
      await login(page, fresh.credentials)
      const bundle = await authBundle(request, fresh.credentials)
      await buyEdu(page, request, bundle)

      await test.step('the plan page leads to the budget', async () => {
        await expect(page.locator(id('text-plan-budget-left'))).toBeVisible({
          timeout: TIMEOUTS.STANDARD,
        })
        await page.locator(id('link-plan-budget')).click()
        await expect(page).toHaveURL(/\/settings\/billing$/)
      })

      await test.step('the billing page says what is left and what it is made of', async () => {
        await expect(page.locator(id('text-budget-left'))).toContainText('€', {
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(page.locator(id('tile-budget-included'))).toBeVisible()
        await expect(page.locator(id('tile-budget-credit'))).toContainText('€0.00')
        await expect(page.locator(id('state-no-reloads'))).toBeVisible()
      })

      await test.step('another amount is stored and named on the button', async () => {
        await page.locator(id('select-reload-amount')).selectOption('20')
        await page.locator(id('btn-save-reload')).click()

        await expect(page.locator(id('btn-reload-now'))).toContainText('€20', {
          timeout: TIMEOUTS.STANDARD,
        })
        expect((await storedReload(request, bundle)).amount_eur).toBe(20)
      })

      await test.step('one confirmed click charges once and credits the amount', async () => {
        const charged = page.waitForResponse(
          (res) =>
            new URL(res.url()).pathname.endsWith('/api/v1/subscription/reload/now') &&
            res.request().method() === 'POST',
          { timeout: TIMEOUTS.LONG }
        )
        await page.locator(id('btn-reload-now')).click()
        await expect(page.locator(id('modal-dialog'))).toContainText('€20')
        await page.locator(id('btn-dialog-confirm')).click()
        const charge = (await (await charged).json()) as { state: string; credit_eur: number }
        expect(charge.state).toBe('paid')
        expect(charge.credit_eur).toBe(20)

        await expect(page.locator(id('tile-budget-credit'))).toContainText('€20.00', {
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(page.locator(id('row-reload'))).toHaveCount(1)
        await expect(page.locator(id('row-reload'))).toContainText('€20.00')
        await expect(page.locator(id('btn-reload-invoice'))).toBeVisible()
        expect(await creditOf(request, bundle)).toBe(20)
      })

      await test.step('the usage page has the same budget and reloads at its top, and no top-up', async () => {
        await page.goto('/statistics')
        await expect(page.locator(id('text-budget-left'))).toContainText('€', {
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(page.locator(id('tile-budget-credit'))).toContainText('€20.00')
        // The budget is on the page once: the usage figures below do not repeat it.
        await expect(page.locator(id('text-budget-left'))).toHaveCount(1)
        await expect(page.locator(id('btn-reload-now'))).toContainText('€20')
        await expect(page.locator(id('select-reload-amount'))).toHaveValue('20')
        await expect(page.locator(id('row-reload'))).toHaveCount(1)
        await expect(page.locator(id('btn-usage-topup'))).toHaveCount(0)
      })
    } finally {
      await fresh.dispose()
    }
  })

  test('a seat switches the automated reload on with its consent, and off again', async ({
    page,
    request,
  }) => {
    const fresh = await registerFreshUser()

    try {
      await login(page, fresh.credentials)
      const bundle = await authBundle(request, fresh.credentials)
      await buyEdu(page, request, bundle)
      await offerTheAutomaticReload(page)
      await page.goto('/settings/billing')

      await test.step('the card names the saved payment method and is off', async () => {
        await expect(page.locator(id('pill-auto-reload'))).toHaveAttribute('data-state', 'off', {
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(page.locator(id('text-saved-card'))).toContainText('4242')
        expect((await storedReload(request, bundle)).auto).toBe(false)
      })

      await test.step('nothing is stored before the consent box is ticked', async () => {
        // The person chooses at how much budget left a reload starts, and how often.
        await page.locator(id('select-reload-trigger')).selectOption('5')
        await page.locator(id('select-reload-cap')).selectOption('3')
        await page.locator(id('toggle-auto-reload')).click()
        // The consent names what will be charged, when, how often, and the card it is charged to.
        const amount = (await storedReload(request, bundle)).amount_eur
        const consent = page.locator(id('modal-dialog'))
        await expect(consent).toContainText(`we charge €${amount}`)
        await expect(consent).toContainText('When €5 or less of your budget is left')
        await expect(consent).toContainText('At most 3 times')
        await expect(consent).toContainText('4242')
        await expect(page.locator(id('btn-dialog-confirm'))).toBeDisabled()
        expect((await storedReload(request, bundle)).auto).toBe(false)
      })

      await test.step('the ticked consent switches it on and is stored with its time', async () => {
        await page.locator(id('checkbox-dialog-acknowledge')).check()
        await page.locator(id('btn-dialog-confirm')).click()

        await expect(page.locator(id('pill-auto-reload'))).toHaveAttribute('data-state', 'on', {
          timeout: TIMEOUTS.STANDARD,
        })
        const stored = await storedReload(request, bundle)
        expect(stored.auto).toBe(true)
        expect(stored.consent_at).not.toBeNull()
        expect(stored.trigger_eur).toBe(5)
        expect(stored.cap).toBe(3)
        await expect(page.locator(id('select-reload-trigger'))).toHaveValue('5')
        await expect(page.locator(id('select-reload-cap'))).toHaveValue('3')
      })

      await test.step('one click switches it off, without a question', async () => {
        await page.locator(id('toggle-auto-reload')).click()

        await expect(page.locator(id('pill-auto-reload'))).toHaveAttribute('data-state', 'off', {
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(page.locator(id('modal-dialog'))).toHaveCount(0)
        expect((await storedReload(request, bundle)).auto).toBe(false)
      })
    } finally {
      await fresh.dispose()
    }
  })

  test('a declined reload stays on the page until it is tried again or ended', async ({
    page,
    request,
  }) => {
    const fresh = await registerFreshUser()
    const answerOf = (path: string) =>
      page.waitForResponse(
        (res) =>
          new URL(res.url()).pathname.endsWith(`/api/v1/subscription/reload/${path}`) &&
          res.request().method() === 'POST',
        { timeout: TIMEOUTS.LONG }
      )

    try {
      await login(page, fresh.credentials)
      const bundle = await authBundle(request, fresh.credentials)
      await buyEdu(page, request, bundle, `cus_decline_${randomUUID()}`)
      await page.goto('/settings/billing')

      await test.step('the card is declined, and the page says so in place of the button', async () => {
        const charged = answerOf('now')
        await page.locator(id('btn-reload-now')).click({ timeout: TIMEOUTS.STANDARD })
        await page.locator(id('btn-dialog-confirm')).click()
        expect(((await (await charged).json()) as { state: string }).state).toBe('failed')

        await expect(page.locator(id('section-open-reload'))).toHaveAttribute(
          'data-state',
          'failed',
          { timeout: TIMEOUTS.STANDARD }
        )
        await expect(page.locator(id('btn-reload-now'))).toHaveCount(0)
        expect(await creditOf(request, bundle)).toBe(0)
      })

      await test.step('another try asks first, and is declined again', async () => {
        await page.locator(id('btn-open-reload-retry')).click()
        await expect(page.locator(id('modal-dialog'))).toContainText('€')
        const retried = answerOf('retry')
        await page.locator(id('btn-dialog-confirm')).click()
        expect(((await (await retried).json()) as { state: string }).state).toBe('failed')

        await expect(page.locator(id('section-open-reload'))).toHaveAttribute(
          'data-state',
          'failed',
          { timeout: TIMEOUTS.STANDARD }
        )
      })

      await test.step('ending it takes the invoice back and brings the button back', async () => {
        await page.locator(id('btn-open-reload-end')).click()
        const ended = answerOf('cancel')
        await page.locator(id('btn-dialog-confirm')).click()
        expect(((await (await ended).json()) as { state: string }).state).toBe('none')

        await expect(page.locator(id('section-open-reload'))).toHaveCount(0, {
          timeout: TIMEOUTS.STANDARD,
        })
        await expect(page.locator(id('btn-reload-now'))).toBeVisible()
        expect(await creditOf(request, bundle)).toBe(0)
        expect((await storedReload(request, bundle)).state).toBe('none')
      })
    } finally {
      await fresh.dispose()
    }
  })
})
