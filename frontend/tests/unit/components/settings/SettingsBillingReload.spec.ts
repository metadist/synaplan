/**
 * The budget and its reloads on Settings → Billing, as a person on a seat
 * walks them: what is left, a reload by hand, the automatic reload and its
 * consent, a reload that is open, and the invoices. The API client is a
 * double, so nothing is charged; the page must show what the double answers
 * and send what the person agreed to, nothing else.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import SettingsBillingReload from '@/components/settings/SettingsBillingReload.vue'

const api = vi.hoisted(() => ({
  getReload: vi.fn(),
  getBudget: vi.fn(),
  getReloadCard: vi.fn(),
  getReloadHistory: vi.fn(),
  getReloadInvoiceUrl: vi.fn(),
  saveReload: vi.fn(),
  reloadNow: vi.fn(),
  retryReload: vi.fn(),
  cancelReload: vi.fn(),
  createPortalSession: vi.fn(),
}))
const dialog = vi.hoisted(() => ({ confirm: vi.fn() }))
const notify = vi.hoisted(() => ({
  success: vi.fn(),
  info: vi.fn(),
  error: vi.fn(),
  warning: vi.fn(),
}))
const env = vi.hoisted(() => ({ billing: { enabled: true }, native: false }))
const http = vi.hoisted(() => ({
  ApiError: class ApiError extends Error {
    constructor(
      message: string,
      public readonly status: number,
      public readonly code?: string
    ) {
      super(message)
    }
  },
}))

vi.mock('@/services/api/subscriptionApi', () => ({ subscriptionApi: api }))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => dialog }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => notify }))
vi.mock('@/services/api/httpClient', () => http)
vi.mock('@/stores/config', () => ({ useConfigStore: () => ({ billing: env.billing }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ user: { level: 'EDU' } }) }))
vi.mock('@/services/api/nativeRuntime', () => ({ isNativeApp: () => env.native }))

/** The reload settings of a seat that pays by card, with the automatic reload on offer. */
function settings(overrides: Record<string, unknown> = {}) {
  return {
    amount_eur: 10,
    auto: false,
    consent_at: null,
    consent_source: null,
    state: 'none',
    reload_id: null,
    reload_amount_eur: null,
    last_error_code: null,
    hosted_invoice_url: null,
    payment_method: null,
    reloads_this_period: 0,
    cap: 3,
    auto_available: true,
    payer: 'stripe',
    replaces_topup: true,
    limits: { min_eur: 10, max_eur: 100, trigger_eur: 1 },
    ...overrides,
  }
}

/** The budget of an EDU seat: three euros included, some reload credit, part of it used. */
function budget(overrides: Record<string, unknown> = {}) {
  return {
    allowed: true,
    used_cost: '1.2500',
    raw_cost: '1.0000',
    markup_percent: 25,
    base_budget: '3.00',
    topups: '0.00',
    budget: '13.00',
    remaining: '11.75',
    percent: 9.6,
    period_start: 1796083200,
    period_end: 1798761599,
    included_budget: '3.00',
    credit_balance: '10.00',
    reload: { amount_eur: 10, auto: false, state: 'none' },
    ...overrides,
  }
}

const VISA = {
  known: true,
  card: { kind: 'card', brand: 'visa', last4: '4242', exp_month: 12, exp_year: 2031 },
}

async function mountPage() {
  const wrapper = mount(SettingsBillingReload)
  await flushPromises()
  return wrapper
}

const text = (wrapper: Awaited<ReturnType<typeof mountPage>>, id: string): string =>
  wrapper.get(`[data-testid="${id}"]`).text().replace(/\s+/g, ' ')

describe('SettingsBillingReload', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    env.billing.enabled = true
    env.native = false
    api.getReload.mockResolvedValue(settings())
    api.getBudget.mockResolvedValue(budget())
    api.getReloadCard.mockResolvedValue(VISA)
    api.getReloadHistory.mockResolvedValue({ reloads: [] })
    dialog.confirm.mockResolvedValue(true)
  })

  it('shows what is left in euros and what it is made of', async () => {
    const page = await mountPage()

    expect(text(page, 'text-budget-left')).toBe('€11.75 left')
    expect(text(page, 'tile-budget-included')).toContain('€3.00')
    expect(text(page, 'tile-budget-included')).toContain('New every billing month')
    expect(text(page, 'tile-budget-credit')).toContain('€10.00')
    expect(text(page, 'tile-budget-credit')).toContain('also after the month ends')
    expect(text(page, 'tile-budget-used')).toContain('€1.25')
  })

  it('counts a top-up of this month as credit next to the reload credit', async () => {
    api.getBudget.mockResolvedValue(budget({ topups: '100.00', credit_balance: '10.00' }))

    const page = await mountPage()

    expect(text(page, 'tile-budget-credit')).toContain('€110.00')
  })

  it('shows nothing on an install without billing, and asks the server nothing', async () => {
    env.billing.enabled = false

    const page = await mountPage()

    expect(page.find('[data-testid="section-billing-reload"]').exists()).toBe(false)
    expect(api.getReload).not.toHaveBeenCalled()
  })

  it('shows nothing inside the mobile app, where a store sells', async () => {
    env.native = true

    const page = await mountPage()

    expect(page.find('[data-testid="section-billing-reload"]').exists()).toBe(false)
    expect(api.getReload).not.toHaveBeenCalled()
  })

  it('shows no budget card to an account that is not on a seat', async () => {
    api.getReload.mockResolvedValue(settings({ replaces_topup: false }))

    const page = await mountPage()

    expect(page.find('[data-testid="section-billing-budget"]').exists()).toBe(false)
    expect(page.find('[data-testid="section-auto-reload"]').exists()).toBe(false)
    expect(api.getReloadHistory).not.toHaveBeenCalled()
  })

  it('offers a retry when the budget could not be read', async () => {
    api.getReload.mockRejectedValueOnce(new Error('offline'))

    const page = await mountPage()
    expect(page.get('[data-testid="state-billing-load-failed"]').text()).toContain(
      'We could not load your budget'
    )

    await page.get('[data-testid="btn-billing-retry"]').trigger('click')
    await flushPromises()

    expect(text(page, 'text-budget-left')).toBe('€11.75 left')
  })

  it('reloads the stored amount once, after the person confirmed the card and the amount', async () => {
    api.reloadNow.mockResolvedValue({ state: 'paid', reload_id: 7, amount_eur: 10, credit_eur: 10 })
    const page = await mountPage()

    await page.get('[data-testid="btn-reload-now"]').trigger('click')
    await flushPromises()

    const asked = dialog.confirm.mock.calls[0][0]
    expect(asked.title).toBe('Reload €10?')
    expect(asked.message).toContain('once to Visa ending in 4242')
    expect(api.reloadNow).toHaveBeenCalledTimes(1)
    expect(api.reloadNow).toHaveBeenCalledWith(10)
    expect(notify.success).toHaveBeenCalledWith('€10.00 added to your usage budget.')
  })

  it('charges nothing when the person does not confirm', async () => {
    dialog.confirm.mockResolvedValue(false)
    const page = await mountPage()

    await page.get('[data-testid="btn-reload-now"]').trigger('click')
    await flushPromises()

    expect(api.reloadNow).not.toHaveBeenCalled()
  })

  it('says that an invoice is created when no card is saved', async () => {
    api.getReloadCard.mockResolvedValue({ known: true, card: null })
    api.reloadNow.mockResolvedValue({ state: 'action_required', reload_id: 7, amount_eur: 10 })
    const page = await mountPage()

    await page.get('[data-testid="btn-reload-now"]').trigger('click')
    await flushPromises()

    expect(dialog.confirm.mock.calls[0][0].message).toContain('We create an invoice over €10')
  })

  it('switches the automatic reload on only with the ticked consent, for the picked amount', async () => {
    api.saveReload.mockResolvedValue(settings({ auto: true, amount_eur: 20 }))
    const page = await mountPage()

    await page.get('[data-testid="btn-amount-20"]').trigger('click')
    await page.get('[data-testid="toggle-auto-reload"]').trigger('click')
    await flushPromises()

    const asked = dialog.confirm.mock.calls[0][0]
    expect(asked.message).toBe(
      'Whenever €1.00 or less of your budget is left, we charge €20, plus VAT where it applies, to Visa ending in 4242, without asking again. At most 3 times in one billing month. You get an invoice and an email each time, and you can switch this off at any time.'
    )
    expect(asked.acknowledge).toBe(
      'I agree that €20 is charged to my saved payment method automatically.'
    )
    expect(api.saveReload).toHaveBeenCalledWith({ amountEur: 20, auto: true })
    expect(notify.success).toHaveBeenCalledWith('The automatic reload is on: €20.')
  })

  it('stores no consent when the person closes the consent dialog', async () => {
    dialog.confirm.mockResolvedValue(false)
    const page = await mountPage()

    await page.get('[data-testid="toggle-auto-reload"]').trigger('click')
    await flushPromises()

    expect(api.saveReload).not.toHaveBeenCalled()
  })

  it('switches the automatic reload off without a question', async () => {
    api.getReload.mockResolvedValue(settings({ auto: true }))
    api.saveReload.mockResolvedValue(settings())
    const page = await mountPage()
    expect(text(page, 'text-auto-reload-status')).toBe(
      'We reload €10 whenever €1.00 or less is left.'
    )

    await page.get('[data-testid="toggle-auto-reload"]').trigger('click')
    await flushPromises()

    expect(dialog.confirm).not.toHaveBeenCalled()
    expect(api.saveReload).toHaveBeenCalledWith({ auto: false })
    expect(notify.info).toHaveBeenCalledWith('The automatic reload is off.')
  })

  it('asks for a new consent when the amount changes while the automatic reload is on', async () => {
    api.getReload.mockResolvedValue(settings({ auto: true }))
    api.saveReload.mockResolvedValue(settings({ auto: true, amount_eur: 50 }))
    const page = await mountPage()

    await page.get('[data-testid="btn-amount-50"]').trigger('click')
    await page.get('[data-testid="btn-save-reload-amount"]').trigger('click')
    await flushPromises()

    expect(dialog.confirm.mock.calls[0][0].acknowledge).toContain('€50')
    expect(api.saveReload).toHaveBeenCalledWith({ amountEur: 50 })
  })

  it('stores another amount without a question while the automatic reload is off', async () => {
    api.saveReload.mockResolvedValue(settings({ amount_eur: 50 }))
    const page = await mountPage()

    await page.get('[data-testid="btn-amount-50"]').trigger('click')
    await page.get('[data-testid="btn-save-reload-amount"]').trigger('click')
    await flushPromises()

    expect(dialog.confirm).not.toHaveBeenCalled()
    expect(api.saveReload).toHaveBeenCalledWith({ amountEur: 50 })
    expect(notify.success).toHaveBeenCalledWith('Reload amount saved: €50.')
  })

  it('keeps the amount picker where the operator has not switched the automatic reload on', async () => {
    api.getReload.mockResolvedValue(settings({ auto_available: false }))

    const page = await mountPage()

    expect(page.find('[data-testid="toggle-auto-reload"]').exists()).toBe(false)
    expect(page.find('[data-testid="text-auto-reload-status"]').exists()).toBe(false)
    expect(page.get('#auto-reload-title').text()).toBe('Reload amount')
    expect(page.find('[data-testid="btn-amount-20"]').exists()).toBe(true)
  })

  it('does not read again after a consent while the budget is above the trigger', async () => {
    vi.useFakeTimers()
    try {
      api.saveReload.mockResolvedValue(settings({ auto: true }))
      api.getReload.mockResolvedValueOnce(settings()).mockResolvedValue(settings({ auto: true }))
      const page = await mountPage()
      await page.get('[data-testid="toggle-auto-reload"]').trigger('click')
      await flushPromises()
      const reads = api.getReload.mock.calls.length

      await vi.advanceTimersByTimeAsync(20000)

      expect(api.getReload.mock.calls.length).toBe(reads)
    } finally {
      vi.useRealTimers()
    }
  })

  it('reads the server again a moment after a consent when the budget is already low', async () => {
    vi.useFakeTimers()
    try {
      api.getBudget.mockResolvedValue(budget({ remaining: '0.40' }))
      api.saveReload.mockResolvedValue(settings({ auto: true }))
      // Off when the page opens, on in every read after the consent.
      api.getReload.mockResolvedValueOnce(settings()).mockResolvedValue(settings({ auto: true }))
      const page = await mountPage()
      await page.get('[data-testid="toggle-auto-reload"]').trigger('click')
      await flushPromises()
      const reads = api.getReload.mock.calls.length

      await vi.advanceTimersByTimeAsync(4000)
      await flushPromises()

      expect(api.getReload.mock.calls.length).toBe(reads + 1)

      // One look, not a poll.
      await vi.advanceTimersByTimeAsync(20000)
      expect(api.getReload.mock.calls.length).toBe(reads + 1)
    } finally {
      vi.useRealTimers()
    }
  })

  it('shows a reload that could not be charged, with a retry and a way to end it', async () => {
    api.getReload.mockResolvedValue(
      settings({ state: 'failed', reload_id: 7, reload_amount_eur: 10 })
    )
    api.cancelReload.mockResolvedValue({ state: 'none', reload_id: 7, amount_eur: 10 })
    const page = await mountPage()

    expect(text(page, 'section-open-reload')).toContain(
      'We could not charge your payment method for the €10 reload. Nothing was charged.'
    )
    expect(page.find('[data-testid="btn-reload-now"]').exists()).toBe(false)

    await page.get('[data-testid="btn-open-reload-end"]').trigger('click')
    await flushPromises()

    expect(dialog.confirm.mock.calls[0][0].danger).toBe(true)
    expect(api.cancelReload).toHaveBeenCalledWith(7)
    expect(notify.info).toHaveBeenCalledWith('The reload was ended. Nothing was charged.')
  })

  it('retries the open reload with its own amount and id', async () => {
    api.getReload.mockResolvedValue(
      settings({ state: 'failed', reload_id: 7, reload_amount_eur: 30, amount_eur: 10 })
    )
    api.retryReload.mockResolvedValue({ state: 'paid', reload_id: 7, amount_eur: 30 })
    const page = await mountPage()

    await page.get('[data-testid="btn-open-reload-retry"]').trigger('click')
    await flushPromises()

    expect(api.retryReload).toHaveBeenCalledWith(30, 7)
  })

  it('names the reason when the server refuses, and offers the portal for a missing address', async () => {
    api.reloadNow.mockRejectedValue(new http.ApiError('tax', 409, 'RELOAD_TAX_LOCATION_MISSING'))
    api.createPortalSession.mockResolvedValue({ url: '/portal-double' })
    const page = await mountPage()

    await page.get('[data-testid="btn-reload-now"]').trigger('click')
    await flushPromises()

    expect(text(page, 'error-billing-reload')).toContain('We need a billing address')
    expect(page.find('[data-testid="btn-billing-add-address"]').exists()).toBe(true)
  })

  it('tells an account an app store or a partner bills that it cannot reload here', async () => {
    api.getReload.mockResolvedValue(settings({ payer: 'other', auto_available: false }))

    const page = await mountPage()

    expect(text(page, 'text-reload-other-payer')).toContain('An app store or a partner bills')
    expect(page.find('[data-testid="btn-reload-now"]').exists()).toBe(false)
    expect(page.find('[data-testid="section-auto-reload"]').exists()).toBe(false)
    expect(api.getReloadCard).not.toHaveBeenCalled()
  })

  it('lists the reloads and opens the invoice the server names at the click', async () => {
    api.getReloadHistory.mockResolvedValue({
      reloads: [
        {
          id: 12,
          created_at: 1798300000,
          paid_at: 1798300020,
          amount_eur: 10,
          trigger: 'auto',
          state: 'paid',
          has_invoice: true,
        },
        {
          id: 11,
          created_at: 1797000000,
          paid_at: null,
          amount_eur: 20,
          trigger: 'manual',
          state: 'failed',
          has_invoice: false,
        },
      ],
    })
    api.getReloadInvoiceUrl.mockResolvedValue('https://invoice.example/12')
    const tab = { opener: {} as unknown, location: { replace: vi.fn() }, close: vi.fn() }
    const open = vi.spyOn(window, 'open').mockReturnValue(tab as unknown as Window)
    const page = await mountPage()

    const rows = page.findAll('[data-testid="row-reload"]')
    expect(rows).toHaveLength(2)
    expect(rows[0].text()).toContain('€10.00')
    expect(rows[0].text()).toContain('Automatic')
    expect(rows[1].text()).toContain('By hand')
    expect(rows[1].text()).toContain('Not charged')
    expect(rows[1].find('[data-testid="btn-reload-invoice"]').exists()).toBe(false)

    await rows[0].get('[data-testid="btn-reload-invoice"]').trigger('click')
    await flushPromises()

    expect(api.getReloadInvoiceUrl).toHaveBeenCalledWith(12)
    expect(tab.opener).toBeNull()
    expect(tab.location.replace).toHaveBeenCalledWith('https://invoice.example/12')
    open.mockRestore()
  })
})
