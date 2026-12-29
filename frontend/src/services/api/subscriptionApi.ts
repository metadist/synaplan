// Subscription API service
import type { z } from 'zod'
import {
  GetSubscriptionBudgetResponseSchema,
  GetSubscriptionPlansResponseSchema,
  GetSubscriptionReloadCardResponseSchema,
  GetSubscriptionReloadGetResponseSchema,
  GetSubscriptionReloadHistoryResponseSchema,
  PostSubscriptionReloadCancelResponseSchema,
  PostSubscriptionReloadInvoiceResponseSchema,
  PostSubscriptionReloadNowResponseSchema,
  PostSubscriptionReloadRetryResponseSchema,
  PostSubscriptionTopupConfirmResponseSchema,
  PostSubscriptionTopupResponseSchema,
  PostIapVerifyResponseSchema,
  PutSubscriptionReloadSaveResponseSchema,
} from '@/generated/api-schemas'
import { httpClient } from './httpClient'

/**
 * Public plan catalogue: `plans` carry the operator-configured display price
 * (from BSUBSCRIPTIONS) plus the per-channel purchase identifiers. Inferred
 * from the generated schema (per AGENTS.md: never hand-write interfaces for
 * API responses).
 */
export type SubscriptionPlansResponse = z.infer<typeof GetSubscriptionPlansResponseSchema>
export type SubscriptionPlan = SubscriptionPlansResponse['plans'][number]

export interface CheckoutSession {
  sessionId: string
  url: string
}

export interface SubscriptionStatus {
  hasSubscription: boolean
  /**
   * MOBILE-APP SEAM (Epic 5.1): unified entitlement truth — true when any
   * channel (Stripe / Apple / Google) has a currently-valid subscription.
   */
  active?: boolean
  plan: string
  /** Alias of `plan` (the entitled tier). */
  tier?: string
  /**
   * The channel that owns the subscription. Web buys via Stripe; the app via
   * Apple/Google IAP. Legacy Stripe subs report `'stripe'` (backfilled), and
   * exactly one channel owns an active subscription at a time.
   */
  source?: 'stripe' | 'apple' | 'google' | null
  /**
   * Where to manage the subscription for IAP channels (Apple/Google system
   * settings). Null for Stripe — call `createPortalSession()` instead.
   */
  manageUrl?: string | null
  /**
   * True when the subscription ends with its current period: an app-store
   * subscription with auto-renew off, or a Stripe subscription in classic
   * billing mode. A Stripe subscription cancelled in the customer portal
   * under flexible billing mode keeps this false and has `cancelAt` instead.
   */
  cancelAtPeriodEnd?: boolean
  status?: string
  /**
   * Unix timestamp (seconds since epoch) of the next billing date, or
   * `null` when the subscription is not in a billable state.
   *
   * Per Copilot review on PR #931, this used to be typed as `string`
   * which silently hid the actual `number | null` shape coming back
   * from Stripe webhook payloads. `formatDate()` already accepts both
   * shapes, but other callers branching on `typeof` would have been
   * unsafe. Mirrors the OpenAPI annotation on
   * `SubscriptionController::getSubscriptionStatus`.
   */
  nextBilling?: number | null
  /**
   * Unix timestamp (seconds) at which Stripe ends the subscription, or `null`
   * when Stripe has no end scheduled. App-store subscriptions never have it.
   */
  cancelAt?: number | null
  stripeSubscriptionId?: string | null
  /**
   * Set by the backend when an `invoice.payment_failed` webhook fires.
   * The user keeps access during Stripe's smart-retry window, but the
   * SubscriptionView surfaces a dedicated warning so they can update
   * their card before access is revoked (issue #856).
   */
  paymentFailed?: boolean
}

export interface PortalSession {
  url: string
}

/**
 * MOBILE-APP SEAM (Epic 5.4): result of server-side IAP receipt validation.
 * The server is the single source of truth — the app shows the outcome but
 * never grants a tier itself. Inferred from the generated schema (per
 * AGENTS.md: never hand-write interfaces for API responses).
 */
export type IapVerifyResult = z.infer<typeof PostIapVerifyResponseSchema>

// Inferred from the generated Zod schemas (per AGENTS.md: never hand-write
// interfaces for API responses).
export type TopupSession = z.infer<typeof PostSubscriptionTopupResponseSchema>
export type TopupConfirmation = z.infer<typeof PostSubscriptionTopupConfirmResponseSchema>

export type BudgetStatus = z.infer<typeof GetSubscriptionBudgetResponseSchema>

/** The person's reload: its amount, the reload in flight, and whether the limit dialog offers one. */
export type ReloadSettings = z.infer<typeof GetSubscriptionReloadGetResponseSchema>
/** Where a reload stands after it was started or retried. */
export type ReloadCharge = z.infer<typeof PostSubscriptionReloadNowResponseSchema>
/** The reloads of the account, newest first. */
export type ReloadHistory = z.infer<typeof GetSubscriptionReloadHistoryResponseSchema>
export type ReloadHistoryRow = ReloadHistory['reloads'][number]
/** The saved payment method a reload charges, as far as a person may see it. */
export type ReloadCard = z.infer<typeof GetSubscriptionReloadCardResponseSchema>
/**
 * The numbers a person sets for their reload, in whole euros: what one
 * reload adds, the budget left at which the automated reload starts, and
 * how many automated reloads a billing month may have. One that is left
 * out stays as the server holds it.
 */
export type ReloadNumbers = { amountEur?: number; triggerEur?: number; maxPerPeriod?: number }

export const subscriptionApi = {
  async getPlans(): Promise<SubscriptionPlansResponse> {
    return httpClient('/api/v1/subscription/plans', {
      method: 'GET',
      schema: GetSubscriptionPlansResponseSchema,
    })
  },

  async createCheckoutSession(planId: string): Promise<CheckoutSession> {
    return httpClient<CheckoutSession>('/api/v1/subscription/checkout', {
      method: 'POST',
      body: JSON.stringify({ planId }),
    })
  },

  async getSubscriptionStatus(): Promise<SubscriptionStatus> {
    return httpClient<SubscriptionStatus>('/api/v1/subscription/status', {
      method: 'GET',
    })
  },

  async createPortalSession(): Promise<PortalSession> {
    return httpClient<PortalSession>('/api/v1/subscription/portal', {
      method: 'POST',
    })
  },

  /**
   * MOBILE-APP SEAM (Epic 5.4): validate a native in-app purchase server-side
   * and (if valid) grant the tier. Called from the IAP plugin's validator hook;
   * `receipt` is the Apple signed-transaction JWS or the Google purchase token.
   */
  async verifyIapPurchase(input: {
    platform: 'apple' | 'google'
    receipt: string
    productId?: string
  }): Promise<IapVerifyResult> {
    return httpClient('/api/v1/iap/verify', {
      method: 'POST',
      body: JSON.stringify(input),
      schema: PostIapVerifyResponseSchema,
    })
  },

  /**
   * Current cost-budget status (markup-aware, incl. period top-ups).
   */
  async getBudget(): Promise<BudgetStatus> {
    return httpClient('/api/v1/subscription/budget', {
      method: 'GET',
      schema: GetSubscriptionBudgetResponseSchema,
    })
  },

  /** The signed-in account's reload settings and the state of its open reload. */
  async getReload(): Promise<ReloadSettings> {
    return httpClient('/api/v1/subscription/reload', {
      method: 'GET',
      schema: GetSubscriptionReloadGetResponseSchema,
    })
  },

  /**
   * Store the person's reload choice: the numbers of the reload, the
   * automated reload, or both. Switching `auto` on is their consent to be
   * charged without a click, so only a click of the person sends it.
   * Answers the settings as they are stored afterwards.
   */
  async saveReload(choice: ReloadNumbers & { auto?: boolean }): Promise<ReloadSettings> {
    return httpClient('/api/v1/subscription/reload', {
      method: 'PUT',
      body: JSON.stringify({
        ...(choice.amountEur === undefined ? {} : { amount_eur: choice.amountEur }),
        ...(choice.triggerEur === undefined ? {} : { trigger_eur: choice.triggerEur }),
        ...(choice.maxPerPeriod === undefined ? {} : { max_per_period: choice.maxPerPeriod }),
        ...(choice.auto === undefined ? {} : { auto: choice.auto }),
      }),
      schema: PutSubscriptionReloadSaveResponseSchema,
    })
  },

  /** The last reloads of the account, with what each one added. */
  async getReloadHistory(): Promise<ReloadHistory> {
    return httpClient('/api/v1/subscription/reload/history', {
      method: 'GET',
      schema: GetSubscriptionReloadHistoryResponseSchema,
    })
  },

  /** The saved card or Link a reload charges. `known` is false when the provider did not say. */
  async getReloadCard(): Promise<ReloadCard> {
    return httpClient('/api/v1/subscription/reload/card', {
      method: 'GET',
      schema: GetSubscriptionReloadCardResponseSchema,
    })
  },

  /** The page of one reload's invoice at the payment provider, asked for at this moment. */
  async getReloadInvoiceUrl(reloadId: number): Promise<string> {
    const answer = await httpClient('/api/v1/subscription/reload/invoice', {
      method: 'POST',
      body: JSON.stringify({ reload_id: reloadId }),
      schema: PostSubscriptionReloadInvoiceResponseSchema,
    })
    return answer.url
  },

  /**
   * End an open reload that was not paid: its invoice is taken back. One
   * that was paid in the meantime is credited instead, and the answer says
   * `paid`.
   */
  async cancelReload(reloadId: number | null): Promise<ReloadCharge> {
    return httpClient('/api/v1/subscription/reload/cancel', {
      method: 'POST',
      body: JSON.stringify(reloadId === null ? {} : { reload_id: reloadId }),
      schema: PostSubscriptionReloadCancelResponseSchema,
    })
  },

  /**
   * Reload the usage budget now. `amountEur` is the amount the person saw
   * on the button; the server refuses the call when another amount applies.
   */
  async reloadNow(amountEur: number): Promise<ReloadCharge> {
    return httpClient('/api/v1/subscription/reload/now', {
      method: 'POST',
      body: JSON.stringify({ amount_eur: amountEur }),
      schema: PostSubscriptionReloadNowResponseSchema,
    })
  },

  /**
   * Ask how a reload stands, and charge it once more while it is open.
   * `amountEur` is the amount of that reload as the person saw it; the
   * server refuses the call when the open reload charges another amount.
   * `reloadId` names the reload the dialog started, so the answer is about
   * that one also after it was paid: then nothing is charged.
   */
  async retryReload(amountEur: number, reloadId: number | null): Promise<ReloadCharge> {
    return httpClient('/api/v1/subscription/reload/retry', {
      method: 'POST',
      body: JSON.stringify({
        amount_eur: amountEur,
        ...(reloadId === null ? {} : { reload_id: reloadId }),
      }),
      schema: PostSubscriptionReloadRetryResponseSchema,
    })
  },

  /**
   * Start the one €100 usage top-up. The checkout page charges that amount.
   */
  async createTopupSession(): Promise<TopupSession> {
    return httpClient('/api/v1/subscription/topup', {
      method: 'POST',
      body: JSON.stringify({}),
      schema: PostSubscriptionTopupResponseSchema,
    })
  },

  /**
   * Ask the server whether this checkout is paid and credited. The page
   * shows success only for `credited`.
   */
  async confirmTopup(sessionId: string): Promise<TopupConfirmation> {
    return httpClient('/api/v1/subscription/topup/confirm', {
      method: 'POST',
      body: JSON.stringify({ session_id: sessionId }),
      schema: PostSubscriptionTopupConfirmResponseSchema,
    })
  },

  async syncFromStripe(): Promise<{
    success: boolean
    level: string
    status: string
    message?: string
  }> {
    return httpClient<{ success: boolean; level: string; status: string; message?: string }>(
      '/api/v1/subscription/sync',
      {
        method: 'POST',
      }
    )
  },
}
