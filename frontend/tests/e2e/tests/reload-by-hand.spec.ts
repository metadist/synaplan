/**
 * Reload by hand, as a person on a seat sees it: the limit dialog offers
 * "Reload €<amount>" where it used to offer the top-up, one click charges the
 * saved card, and the next message is answered. A declined card says so and
 * offers a retry; nothing is credited.
 *
 * Each test buys EDU through the plan picker for a fresh account, so the
 * account is one Stripe bills. The reload itself is real: `reload/now` and
 * `reload/retry` run on the server against the payment gateway of the test
 * stack, which is a fake that calls nobody. It pays for any customer and
 * declines the card of a customer whose id holds `decline`.
 *
 * The budget wall of the chat is off in the test stack (the gate is an
 * operator switch the stack does not set), so the server cannot refuse a
 * message for a spent budget here. The spec answers the first send with the
 * refusal the server sends in that case, and nothing else is intercepted:
 * the dialog, the offer, the charge and the next send are the real ones.
 *
 * Money rules, duplicates, webhooks and every refusal live in PHPUnit.
 */
import { randomUUID } from 'crypto'
import type { APIRequestContext, Page } from '@playwright/test'
import { test, expect } from '../test-setup'
import { login, openApp } from '../helpers/auth'
import { ChatHelper } from '../helpers/chat'
import { getApiUrl, TIMEOUTS } from '../config/config'
import {
  activatePlanViaUi,
  authBundle,
  registerFreshUser,
  type AuthBundle,
} from '../helpers/billing'

const DIALOG = '[data-testid="modal-limit-reached"]'
const RELOAD = '[data-testid="btn-reload"]'
const RETRY = '[data-testid="btn-reload-retry"]'
const FAILED = '[data-testid="reload-failed"]'
const TOPUP = '[data-testid="btn-topup"]'
const STREAM = '**/api/v1/messages/stream'

/** What the server answers a send with when the monthly budget is spent. */
const BUDGET_SPENT = {
  status: 'error',
  error: 'Cost budget exceeded',
  code: 'COST_BUDGET_EXCEEDED',
  limit_type: 'monthly',
  action_type: 'MESSAGES',
  limit: '5.00',
  used: '5.00',
  remaining: '0.00',
  topup_available: true,
  user_level: 'EDU',
  phone_verified: false,
}

/** Answers every send with the refusal of a spent budget until it is taken off again. */
async function spendTheBudget(page: Page): Promise<void> {
  await page.route(STREAM, async (route) => {
    if (route.request().method() !== 'POST') {
      await route.continue()
      return
    }
    await route.fulfill({
      status: 200,
      contentType: 'text/event-stream',
      body: `data: ${JSON.stringify(BUDGET_SPENT)}\n\n`,
    })
  })
}

/** The reload amount the server offers this account, in whole euros. */
async function offeredAmount(request: APIRequestContext, bundle: AuthBundle): Promise<number> {
  const response = await request.get(`${getApiUrl()}/api/v1/subscription/reload`, {
    headers: bundle.headers,
  })
  expect(response.ok(), 'GET subscription/reload').toBeTruthy()
  const settings = (await response.json()) as { amount_eur: number; replaces_topup: boolean }
  expect(settings.replaces_topup, 'a seat is offered a reload').toBe(true)

  return settings.amount_eur
}

/** The reload credit the account holds, as the budget endpoint reports it. */
async function creditOf(request: APIRequestContext, bundle: AuthBundle): Promise<number> {
  const response = await request.get(`${getApiUrl()}/api/v1/subscription/budget`, {
    headers: bundle.headers,
  })
  expect(response.ok(), 'GET subscription/budget').toBeTruthy()
  const budget = (await response.json()) as { credit_balance: string }

  return Number(budget.credit_balance)
}

/** Buys EDU for the signed-in account and sends one message into the spent budget. */
async function reachTheLimitOnEdu(
  page: Page,
  request: APIRequestContext,
  bundle: AuthBundle,
  customerId: string
): Promise<ChatHelper> {
  await activatePlanViaUi(page, request, bundle, {
    customerId,
    subscriptionId: `sub_${randomUUID()}`,
    plan: 'EDU',
  })

  await openApp(page)
  const chat = new ChatHelper(page)
  await chat.startNewChat()
  await spendTheBudget(page)
  await chat.sendMessage('What is on the agenda today?')
  await expect(page.locator(DIALOG)).toBeVisible({ timeout: TIMEOUTS.STANDARD })

  return chat
}

test.describe('@ci @subscription Reload by hand', () => {
  test('a seat reloads from the limit dialog and sends again', async ({ page, request }) => {
    const fresh = await registerFreshUser()

    try {
      await login(page, fresh.credentials)
      const bundle = await authBundle(request, fresh.credentials)
      const chat = await reachTheLimitOnEdu(page, request, bundle, `cus_${randomUUID()}`)
      const amount = await offeredAmount(request, bundle)

      await test.step('the dialog offers the reload and no top-up', async () => {
        const reload = page.locator(RELOAD)
        await expect(reload).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        await expect(reload).toContainText(`€${amount}`)
        await expect(page.locator(TOPUP)).toHaveCount(0)
        expect(await creditOf(request, bundle)).toBe(0)
      })

      await test.step('one click charges the card and credits the amount', async () => {
        const charged = page.waitForResponse(
          (res) =>
            new URL(res.url()).pathname.endsWith('/api/v1/subscription/reload/now') &&
            res.request().method() === 'POST',
          { timeout: TIMEOUTS.LONG }
        )
        await page.locator(RELOAD).click()
        const charge = (await (await charged).json()) as { state: string; credit_eur: number }
        expect(charge.state).toBe('paid')
        expect(charge.credit_eur).toBe(amount)

        await expect(page.locator(DIALOG)).toBeHidden({ timeout: TIMEOUTS.STANDARD })
        expect(await creditOf(request, bundle)).toBe(amount)
      })

      await test.step('the next message is answered', async () => {
        await page.unroute(STREAM)
        const previousCount = await chat.sendMessage('What is on the agenda today?')
        await chat.waitForAnswer(previousCount)
        await expect(page.locator(DIALOG)).toBeHidden()
      })
    } finally {
      await fresh.dispose()
    }
  })

  test('a declined card says so, offers a retry and credits nothing', async ({ page, request }) => {
    const fresh = await registerFreshUser()

    try {
      await login(page, fresh.credentials)
      const bundle = await authBundle(request, fresh.credentials)
      await reachTheLimitOnEdu(page, request, bundle, `cus_decline_${randomUUID()}`)

      await test.step('the click is refused by the card', async () => {
        await expect(page.locator(RELOAD)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        await page.locator(RELOAD).click()

        await expect(page.locator(FAILED)).toBeVisible({ timeout: TIMEOUTS.LONG })
        await expect(page.locator(RETRY)).toBeVisible()
        await expect(page.locator(DIALOG)).toBeVisible()
        expect(await creditOf(request, bundle)).toBe(0)
      })

      await test.step('a retry charges once more and is refused again', async () => {
        const retried = page.waitForResponse(
          (res) =>
            new URL(res.url()).pathname.endsWith('/api/v1/subscription/reload/retry') &&
            res.request().method() === 'POST',
          { timeout: TIMEOUTS.LONG }
        )
        await page.locator(RETRY).click()
        const charge = (await (await retried).json()) as { state: string }
        expect(charge.state).toBe('failed')

        await expect(page.locator(FAILED)).toBeVisible({ timeout: TIMEOUTS.STANDARD })
        expect(await creditOf(request, bundle)).toBe(0)
      })
    } finally {
      await fresh.dispose()
    }
  })
})
