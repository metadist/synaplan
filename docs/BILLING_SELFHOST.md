> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 2: Administration, Security & Billing (5/9)**  
> **← Previous:** [2.4 Outbound Traffic & Egress Control](EGRESS.md) · **Next:** [2.6 Payment Channels & Store IAP →](PAYMENTS_CHANNELS.md)

# Billing on a Self-Hosted Install (Stripe)

> **In this guide:** Why Synaplan ships with billing turned off (unrestricted open-source mode), and how to connect your own Stripe account if you host Synaplan for paying customers.

Synaplan ships with billing **off**. Without Stripe credentials the install runs
in open-source mode: no upgrade prompts, no subscription routes, and no
cost-budget gate. That is the state every self-host and every marketplace image
starts in, and most operators never need to change it.

Usage limits are a separate switch, because your provider keys pay for every
answer. A **new installation** applies the plan limits even without billing and
gives the Free plan (level `New`) no usage at all: a stranger who signs up, or
an account you create, cannot use AI until you change its level under
**Users** to Pro, Team or Business. The switch is
**Admin → Configuration → Authentication → `PLAN_LIMITS_WITHOUT_BILLING`**;
turn it off for unlimited usage for every account. An installation set up
before this default keeps unlimited usage without billing.

If you run Synaplan **for other people** and want to charge them, you can switch
billing on with your own Stripe account. You are then the merchant of record —
the money goes to you, we are not involved in the payment and take no cut.

## What "billing off" actually means

`BillingService::isEnabled()` returns `false` while `STRIPE_SECRET_KEY` is
empty or still a placeholder (`sk_test_your_key_here`), or while no
`STRIPE_PRICE_<LEVEL>` slot holds a price id (`price_pro_monthly` and the
like count as empty). Everything downstream reads that one flag:

| Area | Behaviour with billing off |
|------|----------------------------|
| Rate limits (`RateLimitService`) | `unlimited` for every user, unless `PLAN_LIMITS_WITHOUT_BILLING` is on (the default of a new installation) |
| Storage quota (`StorageQuotaService`) | effectively unbounded, with the same exception |
| Cost-budget gate | never enforced. The switch is **Admin → Configuration → Authentication → `COST_BUDGET_GATE_ENABLED`** (a saved value replaces the environment variable). It still does nothing until Stripe billing is set up. |
| Embedding-model switch, BYO provider keys, historical email import | open to every user level |
| Subscription routes, Stripe checkout, upgrade CTAs | hidden |

Because the tier checks hang off that single flag, a `NEW` user on an install
without billing has the same feature set as an admin; only the amount of usage
can be limited. Do not re-add a tier check
that bypasses `PremiumFeatureGate` — that is what makes the open-source mode
trustworthy.

## Requirements before you switch it on

- **A public HTTPS domain.** Stripe Checkout builds its `success_url` and
  `cancel_url` from `FRONTEND_URL`, and Stripe must be able to reach your
  webhook endpoint from the internet. A `localhost` or IP-only install cannot
  complete a checkout.
- **A Stripe account** in a country Stripe supports, with the tax and payout
  settings you need. Consult your own tax advice — subscriptions you sell are
  your revenue and your VAT obligation.

## Setup

### 1. Create products and prices in Stripe

In the Stripe Dashboard, create one recurring product per plan you want to sell
(the seats EDU, CORE, and PRO; Team and Business are still there for installs
that sell them) and copy each **price ID** (`price_…`, not the product ID). You
do not have to offer all of them; a plan whose slot you leave empty cannot be
bought.

### 2. Put the credentials into your deployment

Add these to `deploy/.env` (or your platform's environment configuration):

```bash
STRIPE_SECRET_KEY=sk_live_…
STRIPE_PUBLISHABLE_KEY=pk_live_…
STRIPE_WEBHOOK_SECRET=whsec_…      # from step 3
STRIPE_PRICE_EDU=price_…
STRIPE_PRICE_CORE=price_…
STRIPE_PRICE_PRO=price_…
STRIPE_PRICE_TEAM=price_…
STRIPE_PRICE_BUSINESS=price_…
# Only when you sold the Pro plan before the seats: the price it was sold at.
STRIPE_PRICE_LPRO=price_…

APP_URL=https://chat.example.com
FRONTEND_URL=https://chat.example.com
```

Each slot takes the id of one price, and no two slots may hold the same id:
a payment is mapped back to its plan by the slot its price is in. With one id
in two slots the billing module reports itself unhealthy, names both
variables, and sells nothing until they differ. A payment on a price that
maps to no plan gives none and takes none: a subscriber who already has a
plan through Stripe keeps it, so a price id you replace in a slot does not
cost its subscribers their plan at the next renewal.

Then restart the stack so the new environment is picked up:

```bash
docker compose -f deploy/compose.yaml up -d
```

### 3. Register the webhook

In the Stripe Dashboard under **Developers → Webhooks**, add an endpoint:

```
https://<your-domain>/api/v1/stripe/webhook
```

Subscribe it to exactly the events Synaplan acts on:

```
checkout.session.completed
customer.subscription.created
customer.subscription.updated
customer.subscription.deleted
customer.subscription.paused
customer.subscription.resumed
invoice.payment_succeeded
invoice.payment_failed
invoice.paid
invoice.payment_action_required
invoice.voided
```

The last three belong to the reload invoice. `invoice.paid` reports a
reload invoice that was marked as paid without a payment through Stripe
(in the Dashboard, for money that arrived another way). This event
credits such a reload; for one the app had already given up, nothing else
does. The other two tell the app that a person has to confirm a payment,
or that an invoice was voided in the Dashboard.

Copy the signing secret into `STRIPE_WEBHOOK_SECRET`.

The endpoint is intentionally public and is authenticated by Stripe's signature
over that secret — a wrong or missing secret means every webhook is rejected,
so subscriptions would be paid for but never activated. Verify with a test event
from the dashboard before going live.

**A Stripe account shared with another app.** The webhook skips Checkout
Sessions, subscriptions and their invoices whose `metadata.source` names an
app listed in `ForeignStripeObject::SOURCES` (today `sismass`; an invoice
carries its subscription's metadata). Such an object never links a Synaplan
account, not even through a matching e-mail address. The other app sells its
own Stripe product, registers its own webhook endpoint, and sets the level of
its Synaplan accounts through `PATCH /api/v1/admin/users/{id}/level`.

### 4. Check the result

`GET /api/v1/config/runtime` reports `billing.enabled: true` once the
configuration is valid. From then on the subscription UI appears, tier limits
apply, and the plans from `BSUBSCRIPTIONS` are sold at your Stripe prices.

## Unpaid sign-ups

With `REGISTRATION_MODE=admission`, a visitor who signs up with a plan gets an
account in the state `pending_payment`. The Stripe webhook activates it when the
first invoice is paid. An account that is still pending **7 days** after sign-up
is deleted by `app:signup:reap-pending`, which the scheduler runs every hour.
It deletes through the regular account erasure, keeps any account that has a
subscription on record, and logs how many accounts it removed. To see what a
run would remove without deleting anything:

```bash
docker compose exec backend php bin/console app:signup:reap-pending --dry-run
```

In open mode no account is ever pending, so the command does nothing.

## Adjusting plans

Prices, monthly cost budgets and quotas are editable in **Admin → Subscriptions**
and stored in `BSUBSCRIPTIONS`. Note that the amount actually charged comes from
the Stripe price you created, not from that table — the table drives the
displayed price and the entitlements. Keep the two in sync.

A monthly cost budget of 0 means the plan has no budget limit. That holds
whatever the account bought on top: a top-up or a reload credit never turns
a plan without a limit into a limited one. Earlier releases limited such an
account to its top-up for the month the top-up was bought in. A top-up is no
longer sold to an account on such a plan: `POST /api/v1/subscription/topup`
answers `409` with the code `TOPUP_PLAN_UNLIMITED`.

The feature lists of the plans are part of the application (`PlanCatalogue`)
and cannot be changed from the admin UI. The plan list of the web offers a
plan when its row is active and its price slot is filled. The mobile app gets
the plans that have a store product instead (`docs/PAYMENTS_CHANNELS.md`,
"What each channel lists").

## Selling a plan only in the mobile app

`CONFIG_BILLING_APP_ONLY_PLANS` names the plans the web no longer sells and
the app still does, for example `TEAM,BUSINESS`. People who already pay for
such a plan through Stripe keep it.

1. Set the variable and restart the containers. Do this first: a plan that is
   active and not named here is on sale on the web at once.
2. Open the admin page "Subscription plans". The plans carry the mark "App
   only". Switch them to active if they were off.
3. Leave their `STRIPE_PRICE_*` filled. The slot maps the renewals of existing
   subscribers to their level.
4. Take their prices out of the plan list of the Stripe customer portal. The
   portal sells what its own settings list and does not ask this variable.

## Reload invoices

A reload is one Stripe invoice that the app creates and charges itself
(`docs/CONFIGURATION.md`, "Reload by hand"). What an operator should know
about it in the Dashboard:

- **What counts as paid.** The budget is credited when Stripe reports the
  invoice as `paid`, whoever paid it. That includes an invoice you mark as
  paid by hand in the Dashboard: do that only when the money arrived another
  way. The credit is the invoice total excluding tax, at most the amount of
  the reload.
- **A payment that arrives after a reload was given up is credited.** The
  app gives a reload up when Stripe does not answer, and takes the invoice
  back. An invoice that was paid by then cannot be taken back: the
  customer's balance paid it, or the person paid it on its page. When Stripe
  reports that invoice as `paid`, the credit goes to the reload it was made
  for, once. A reload the person started in the meantime is a reload of its
  own, with its own payment and its own credit. Nothing has to be refunded
  by hand.
- **No discount.** The invoice does not inherit a coupon of the customer.
  The person pays the amount the dialog shows.
- **A refund or a dispute does not take the credit back.** When you refund a
  reload invoice, or a customer wins a dispute over one, the credit stays on
  the account. Take it back yourself with
  `php bin/console app:billing:usage-adjust --user=ID --eur=X --reason=TEXT --operator=NAME`
  (a positive amount lowers what is left of the budget).
- **Voiding an open reload invoice** in the Dashboard ends that reload
  without credit, and the person can start a new one.
- **Automated reloads.** With `CONFIG_BILLING_AUTO_RELOAD=true` an account
  that agreed on its usage or billing page gets the same invoice without a
  click when its budget runs low (`docs/CONFIGURATION.md`, "Automated
  reload"). The person chooses the amount, at how much budget left it
  reloads, and how often in one billing month, up to
  `CONFIG_BILLING_RELOAD_MAX_PER_PERIOD`. The scheduler checks the accounts
  once a minute, next to the check after each usage. The
  charge is off-session, so allow that for cards in the Stripe account, and
  name the automatic charge in your terms. The switch is off by default: no
  account is charged without a click until you set it.
- **Who is told.** The person gets a receipt from the app for every credited
  reload, and you get one line at `APP_ADMIN_EMAIL`. Whether Stripe mails
  its invoice as well is the Stripe setting for emails about paid invoices.
- **Stripe Tax.** With `STRIPE_AUTOMATIC_TAX=true`, a customer without an
  address cannot be invoiced. The reload ends without a charge and the
  dialog sends the person to the customer portal to enter a billing address.
  Allow customers to update their billing address in the portal settings.

## Upgrading to the seats

The release that brings the seats EDU, CORE, and PRO changes what a level code
means. If your installation has paying users, read this before you update.

- **New levels.** `EDU`, `CORE`, a new `PRO`, and Legacy Pro (`LPRO`). Every
  account that was `PRO` is Legacy Pro after the update, with the same limits
  and the same models. Legacy Pro is never sold through Stripe again. To give
  someone one of the new seats, assign `EDU`, `CORE`, or `PRO`.
- **Before the update, move your Pro price.** Put the value of
  `STRIPE_PRICE_PRO` into `STRIPE_PRICE_LPRO`. Then create a price for each
  seat you want to sell and put it into `STRIPE_PRICE_EDU`,
  `STRIPE_PRICE_CORE`, and `STRIPE_PRICE_PRO`. A seat without a price is not
  sold. If you skip this step, nobody loses a plan, but PRO is not sold.
  While an account still pays for the Pro plan of before and
  `STRIPE_PRICE_LPRO` is empty, the billing module reports itself unhealthy
  and names `STRIPE_PRICE_LPRO`, PRO is left out of the plan list and its
  checkout is refused, and your Pro subscribers stay Legacy Pro at their
  renewal. Move the price and restart to end this.
- **Take the old Pro price out of the customer portal.** The customer portal
  lets a subscriber switch to any price on its list of plans. Open the
  portal settings in the Stripe Dashboard, remove the price of the Pro plan
  of before from that list, and list the prices of the seats you sell.
  Otherwise a subscriber of a seat can switch to the old price there and is
  on Legacy Pro, which is never sold through Stripe again.
- **Markup.** The default drops from 10 % to 2.5 %. If you relied on 10 %,
  set `CONFIG_BILLING_MARKUP_PERCENT=10` before the update. An installation
  that sets no variables stores `10` in the setting `BILLING.MARKUP_PERCENT`
  itself instead; the update stores no value. A value that is already stored
  is kept.
- **App stores.** `IAP_PRODUCT_PRO` now grants Legacy Pro, and the app lists
  Legacy Pro while it is set. The seats have no store product, so the app
  does not list them.
- **Budgets.** The rows of the three seats come with a monthly budget of €3
  (EDU), €10 (CORE), and €20 (PRO). The Legacy Pro row keeps the price and
  the budget your Pro row had. API calls and tool loops stop when an
  account's budget is used up, as they did for Pro.
- **A budget of 0 means no limit, and it stays 0.** Until this release the
  next start wrote the default budget back into a plan row whose budget was
  0. The seeder now inserts a row that is missing and never changes one that
  exists.
- **A top-up no longer limits a plan without a limit** (see above).
- **Seats reload instead of topping up.** When the budget of an account on
  EDU, CORE or PRO is used up, the dialog offers "Reload" with the account's
  reload amount where it offered the top-up. The click creates one Stripe
  invoice and pays it with the card of the subscription
  (`docs/CONFIGURATION.md`, "Reload by hand"). Add `invoice.paid`,
  `invoice.payment_action_required` and `invoice.voided` to your webhook
  endpoint. Every other level keeps the top-up.
- **An integration that creates accounts with the level `PRO`** creates them
  on the PRO seat from this release on. Send `LPRO` to give what `PRO` gave
  before.
- **Without Stripe nothing else changes**: no chat turn is refused and
  nothing is charged.

## Branding

Everything in the payment and shared-chat flow renders the operator brand from
**Admin → Branding** (`BRAND_NAME`, homepage, privacy and terms URLs), so your
users never see a link back to synaplan.com. Set those values before you take
the first payment.

## Turning billing off again

Remove the `STRIPE_*` values (or set them back to the placeholders) and restart.
The install returns to open-source mode immediately. Existing subscriptions in
Stripe are unaffected — cancel or refund them there.

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 2: Administration, Security & Billing (5/9)**  
> **← Previous:** [2.4 Outbound Traffic & Egress Control](EGRESS.md) · **Next:** [2.6 Payment Channels & Store IAP →](PAYMENTS_CHANNELS.md)
