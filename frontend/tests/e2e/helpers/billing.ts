import { randomUUID } from 'crypto'
import type { APIRequestContext, Page } from '@playwright/test'
import { expect, request as playwrightRequest } from '@playwright/test'
import { deleteUser, getAuthHeaders, provisionUser } from './auth'
import { selectors } from './selectors'
import { CREDENTIALS } from '../config/credentials'
import { getApiUrl, TIMEOUTS, URLS } from '../config/config'
import {
  sendCheckoutCompletedWebhook,
  sendSubscriptionCreatedWebhook,
  TEST_PRICE_IDS,
  type WebhookResult,
} from './webhook'

const API_URL = getApiUrl()

export interface AuthBundle {
  headers: { Cookie: string }
  userId: string
}

export function expectWebhookSuccess(result: WebhookResult, label: string): void {
  if (result.status < 200 || result.status >= 300) {
    throw new Error(
      `Webhook ${label} failed: HTTP ${result.status}, body: ${JSON.stringify(result.body)}`
    )
  }
  if (result.body.success !== true) {
    throw new Error(`Webhook ${label} did not return success: body: ${JSON.stringify(result.body)}`)
  }
}

/**
 * Navigate to the subscription page via the sidebar.
 *
 * FREE accounts get Upgrade in the sidebar footer. PRO accounts get
 * Subscription in the profile panel, after Profile in the account menu.
 * Neither control exists until billing config has loaded, and the account
 * button itself is not that signal — it renders immediately. A one-shot
 * check on Upgrade therefore took the PRO path for a FREE user. Open Profile
 * first, then wait for whichever control this plan actually offers.
 */
export async function navigateToSubscriptionViaUI(page: Page): Promise<void> {
  const userBtn = page.locator(selectors.userMenu.button)
  await expect(userBtn).toBeVisible({ timeout: TIMEOUTS.STANDARD })
  await userBtn.click()
  await page.locator(selectors.userMenu.profileBtn).click()

  const upgradeBtn = page.locator(selectors.userMenu.upgradeBtn)
  const subscriptionLink = page.locator(selectors.userMenu.subscriptionLink)
  await expect(upgradeBtn.or(subscriptionLink)).toBeVisible({ timeout: TIMEOUTS.STANDARD })

  if (await subscriptionLink.isVisible()) {
    await subscriptionLink.click()
  } else {
    await upgradeBtn.click()
  }
  await page.waitForSelector(selectors.subscription.page, { timeout: TIMEOUTS.STANDARD })
}

/**
 * Login via API and resolve the user's numeric ID.
 * Returns Cookie headers for subsequent authenticated calls and the user ID
 * needed for Stripe webhook payloads (client_reference_id / metadata.user_id).
 */
export async function authBundle(
  request: APIRequestContext,
  credentials: { user: string; pass: string }
): Promise<AuthBundle> {
  const headers = await getAuthHeaders(request, credentials)
  const meRes = await request.get(`${API_URL}/api/v1/auth/me`, { headers })
  if (!meRes.ok()) {
    throw new Error(`Failed to fetch /auth/me: HTTP ${meRes.status()}`)
  }
  const meData = (await meRes.json()) as { user: { id: number } }
  return { headers, userId: String(meData.user.id) }
}

/**
 * Provision a one-off, already-verified user that is isolated from the
 * worker-scoped `workerUser` fixture. Use this for tests that REQUIRE a user
 * with no prior subscription state (e.g. the checkout happy path), since the
 * worker user accumulates state from earlier tests in the same worker.
 *
 * Returns a `dispose()` callback that deletes the user via the admin API. Callers
 * should invoke it in a `test.afterAll`/`test.afterEach` or — since this is meant
 * for single-test usage — in a `try/finally` around the test body.
 */
export async function registerFreshUser(): Promise<{
  credentials: { user: string; pass: string }
  dispose: () => Promise<void>
}> {
  const password = 'E2eTest1234!'
  const email = `e2e-fresh-${randomUUID()}@test.synaplan.com`
  const ctx = await playwrightRequest.newContext({ baseURL: URLS.BASE_URL })

  try {
    await provisionUser(ctx, { email, password })
  } catch (error) {
    await ctx.dispose()
    throw error
  }

  return {
    credentials: { user: email, pass: password },
    dispose: async () => {
      try {
        await deleteUser(ctx, email, CREDENTIALS.getAdminCredentials())
      } catch {
        // best-effort cleanup; worker shutdown will not retain this context.
      }
      await ctx.dispose()
    },
  }
}

export interface ProSubscription {
  customerId: string
  subscriptionId: string
}

/**
 * Activate PRO via the full user-driven UI flow:
 *
 *   1. Navigate to /subscription via the sidebar.
 *   2. Verify the FREE baseline is rendered (plan-picker visible, no
 *      current-plan section). Catches regressions where the picker
 *      disappears for new users.
 *   3. Intercept POST /api/v1/subscription/checkout and click the PRO
 *      plan button. Asserts the intercept fired so a silently-renamed
 *      endpoint or accidentally redirected click is caught.
 *   4. Send the Stripe webhooks Stripe would have fired post-checkout
 *      (checkout.session.completed + customer.subscription.created).
 *      These remain API-driven because Stripe outbound is policy-banned
 *      in CI; everything user-observable is still driven by the UI.
 *   5. Reload + verify the rendered subscription page reflects PRO
 *      active.
 *
 * Use as the Arrange step for any test that needs a freshly-bought PRO
 * user. The user must start FREE — pair this with `registerFreshUser` to
 * guarantee a clean baseline.
 */
export async function activateProViaUi(
  page: Page,
  request: APIRequestContext,
  bundle: AuthBundle,
  opts: { customerId: string; subscriptionId: string }
): Promise<ProSubscription> {
  return activatePlanViaUi(page, request, bundle, { ...opts, plan: 'PRO' })
}

/**
 * The same walk as {@link activateProViaUi} for any seat: the card of the
 * plan is clicked, the webhooks carry the price of that plan, and the badge
 * must read its name. EDU, CORE and PRO are named by their code.
 */
export async function activatePlanViaUi(
  page: Page,
  request: APIRequestContext,
  bundle: AuthBundle,
  opts: { customerId: string; subscriptionId: string; plan: 'EDU' | 'CORE' | 'PRO' }
): Promise<ProSubscription> {
  const selectPlan = `[data-testid="btn-select-${opts.plan.toLowerCase()}"]`
  await navigateToSubscriptionViaUI(page)
  await page.waitForSelector(selectors.subscription.cardPlan, { timeout: TIMEOUTS.STANDARD })

  await expect(page.locator(selectPlan)).toBeVisible()
  await expect(page.locator(selectors.subscription.sectionCurrentPlan)).not.toBeVisible()

  let checkoutIntercepted = false
  await page.route('**/api/v1/subscription/checkout', (route) => {
    checkoutIntercepted = true
    return route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({
        sessionId: 'cs_test_mock',
        url: '/subscription?checkout_intercepted=true',
      }),
    })
  })

  try {
    await page.locator(selectPlan).click()
    // The plan cards are already on screen, so a selector wait can return
    // before the POST reaches the route; unrouting then lets it through to
    // the real Stripe call.
    await expect.poll(() => checkoutIntercepted, { timeout: TIMEOUTS.STANDARD }).toBe(true)
    // The mock URL reloads the page, and page.unroute() hangs while that
    // document load is still pending.
    await page.waitForURL(/checkout_intercepted=true/, {
      waitUntil: 'domcontentloaded',
      timeout: TIMEOUTS.STANDARD,
    })
    await page.waitForSelector(selectors.subscription.cardPlan, { timeout: TIMEOUTS.STANDARD })
  } finally {
    await page.unroute('**/api/v1/subscription/checkout')
  }

  const checkoutResult = await sendCheckoutCompletedWebhook(request, {
    customerId: opts.customerId,
    subscriptionId: opts.subscriptionId,
    userId: bundle.userId,
  })
  expectWebhookSuccess(checkoutResult, 'checkout.session.completed')

  const subResult = await sendSubscriptionCreatedWebhook(request, {
    customerId: opts.customerId,
    subscriptionId: opts.subscriptionId,
    userId: bundle.userId,
    priceId: TEST_PRICE_IDS[opts.plan],
    plan: opts.plan,
  })
  expectWebhookSuccess(subResult, 'customer.subscription.created')

  await page.reload({ waitUntil: 'domcontentloaded' })
  await navigateToSubscriptionViaUI(page)

  await expect(page.locator(selectors.subscription.sectionCurrentPlan)).toBeVisible({
    timeout: TIMEOUTS.STANDARD,
  })
  await expect(page.locator(selectors.subscription.badgeCurrentLevel)).toHaveText(opts.plan, {
    timeout: TIMEOUTS.STANDARD,
  })

  return { customerId: opts.customerId, subscriptionId: opts.subscriptionId }
}
