import { randomUUID } from 'crypto'
import { createHmac } from 'crypto'
import type { APIRequestContext } from '@playwright/test'
import { getApiUrl } from '../config/config'

const WEBHOOK_SECRET = 'whsec_fakeWebhookSecretForTests'
const PRICE_EDU = 'price_test_edu'
const PRICE_CORE = 'price_test_core'
const PRICE_PRO = 'price_1TestSuitePro'
const PRICE_LEGACY_PRO = 'price_test_lpro'
const PRICE_TEAM = 'price_1TestSuiteTeam'
const PRICE_BUSINESS = 'price_1TestSuiteBusiness'

/** The price of each level in the test stack, as `backend/.env.test` sets the `STRIPE_PRICE_<LEVEL>` slots. */
export const TEST_PRICE_IDS = {
  EDU: PRICE_EDU,
  CORE: PRICE_CORE,
  PRO: PRICE_PRO,
  LPRO: PRICE_LEGACY_PRO,
  TEAM: PRICE_TEAM,
  BUSINESS: PRICE_BUSINESS,
} as const

function signPayload(payload: string, secret: string): string {
  const timestamp = Math.floor(Date.now() / 1000)
  const signature = createHmac('sha256', secret).update(`${timestamp}.${payload}`).digest('hex')
  return `t=${timestamp},v1=${signature}`
}

export interface WebhookResult {
  status: number
  body: Record<string, unknown>
}

interface SendWebhookOptions {
  request: APIRequestContext
  eventType: string
  data: Record<string, unknown>
  eventId?: string
}

export async function sendStripeWebhook({
  request,
  eventType,
  data,
  eventId,
}: SendWebhookOptions): Promise<WebhookResult> {
  const payload = JSON.stringify({
    id: eventId ?? `evt_${randomUUID()}`,
    object: 'event',
    type: eventType,
    data: { object: data },
    created: Math.floor(Date.now() / 1000),
    livemode: false,
    api_version: '2024-06-20',
  })

  const signature = signPayload(payload, WEBHOOK_SECRET)

  const response = await request.post(`${getApiUrl()}/api/v1/stripe/webhook`, {
    data: payload,
    headers: {
      'Content-Type': 'application/json',
      'Stripe-Signature': signature,
    },
  })

  const body = await response.json()
  return { status: response.status(), body }
}

interface SubscriptionWebhookData {
  customerId: string
  subscriptionId: string
  userId: string
  priceId?: string
  /** The plan Checkout wrote into the metadata. The level itself is read from the price. */
  plan?: string
  status?: string
}

export async function sendCheckoutCompletedWebhook(
  request: APIRequestContext,
  opts: SubscriptionWebhookData & { eventId?: string }
): Promise<WebhookResult> {
  return sendStripeWebhook({
    request,
    eventType: 'checkout.session.completed',
    eventId: opts.eventId,
    data: {
      id: `cs_${randomUUID()}`,
      object: 'checkout.session',
      customer: opts.customerId,
      client_reference_id: opts.userId,
      customer_email: null,
      mode: 'subscription',
      subscription: opts.subscriptionId,
      status: 'complete',
    },
  })
}

/**
 * The first invoice, expanded on the subscription the way a card payment inside
 * Checkout leaves it: `paid`. The backend grants a tier only for a settled
 * invoice (StripeEntitlement), and an expanded object spares it the Stripe
 * API call it could not make against the mock anyway. `invoiceStatus: 'open'`
 * models a SEPA mandate whose debit is still processing.
 */
function latestInvoice(
  subscriptionId: string,
  customerId: string,
  status: 'paid' | 'open' = 'paid'
): Record<string, unknown> {
  return {
    id: `in_${subscriptionId}`,
    object: 'invoice',
    customer: customerId,
    subscription: subscriptionId,
    status,
    paid: status === 'paid',
  }
}

export async function sendSubscriptionCreatedWebhook(
  request: APIRequestContext,
  opts: SubscriptionWebhookData & { eventId?: string; invoiceStatus?: 'paid' | 'open' }
): Promise<WebhookResult> {
  const now = Math.floor(Date.now() / 1000)
  return sendStripeWebhook({
    request,
    eventType: 'customer.subscription.created',
    eventId: opts.eventId,
    data: {
      id: opts.subscriptionId,
      object: 'subscription',
      customer: opts.customerId,
      status: opts.status ?? 'active',
      latest_invoice: latestInvoice(
        opts.subscriptionId,
        opts.customerId,
        opts.invoiceStatus ?? 'paid'
      ),
      items: {
        data: [
          {
            price: {
              id: opts.priceId ?? PRICE_PRO,
            },
            current_period_start: now,
            current_period_end: now + 30 * 24 * 3600,
          },
        ],
      },
      cancel_at_period_end: false,
      metadata: { user_id: opts.userId, plan: opts.plan ?? 'PRO' },
    },
  })
}

interface SubscriptionUpdatedOptions {
  customerId: string
  subscriptionId: string
  userId: string
  priceId?: string
  status?: string
  /**
   * Unix seconds at which Stripe will end the subscription: "Cancel plan" in
   * the customer portal. The event has the shape of a subscription in
   * flexible billing mode, which Stripe creates by default since API version
   * 2025-09-30: `cancel_at` is set and `cancel_at_period_end` stays false.
   */
  cancelAt?: number
  eventId?: string
}

export async function sendSubscriptionUpdatedWebhook(
  request: APIRequestContext,
  opts: SubscriptionUpdatedOptions
): Promise<WebhookResult> {
  const now = Math.floor(Date.now() / 1000)
  return sendStripeWebhook({
    request,
    eventType: 'customer.subscription.updated',
    eventId: opts.eventId,
    data: {
      id: opts.subscriptionId,
      object: 'subscription',
      customer: opts.customerId,
      status: opts.status ?? 'active',
      latest_invoice: latestInvoice(opts.subscriptionId, opts.customerId),
      items: {
        data: [
          {
            price: {
              id: opts.priceId ?? PRICE_PRO,
            },
            current_period_start: now,
            current_period_end: now + 30 * 24 * 3600,
          },
        ],
      },
      cancel_at_period_end: false,
      cancel_at: opts.cancelAt ?? null,
      metadata: { user_id: opts.userId },
    },
  })
}

export async function sendSubscriptionDeletedWebhook(
  request: APIRequestContext,
  opts: {
    customerId: string
    subscriptionId: string
    userId: string
    eventId?: string
  }
): Promise<WebhookResult> {
  const now = Math.floor(Date.now() / 1000)
  return sendStripeWebhook({
    request,
    eventType: 'customer.subscription.deleted',
    eventId: opts.eventId,
    data: {
      id: opts.subscriptionId,
      object: 'subscription',
      customer: opts.customerId,
      status: 'canceled',
      canceled_at: now,
      ended_at: now,
      items: {
        data: [
          {
            price: { id: PRICE_PRO },
            current_period_start: now - 30 * 24 * 3600,
            current_period_end: now,
          },
        ],
      },
      cancel_at_period_end: false,
      metadata: { user_id: opts.userId },
    },
  })
}

/**
 * Send invoice.payment_failed for a customer's specific subscription.
 *
 * Consumed by the "negative path: payment failed" E2E test on the
 * `subscription.spec.ts` flow (issue #856). Pass the same subscriptionId
 * you used to activate PRO so the backend's
 * `StripeWebhookController::handlePaymentFailed` can resolve the user.
 */
export async function sendPaymentFailedWebhook(
  request: APIRequestContext,
  opts: { customerId: string; subscriptionId?: string; eventId?: string }
): Promise<WebhookResult> {
  return sendStripeWebhook({
    request,
    eventType: 'invoice.payment_failed',
    eventId: opts.eventId,
    data: {
      id: `in_${randomUUID()}`,
      object: 'invoice',
      customer: opts.customerId,
      subscription: opts.subscriptionId ?? `sub_${randomUUID()}`,
      amount_due: 1999,
      amount_paid: 0,
      status: 'open',
    },
  })
}
