> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 2: Administration, Security & Billing (6/9)**  
> **← Previous:** [2.5 Self-Hosted Billing (Stripe)](BILLING_SELFHOST.md) · **Next:** [2.7 Model Catalog & Pricing Maintenance →](PRICING_MAINTENANCE.md)

# Payment Channels & Subscription Source

> **In this guide:** How subscription entitlements work across Web (`stripe`), iOS (`apple`), and Android (`google`), why store prices include a ~30% commission markup, how server-side receipt verification prevents cross-channel conflicts, and how signup/payment abuse guards work.

> A Synaplan subscription is either **ACTIVE** or not, and it is owned by **exactly one
> channel** at a time. The server is the single source of truth for entitlement.

This document explains the channel-aware billing model, the ≈30 % store-commission assumption,
and the product mapping that powers it. It is the human-readable companion to
`App\Service\Billing\BillingService`, `App\Service\Iap\IapPricingService`, and the subscription `source` field.

## The three channels

| Channel | `source` | Where it can be bought | Manage URL |
|---------|----------|------------------------|------------|
| Stripe (web) | `stripe` | **Web only** — hosted Stripe Checkout | On-demand billing portal (`POST /api/v1/subscription/portal`) |
| Apple IAP | `apple` | **App only** — StoreKit | `https://apps.apple.com/account/subscriptions` |
| Google IAP | `google` | **App only** — Play Billing | `https://play.google.com/store/account/subscriptions` |

- **Web buys via Stripe only.** The app must never open the Stripe web checkout
  (Apple 3.1.1 / Google Play). Enforced client-side (`SubscriptionView.vue`, native guard) and
  server-side.
- **The app buys via native IAP only.**
- **One owner at a time (block-cross).** If a user already has an ACTIVE subscription from
  channel A, purchasing via channel B is refused — server-enforced on **both** the Stripe
  checkout endpoint (HTTP 409 `SUBSCRIPTION_OWNED_BY_OTHER_CHANNEL`) and the IAP validation
  endpoint (HTTP 409 `IAP_OWNERSHIP_CONFLICT`). The UI explains where to manage the existing
  subscription.

## What each channel lists

`GET /api/v1/subscription/plans` answers for the channel the request comes from
(`App\Service\Billing\PlanCatalogue`). The app adds `Synaplan Mobile V<major>.<minor>[.<patch>]`
to its User-Agent (`ClientContextResolver`), so the server fixes the list for every build of
the app, the builds already in the stores included.

| Caller | Lists | Never lists |
|--------|-------|-------------|
| The app | The plans with a store product (`iapProductId`): Legacy Pro, Team and Business, each where its `IAP_PRODUCT_*` is set | A plan without a store product, so the seats EDU, CORE and PRO |
| Every other caller (web, API) | The plans with a Stripe price (`stripePriceId`) | A plan without a Stripe price, and Legacy Pro |

- **The store's Pro is Legacy Pro.** The store product `IAP_PRODUCT_PRO` was created before the
  seats. A purchase or a renewal of it grants Legacy Pro (`LPRO`), so the app lists Legacy Pro
  with that product and `IAP_STORE_PRICE_PRO` as its `appPrice`. Its `name` is the name of its
  plan row, as for every plan. It never carries a Stripe price: no Stripe checkout may buy
  Legacy Pro.
- **The seats have no store product yet.** EDU, CORE and PRO are sold through Stripe only, and
  the app does not list them.
- **An account has one payer.** When the app asks for a signed-in account that Stripe or a
  partner bills, `plans` is empty: there is nothing to buy in the app. A guest, an account
  that nobody bills, and an account that an app store bills get the store's list. The payer is
  the one the reload reads (`ReloadPayer`): a running Stripe subscription is Stripe, an ended
  one is nobody. The route stays public; the account is read only when the request is signed in.
- **A plan can be kept for the app.** `CONFIG_BILLING_APP_ONLY_PLANS=TEAM,BUSINESS` takes these
  plans off every other caller's list and refuses their Stripe checkout, with their
  `STRIPE_PRICE_*` still filled (`App\Service\Billing\AppOnlyPlans`). Do not empty the slot for
  this: it maps the renewals of the people who bought the plan on the web to their level.
- A plan whose row an operator deactivated is in neither list. `stripeConfigured` and
  `iapConfigured` keep their meaning: whether each channel is set up at all.
- The web page and the app filter the answer once more (`useSubscriptionPurchase`): the app
  keeps the plans with an `iapProductId`, the web the plans with a `stripePriceId`. So a newer
  app against an older server lists no plan it cannot buy.

The User-Agent picks the list a client is shown, never what may be bought: the Stripe checkout
and the store receipt check keep their own rules.

## Stripe payment methods — SEPA is off

`STRIPE_PAYMENT_METHODS` is the allow-list forwarded to Stripe Checkout for
subscriptions and top-ups. `backend/.env.example` sets `card,link,klarna`, so
`sepa_debit` is **not** in it. The variable has no default in the code: while it is
empty, no list is sent and Checkout offers every method the Stripe account has
switched on, SEPA included. The self-host stack in `deploy/` leaves it empty.

A SEPA Direct Debit mandate is accepted by Stripe before any money moves. The first
debit settles in 1–14 working days and can still be returned afterwards, yet
`customer.subscription.created` fires immediately and the subscription is `active` from
that moment. Until 2026-10-24 the tier was granted on that event — so an account was
unlocked on an unverified IBAN. That day the window was used to open several hundred
BUSINESS/TEAM accounts within minutes with fake mandates. The response on the live
cluster was: `sepa_debit` removed from the NFS `.env`, backend recreated node by node,
the burst cohort's passwords replaced with random values, their login tokens deleted,
their API keys removed and the cohort set back to the free tier.

What is in place since then (so SEPA *can* come back once the operator decides to):

1. **A paid tier is granted only for a settled payment** (`App\Service\Billing\StripeEntitlement`):
   the subscription must be `active` *and* its latest invoice `paid` (a trial counts as
   the operator's decision). `customer.subscription.created` / `updated` record the
   subscription and the pending plan (`BPAYMENTDETAILS.subscription.plan`,
   `settled: false`) but leave the tier alone; `invoice.payment_succeeded` is the event
   that grants it — for a card within the same second, for SEPA when the bank confirms.
   `POST /api/v1/subscription/sync` applies the same rule and answers
   `status: payment_pending` for an unsettled subscription. The entitlement never lowers
   a tier (that stays with `subscription.deleted` / "no active subscription") and never
   touches an ADMIN account.
2. **Account-creation limits and a kill switch** (`App\Service\Auth\SignupGuard`): per client
   IP (`SIGNUP_IP_LIMIT`, default 5 per hour), installation-wide (`SIGNUP_GLOBAL_LIMIT`,
   default 20 per 10 minutes), Stripe checkouts per IP (`CHECKOUT_IP_LIMIT`, default 10 per
   hour), and **Pause sign-up** under Admin → Configuration → Authentication (BCONFIG
   `SIGNUP.PAUSED`, or `SIGNUP_PAUSED` in the environment), effective without a restart.
   The limits cover the email form and every Google/GitHub/Apple callback that would
   create an account; existing accounts are never throttled.
3. **A human check on every sign-up path** (`App\Service\Auth\SignupChallenge`): Cloudflare
   Turnstile when `TURNSTILE_SITE_KEY` + `TURNSTILE_SECRET_KEY` are set, otherwise
   reCAPTCHA v3, both failing closed. The browser obtains the token before the OAuth
   redirect too; the provider's `/login` start records a passed check in the signed OAuth
   state and the callback refuses a *new* account without it (`OAuthSignupGate`). 84 % of
   the fake accounts came through "Sign in with Google", which had no check before.
4. **An operator alert** (`App\Service\Auth\SignupAnomalyAlert`) to `APP_ADMIN_EMAIL` (fallback
   `APP_SENDER_EMAIL`), once per hour per signal, when the installation-wide limit trips or
   more than `PAID_SIGNUP_ALERT_LIMIT` accounts younger than a day receive a paid tier
   within an hour. Every signal is also logged at `critical`.

Still open before re-enabling SEPA: the subscription page should say "your plan starts
when your bank confirms the payment" for a `settled: false` subscription (today no
asynchronous method is offered, so the state cannot occur), and Stripe Radar rules for
new customers are a dashboard setting outside this repository.

The test `SubscriptionControllerStripeOutboundTest` fails if `sepa_debit` reappears in
the outbound Checkout call, so re-enabling it is an explicit, reviewed change.

## `source` field (migration-free)

The owning channel lives in `BPAYMENTDETAILS.subscription.source` (`stripe` | `apple` | `google`).
No schema migration was needed — it is a key inside the existing JSON column.

**Backfill-on-read:** a legacy subscription written before `source` existed always came from
Stripe (the only pre-IAP channel), so `User::getSubscriptionSource()` reports `stripe` for any
subscription that has a `stripe_subscription_id` or a `status` but no explicit `source`. New
Stripe subscriptions stamp `source: 'stripe'` explicitly (webhook + sync).

The unified status endpoint `GET /api/v1/subscription/status` returns:

```jsonc
{
  "active": true,            // unified entitlement truth (any valid channel)
  "tier": "PRO",             // entitled tier (alias of legacy `plan`)
  "source": "stripe",        // owning channel
  "manageUrl": null,         // Apple/Google system URL; null for Stripe (use /portal)
  "cancelAtPeriodEnd": false
  // … legacy keys (status, nextBilling, cancelAt, stripeSubscriptionId, paymentFailed) unchanged
}
```

## The ≈30 % store-commission assumption

Apple and Google treat AI subscriptions as digital goods, so **IAP is mandatory in the app** and
the store keeps a commission:

- **≈30 %** standard.
- **15 %** may apply: Apple Small Business Program (first $1M/yr) and Google auto-renewing subs
  after the subscriber's first paid year.

**Therefore the STORE price for each tier must BAKE IN that commission** so the net revenue is
comparable to the Stripe (web) price. Concretely: the web (Stripe) price and the store (IAP) price
are configured **independently per channel**, and the store price is set higher to absorb the cut.

Store EUR price points are operator-configurable via `IAP_STORE_PRICE_{PRO,TEAM,BUSINESS}`
(must match App Store Connect / Play Console). `GET /api/v1/subscription/plans` exposes them as
`appPrice`. If a tier's store price is `0`, the fallback is
`price × (1 + IAP_PRICE_MARKUP_PERCENT/100)` (default markup `30`), snapped to the nearest x.99
price point, never below the web price:

- the **web** always displays the plain `price`;
- the **native app** displays the store's own localized price once its catalogue is loaded, and
  `appPrice` as the fallback before that — the cheaper web price is never shown in the app
  (anti-steering).

| Tier | Web reference price (Stripe) | App / ASC price (EUR, DE) |
|------|------------------------------|---------------------------|
| Legacy Pro (store product "Pro") | €19.95 (no longer sold on the web) | **€24.99** (decided 2026-07-20; slightly under pure 30 % pass-through) |
| TEAM | €49.95 | €64.99 |
| BUSINESS | €99.95 | €129.99 |

When creating the store products in App Store Connect / Play Console, set exactly these
`IAP_STORE_PRICE_*` price points — the store price is what the buyer actually pays and what the
app shows once loaded.

> Finance/tax note: on web, Synaplan is Merchant of Record (Stripe Tax/OSS handles VAT). On IAP,
> Apple/Google are MoR — they collect/remit consumer VAT and pay net after their 15–30 %. Book
> revenue per channel separately. B2B invoices with a buyer VAT-ID are only available on
> web/Stripe (IAP issues simple consumer receipts) — inform in-app, do not actively steer.

## Product ID ↔ tier mapping

| Side | Maps | Implemented by |
|------|------|----------------|
| Stripe | price ID → tier | `SubscriptionController::mapPriceIdToLevel()` |
| IAP | store product ID → tier | `IapPricingService::mapProductIdToLevel()` |

IAP product IDs are configured via env (`IAP_PRODUCT_PRO` / `_TEAM` / `_BUSINESS`) and default to
**empty**, so web-only / open-source deployments keep IAP **off**
(`IapPricingService::isConfigured()` is false, mirroring `BillingService::isEnabled()` for Stripe).
A deployment that sells through the stores must set all three explicitly. `IAP_PRODUCT_PRO`
grants Legacy Pro; the seats have no store product yet.
`GET /api/v1/subscription/plans` exposes the resolved `iapProductId` per tier (null for a tier
without a product) plus an `iapConfigured` flag so the app knows whether to offer a purchase.
The app's list holds only the tiers with a product (see "What each channel lists").

> Do not reintroduce sample product IDs as defaults. The previous
> `com.synaplan.app.<tier>.monthly` "placeholder convention" collided with the real App Store
> Connect IDs, so a fully configured production deployment reported `iapConfigured: false`.

## Server-side IAP validation (Epic 5.4)

The server **always re-verifies** a receipt before granting a tier — it never trusts a client
success callback or a raw notification payload. Three endpoints under `/api/v1/iap`:

| Endpoint | Auth | Purpose |
|----------|------|---------|
| `POST /verify` | Bearer | Redeem a fresh purchase for the signed-in user. Apple: verify the StoreKit 2 transaction JWS. Google: query `purchases.subscriptionsv2`. |
| `POST /apple/notifications` | Apple signature | App Store Server Notifications V2 (renew/cancel/refund/grace) — JWS + cert-chain verified. |
| `POST /google/notifications` | Pub/Sub push | Real-time Developer Notifications — the purchase state is **re-queried** from Google (truth from the API, not the message). |

Guarantees enforced in `MobilePurchaseService`:

- **User-bound entitlement.** A verified purchase is written to the authenticated user only.
- **Replay protection.** A receipt's stable id (Apple `original_transaction_id` / Google
  `purchase_token`) maps to exactly one account; a receipt already owned by another user is
  rejected (`IAP_OWNERSHIP_CONFLICT`). Re-redeeming on the same account is idempotent.
  The id is also kept in `BPAYMENTDETAILS.iap_purchases`, which a later Stripe subscription does
  not replace, and the ownership check runs under a lock on the purchase, so two accounts
  presenting one receipt at the same moment cannot both pass.
- **This app only.** An Apple transaction whose bundle id differs from `IAP_APPLE_BUNDLE_ID` is
  rejected. Apple signs every app's transactions with the same chain, and product ids are unique
  only within one app.
- **A refund is final for the refunded receipt.** The transaction a device holds was signed before
  the refund and still verifies. Once the store has reported the refund, only a receipt signed
  after it is granted (a new purchase is; the old receipt is not). This depends on the refund
  notification reaching `/apple/notifications`.
- **No unsigned environments in production.** `IAP_APPLE_ENVIRONMENT=Xcode` / `LocalTesting` skip
  signature checks and are refused unless `APP_ENV` is `dev` or `test`; Apple IAP then reports
  itself as not configured.
- **PENDING never unlocks.** Google deferred/SCA purchases are accepted but not granted until the
  confirming RTDN arrives.
- **Google `acknowledge`** is called within the 3-day window once access is granted (else Google
  auto-refunds). Apple needs no acknowledgement.
- **Renew/cancel/refund/grace/hold** flow through the same `applyEntitlement()` core via
  notifications, so state changes apply without the app open; a notification never resurrects a
  subscription the user no longer owns (channel check).

Verification is delegated to `AppleReceiptVerifierInterface` / `GooglePlayVerifierInterface`
seams, so the business logic is fully unit-tested with fakes — **no real store calls, keys, or
accounts needed** for the test suite. Both verifiers report *not-configured* until their env
credentials are set (`IAP_APPLE_*` / `IAP_GOOGLE_*`), in which case `/api/v1/iap/*` returns 503 —
web-only / open-source deployments keep working untouched.

## Status of the implementation

| Part | Status |
|------|--------|
| 5.1 `source` model + unified ACTIVE status + manage URL | ✅ implemented + tested |
| 5.2 channel gating (no Stripe redirect in app) + block-cross + anti-steering guard | ✅ implemented + tested |
| 5.4 self-hosted IAP receipt validation (verify endpoint + Apple ASSN v2 / Google RTDN) | ✅ implemented + unit-tested (mocked stores); needs store accounts/keys to go live |
| 5.5 channel-aware pricing config + IAP product↔tier mapping + this doc | ✅ implemented + tested |
| 5.3 native IAP frontend (store billing plugin) | ✅ implemented — `nativeIap.ts` + `cordova-plugin-purchase`(+`-storekit2`); wired into `SubscriptionView` (purchase/restore) and onboarding (store prices); needs on-device QA with real store products |
| 5.6 infra & secrets (Pub/Sub, keys) | ⏳ see `synaplan-apps/docs/LAUNCH_CHECKLIST.md` |

### Display prices are operator-configurable

`GET /api/v1/subscription/plans` reads name, monthly price, and currency from the
`BSUBSCRIPTIONS` table (falling back to compiled defaults when a tier row is missing);
deactivated rows (`BACTIVE = 0`) hide the tier. Admins edit prices/currency in the
admin panel ("Subscription Plans" tab, `PATCH /api/v1/admin/subscriptions/{id}`), so a
self-hosted install shows its own prices in onboarding and on the subscription page.
Inside the native app the **store's localized price wins** (it is what the user is
actually charged); the server price is the fallback and the web's only source.

The same answer carries `includedBudget`: the usage a plan includes each billing month,
read from the cost budget of its row (0 is "no limit", null is "no row yet"). The cards of
the seats EDU, CORE and PRO show it as their included usage, so an operator who changes
a budget changes the card with it. No amount is written into a locale file. The budget is
counted in euros, so the card shows it in euros even when the price is set in another
currency. A card says that the seat reloads itself only when the install reloads
automatically and the budget is above 0: a seat without a limit has nothing to reload.

Creating the actual store products, sandbox testers, the real prices and the validation
credentials is account-bound and is tracked in `synaplan-apps/docs/LAUNCH_CHECKLIST.md`.

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 2: Administration, Security & Billing (6/9)**  
> **← Previous:** [2.5 Self-Hosted Billing (Stripe)](BILLING_SELFHOST.md) · **Next:** [2.7 Model Catalog & Pricing Maintenance →](PRICING_MAINTENANCE.md)
