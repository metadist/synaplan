/**
 * The budget and its reloads on Settings → Billing, as a person on a seat
 * walks them: what is left, a reload by hand, the automatic reload and its
 * consent, a reload that is open, and the invoices. The API client is a
 * double, so nothing is charged; the page must show what the double answers
 * and send what the person agreed to, nothing else.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import BillingReloadPanel from '@/components/billing/BillingReloadPanel.vue'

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
const env = vi.hoisted(() => ({ billing: { enabled: true }, native: false, level: 'EDU' }))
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
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ user: { level: env.level } }) }))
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
    cap: 5,
    trigger_eur: 1,
    auto_available: true,
    payer: 'stripe',
    replaces_topup: true,
    seat_budget: true,
    plan_renews: true,
    limits: { min_eur: 10, max_eur: 200, trigger_eur: 1, max_per_period: 5 },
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
  const wrapper = mount(BillingReloadPanel)
  await flushPromises()
  return wrapper
}

const text = (wrapper: Awaited<ReturnType<typeof mountPage>>, id: string): string =>
  wrapper.get(`[data-testid="${id}"]`).text().replace(/\s+/g, ' ')

describe('BillingReloadPanel', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    env.billing.enabled = true
    env.native = false
    env.level = 'EDU'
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

  it('names a top-up of this month on its own line, not as credit that stays', async () => {
    api.getBudget.mockResolvedValue(budget({ topups: '100.00', credit_balance: '10.00' }))

    const page = await mountPage()

    expect(text(page, 'tile-budget-credit')).toContain('€10.00')
    expect(text(page, 'tile-budget-credit')).not.toContain('€110.00')
    expect(text(page, 'text-budget-topup')).toBe(
      'Plus €100.00 from a top-up. It counts until this billing month ends.'
    )
  })

  it('names no top-up where none was bought', async () => {
    const page = await mountPage()

    expect(page.find('[data-testid="text-budget-topup"]').exists()).toBe(false)
  })

  it('promises no new amount to a subscription that ends with this billing month', async () => {
    api.getReload.mockResolvedValue(settings({ plan_renews: false }))

    const page = await mountPage()

    expect(text(page, 'text-budget-included-hint')).toBe(
      'Used first. Your subscription ends with this billing month, so no new amount is added.'
    )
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

  it('shows nothing at all to an account that is not on a seat, so the page keeps no empty box', async () => {
    api.getReload.mockResolvedValue(settings({ replaces_topup: false, seat_budget: false }))

    const page = await mountPage()

    expect(page.find('[data-testid="section-billing-reload"]').exists()).toBe(false)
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

  it('tells a free account nothing about a budget, also while the read runs or fails', async () => {
    env.level = 'NEW'
    api.getReload.mockRejectedValue(new Error('offline'))

    const page = mount(BillingReloadPanel)
    expect(page.find('[data-testid="section-billing-reload"]').exists()).toBe(false)
    await flushPromises()

    expect(page.find('[data-testid="section-billing-reload"]').exists()).toBe(false)
  })

  it('says that the figures may be old when the read after a charge fails', async () => {
    api.reloadNow.mockResolvedValue({ state: 'paid', reload_id: 7, amount_eur: 10, credit_eur: 10 })
    const page = await mountPage()
    api.getReload.mockRejectedValueOnce(new Error('offline'))

    await page.get('[data-testid="btn-reload-now"]').trigger('click')
    await flushPromises()

    expect(text(page, 'state-billing-stale')).toContain('We could not refresh these figures')
    expect(text(page, 'text-budget-left')).toBe('€11.75 left')

    await page.get('[data-testid="btn-billing-refresh"]').trigger('click')
    await flushPromises()

    expect(page.find('[data-testid="state-billing-stale"]').exists()).toBe(false)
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
    expect(text(page, 'text-saved-card')).toBe('No card or Link saved.')
    expect(page.get('[data-testid="btn-change-card"]').text()).toBe('Add payment method')
  })

  it('says that an invoice is created for a seat without a subscription paid by card', async () => {
    api.getReload.mockResolvedValue(settings({ payer: 'none' }))
    api.reloadNow.mockResolvedValue({ state: 'action_required', reload_id: 7, amount_eur: 10 })
    const page = await mountPage()

    await page.get('[data-testid="btn-reload-now"]').trigger('click')
    await flushPromises()

    expect(dialog.confirm.mock.calls[0][0].message).toContain('You pay it on its page')
    expect(api.getReloadCard).not.toHaveBeenCalled()
    expect(page.find('[data-testid="btn-change-card"]').exists()).toBe(false)
  })

  it.each([
    ['the provider did not say which card is saved', () => ({ known: false, card: null })],
    ['the card could not be asked for', () => Promise.reject(new Error('offline'))],
  ])('never says invoice or no card to a card payer when %s', async (_case, answer) => {
    api.getReloadCard.mockImplementation(async () => answer())
    api.reloadNow.mockResolvedValue({ state: 'paid', reload_id: 7, amount_eur: 10, credit_eur: 10 })
    const page = await mountPage()

    expect(text(page, 'text-saved-card')).toBe(
      'We could not read your payment method at the moment.'
    )
    expect(page.get('[data-testid="btn-change-card"]').text()).toBe('Change')

    await page.get('[data-testid="btn-reload-now"]').trigger('click')
    await flushPromises()

    expect(dialog.confirm.mock.calls[0][0].message).toContain('once to your saved payment method')
  })

  it('says that the amount excluding tax is what the budget gets', async () => {
    const page = await mountPage()

    await page.get('[data-testid="btn-reload-now"]').trigger('click')
    await flushPromises()

    expect(dialog.confirm.mock.calls[0][0].message).toBe(
      'We charge €10, plus VAT where it applies, once to Visa ending in 4242. The amount excluding tax is added to your budget and stays until you have used it.'
    )
  })

  it('starts one charge when the button is clicked twice', async () => {
    let finish: (value: unknown) => void = () => {}
    api.reloadNow.mockReturnValue(new Promise((resolve) => (finish = resolve)))
    const page = await mountPage()

    await page.get('[data-testid="btn-reload-now"]').trigger('click')
    await flushPromises()
    expect(page.get('[data-testid="btn-reload-now"]').attributes('disabled')).toBeDefined()
    await page.get('[data-testid="btn-reload-now"]').trigger('click')
    await flushPromises()

    expect(api.reloadNow).toHaveBeenCalledTimes(1)
    finish({ state: 'paid', reload_id: 7, amount_eur: 10, credit_eur: 10 })
    await flushPromises()
    expect(page.get('[data-testid="btn-reload-now"]').attributes('disabled')).toBeUndefined()
  })

  it('switches the automated reload on only with the ticked consent, for the picked numbers', async () => {
    api.saveReload.mockResolvedValue(
      settings({ auto: true, amount_eur: 20, trigger_eur: 5, cap: 3 })
    )
    const page = await mountPage()

    await page.get('[data-testid="select-reload-amount"]').setValue('20')
    await page.get('[data-testid="select-reload-trigger"]').setValue('5')
    await page.get('[data-testid="select-reload-cap"]').setValue('3')
    await page.get('[data-testid="toggle-auto-reload"]').trigger('click')
    await flushPromises()

    const asked = dialog.confirm.mock.calls[0][0]
    expect(asked.title).toBe('Switch on the automated reload?')
    expect(asked.message).toBe(
      'When €5 or less of your budget is left, we charge €20, plus VAT where it applies, to Visa ending in 4242, without asking again. At most 3 times in one billing month. You get an invoice and an email each time, and you can switch this off at any time.'
    )
    expect(asked.acknowledge).toBe(
      'I agree that €20 is charged to my saved payment method automatically.'
    )
    expect(api.saveReload).toHaveBeenCalledWith({
      amountEur: 20,
      triggerEur: 5,
      maxPerPeriod: 3,
      auto: true,
    })
    expect(notify.success).toHaveBeenCalledWith('The automated reload is on: €20.')
  })

  it('names the stored numbers in the consent when the person changed none', async () => {
    api.getReload.mockResolvedValue(settings({ amount_eur: 30, trigger_eur: 2.5, cap: 4 }))
    api.saveReload.mockResolvedValue(settings({ auto: true, amount_eur: 30 }))
    const page = await mountPage()

    await page.get('[data-testid="toggle-auto-reload"]').trigger('click')
    await flushPromises()

    expect(dialog.confirm.mock.calls[0][0].message).toContain(
      'When €2.50 or less of your budget is left, we charge €30, plus VAT where it applies, to Visa ending in 4242, without asking again. At most 4 times in one billing month.'
    )
    // A line that is no whole euro cannot be sent: the server stores the one it shows.
    expect(api.saveReload).toHaveBeenCalledWith({ amountEur: 30, maxPerPeriod: 4, auto: true })
  })

  it('stores no consent when the person closes the consent dialog', async () => {
    dialog.confirm.mockResolvedValue(false)
    const page = await mountPage()

    await page.get('[data-testid="toggle-auto-reload"]').trigger('click')
    await flushPromises()

    expect(api.saveReload).not.toHaveBeenCalled()
  })

  it('switches the automated reload off without a question', async () => {
    api.getReload.mockResolvedValue(settings({ auto: true }))
    api.saveReload.mockResolvedValue(settings())
    const page = await mountPage()
    expect(text(page, 'text-auto-reload-status')).toBe(
      'On: when €1 or less is left, we add €10. At most 5 per billing month.'
    )

    await page.get('[data-testid="toggle-auto-reload"]').trigger('click')
    await flushPromises()

    expect(dialog.confirm).not.toHaveBeenCalled()
    expect(api.saveReload).toHaveBeenCalledWith({ auto: false })
    expect(notify.info).toHaveBeenCalledWith('The automated reload is off.')
  })

  it('asks for a new consent when the amount changes while the automated reload is on', async () => {
    api.getReload.mockResolvedValue(settings({ auto: true }))
    api.saveReload.mockResolvedValue(settings({ auto: true, amount_eur: 50 }))
    const page = await mountPage()

    await page.get('[data-testid="select-reload-amount"]').setValue('50')
    await page.get('[data-testid="btn-save-reload"]').trigger('click')
    await flushPromises()

    const asked = dialog.confirm.mock.calls[0][0]
    expect(asked.title).toBe('Change the automated reload?')
    expect(asked.confirmText).toBe('Save changes')
    expect(asked.acknowledge).toContain('€50')
    // The call carries the rule the dialog named, not the amount alone.
    expect(api.saveReload).toHaveBeenCalledWith({ amountEur: 50, triggerEur: 1, maxPerPeriod: 5 })
  })

  it('asks for a new consent when the line or the number of reloads changes while it is on', async () => {
    api.getReload.mockResolvedValue(settings({ auto: true, amount_eur: 20 }))
    api.saveReload.mockResolvedValue(
      settings({ auto: true, amount_eur: 20, trigger_eur: 10, cap: 2 })
    )
    const page = await mountPage()

    await page.get('[data-testid="select-reload-trigger"]').setValue('10')
    await page.get('[data-testid="select-reload-cap"]').setValue('2')
    await page.get('[data-testid="btn-save-reload"]').trigger('click')
    await flushPromises()

    // The dialog names the rule as it will apply: the new numbers, and the stored amount.
    expect(dialog.confirm.mock.calls[0][0].message).toContain(
      'When €10 or less of your budget is left, we charge €20, plus VAT where it applies, to Visa ending in 4242, without asking again. At most 2 times in one billing month.'
    )
    expect(api.saveReload).toHaveBeenCalledWith({ amountEur: 20, triggerEur: 10, maxPerPeriod: 2 })
    expect(notify.success).toHaveBeenCalledWith('Your reload settings are saved.')
  })

  it('keeps the old numbers when the person does not agree to the new ones', async () => {
    api.getReload.mockResolvedValue(settings({ auto: true }))
    dialog.confirm.mockResolvedValue(false)
    const page = await mountPage()

    await page.get('[data-testid="select-reload-amount"]').setValue('50')
    await page.get('[data-testid="btn-save-reload"]').trigger('click')
    await flushPromises()

    expect(api.saveReload).not.toHaveBeenCalled()
  })

  it('stores other numbers without a question while the automated reload is off', async () => {
    api.saveReload.mockResolvedValue(settings({ amount_eur: 50, trigger_eur: 20 }))
    const page = await mountPage()

    await page.get('[data-testid="select-reload-amount"]').setValue('50')
    await page.get('[data-testid="select-reload-trigger"]').setValue('20')
    await page.get('[data-testid="btn-save-reload"]').trigger('click')
    await flushPromises()

    expect(dialog.confirm).not.toHaveBeenCalled()
    // The page shows it as off, and says so: no dialog confirmed these numbers for a charge.
    expect(api.saveReload).toHaveBeenCalledWith({ amountEur: 50, triggerEur: 20, auto: false })
    expect(notify.success).toHaveBeenCalledWith('Your reload settings are saved.')
  })

  it('says that a number cannot be chosen any more when the server refuses it', async () => {
    api.saveReload.mockRejectedValue(new http.ApiError('cap', 422, 'RELOAD_MAX_PER_PERIOD_INVALID'))
    const page = await mountPage()

    await page.get('[data-testid="select-reload-cap"]').setValue('4')
    await page.get('[data-testid="btn-save-reload"]').trigger('click')
    await flushPromises()

    expect(text(page, 'error-billing-reload')).toBe(
      'That value cannot be chosen any more. Please choose again from the list.'
    )
    expect(notify.success).not.toHaveBeenCalled()
  })

  it('keeps the amount where the operator has not switched the automated reload on', async () => {
    api.getReload.mockResolvedValue(settings({ auto_available: false }))

    const page = await mountPage()

    expect(page.find('[data-testid="toggle-auto-reload"]').exists()).toBe(false)
    expect(page.find('[data-testid="text-auto-reload-status"]').exists()).toBe(false)
    expect(page.get('#auto-reload-title').text()).toBe('Reload amount')
    expect(page.find('[data-testid="select-reload-amount"]').exists()).toBe(true)
    expect(page.find('[data-testid="select-reload-trigger"]').exists()).toBe(false)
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

  it('says that ending a reload switches the automated reload off, before and after', async () => {
    const open = { state: 'failed', reload_id: 7, reload_amount_eur: 10 }
    api.getReload
      .mockResolvedValueOnce(settings({ ...open, auto: true, auto_available: true }))
      .mockResolvedValue(settings({ auto: false, auto_available: true }))
    api.cancelReload.mockResolvedValue({ state: 'none', reload_id: 7, amount_eur: 10 })
    const page = await mountPage()

    await page.get('[data-testid="btn-open-reload-end"]').trigger('click')
    await flushPromises()

    expect(dialog.confirm.mock.calls[0][0].message).toBe(
      'The invoice is taken back and nothing is charged. The automated reload is switched off too, so nothing is charged later without you. You can switch it on again anytime.'
    )
    expect(notify.info).toHaveBeenCalledWith(
      'The reload was ended and nothing was charged. The automated reload is now off.'
    )
  })

  it('does not say the automated reload is off when the server left it on', async () => {
    const open = { state: 'failed', reload_id: 7, reload_amount_eur: 10 }
    api.getReload.mockResolvedValue(settings({ ...open, auto: true, auto_available: true }))
    api.cancelReload.mockResolvedValue({ state: 'none', reload_id: 7, amount_eur: 10 })
    const page = await mountPage()

    await page.get('[data-testid="btn-open-reload-end"]').trigger('click')
    await flushPromises()

    expect(notify.info).toHaveBeenCalledWith('The reload was ended. Nothing was charged.')
  })

  it('retries a declined reload with its own amount and id, after the person confirmed the charge', async () => {
    api.getReload.mockResolvedValue(
      settings({ state: 'failed', reload_id: 7, reload_amount_eur: 30, amount_eur: 10 })
    )
    api.retryReload.mockResolvedValue({ state: 'paid', reload_id: 7, amount_eur: 30 })
    const page = await mountPage()

    await page.get('[data-testid="btn-open-reload-retry"]').trigger('click')
    await flushPromises()

    const asked = dialog.confirm.mock.calls[0][0]
    expect(asked.title).toBe('Try the €30 reload again?')
    expect(asked.message).toContain('We charge €30')
    expect(api.retryReload).toHaveBeenCalledWith(30, 7)
  })

  it('charges a declined reload again only when the person confirms', async () => {
    api.getReload.mockResolvedValue(
      settings({ state: 'failed', reload_id: 7, reload_amount_eur: 30 })
    )
    dialog.confirm.mockResolvedValue(false)
    const page = await mountPage()

    await page.get('[data-testid="btn-open-reload-retry"]').trigger('click')
    await flushPromises()

    expect(api.retryReload).not.toHaveBeenCalled()
  })

  it('asks how an invoice stands without a question, when the person says they paid', async () => {
    api.getReload.mockResolvedValue(
      settings({
        state: 'action_required',
        reload_id: 7,
        reload_amount_eur: 10,
        hosted_invoice_url: 'https://invoice.example/7',
      })
    )
    api.retryReload.mockResolvedValue({
      state: 'paid',
      reload_id: 7,
      amount_eur: 10,
      credit_eur: 10,
    })
    const page = await mountPage()

    await page.get('[data-testid="btn-open-reload-retry"]').trigger('click')
    await flushPromises()

    expect(dialog.confirm).not.toHaveBeenCalled()
    expect(api.retryReload).toHaveBeenCalledWith(10, 7)
    expect(notify.success).toHaveBeenCalledWith('€10.00 added to your usage budget.')
  })

  it.each([
    [
      'it was paid in the meantime',
      { state: 'paid', reload_id: 7, amount_eur: 10, credit_eur: 10 },
      'success',
      '€10.00 added to your usage budget.',
    ],
    [
      'its payment is still open',
      { state: 'pending', reload_id: 7, amount_eur: 10 },
      'info',
      'This reload could not be ended, because its payment is still open. Check again in a moment.',
    ],
    [
      'it was paid and gave no credit',
      { state: 'none', reload_id: 7, amount_eur: 10, error_code: 'paid_not_credited' },
      'error',
      'This reload was paid, but we could not add it to your budget. Please contact support so that we can put it right.',
    ],
  ] as const)(
    'does not say "nothing was charged" for a reload it could not end because %s',
    async (_case, answer, kind, message) => {
      api.getReload.mockResolvedValue(
        settings({ state: 'failed', reload_id: 7, reload_amount_eur: 10 })
      )
      api.cancelReload.mockResolvedValue(answer)
      const page = await mountPage()

      await page.get('[data-testid="btn-open-reload-end"]').trigger('click')
      await flushPromises()

      expect(notify[kind]).toHaveBeenCalledWith(message)
      expect(notify.info).not.toHaveBeenCalledWith('The reload was ended. Nothing was charged.')
    }
  )

  it('names the reason when the server refuses, and offers the portal for a missing address', async () => {
    api.reloadNow.mockRejectedValue(new http.ApiError('tax', 409, 'RELOAD_TAX_LOCATION_MISSING'))
    api.createPortalSession.mockResolvedValue({ url: '/portal-double' })
    const page = await mountPage()

    await page.get('[data-testid="btn-reload-now"]').trigger('click')
    await flushPromises()

    expect(text(page, 'error-billing-reload')).toContain('We need a billing address')
    expect(page.find('[data-testid="btn-billing-add-address"]').exists()).toBe(true)
  })

  it.each([
    ['RELOAD_AMOUNT_CHANGED', 'The reload amount has changed. Check it and confirm again.'],
    ['IMPERSONATION', 'An administrator acting as this person cannot change or charge'],
    ['PAYER_NOT_STRIPE', 'An app store or a partner bills this account'],
    ['RELOAD_AMOUNT_TOO_LOW', 'Choose a whole amount between €10 and €200.'],
    ['RELOAD_AMOUNT_INVALID', 'Choose a whole amount between €10 and €200.'],
    ['RELOAD_IN_PROGRESS', 'The payment of this reload is still being processed.'],
    ['RELOAD_ALREADY_OPEN', 'A reload is already open. Finish or end it first.'],
    [
      'RELOAD_GATEWAY_UNAVAILABLE',
      'The payment provider did not answer. Your budget was not reloaded yet. Check again in a moment.',
    ],
    ['SOMETHING_NEW', 'That did not work. Please try again in a moment.'],
  ])('says in words why the server refused with %s', async (code, message) => {
    api.reloadNow.mockRejectedValue(new http.ApiError('refused', 409, code))
    const page = await mountPage()

    await page.get('[data-testid="btn-reload-now"]').trigger('click')
    await flushPromises()

    expect(text(page, 'error-billing-reload')).toContain(message)
    expect(page.find('[data-testid="btn-billing-add-address"]').exists()).toBe(false)
  })

  it('says that the switch needs a card that works when the server refuses the consent', async () => {
    api.saveReload.mockRejectedValue(new http.ApiError('card', 409, 'RELOAD_NEEDS_SAVED_CARD'))
    const page = await mountPage()

    await page.get('[data-testid="toggle-auto-reload"]').trigger('click')
    await flushPromises()

    expect(text(page, 'error-billing-reload')).toContain(
      'The automated reload needs a subscription that is paid by card'
    )
    expect(notify.success).not.toHaveBeenCalled()
  })

  it('says so when the billing portal does not open, and lets the person try again', async () => {
    api.createPortalSession.mockRejectedValue(new Error('offline'))
    const page = await mountPage()

    await page.get('[data-testid="btn-change-card"]').trigger('click')
    await flushPromises()

    expect(api.createPortalSession).toHaveBeenCalledTimes(1)
    expect(text(page, 'error-billing-reload')).toBe(
      'We could not open the billing portal. Please try again.'
    )
    expect(page.get('[data-testid="btn-change-card"]').attributes('disabled')).toBeUndefined()
  })

  it('reads again when the browser shows the page it kept, back from the portal', async () => {
    const page = await mountPage()
    const reads = api.getReload.mock.calls.length

    const shown = new Event('pageshow') as Event & { persisted: boolean }
    Object.defineProperty(shown, 'persisted', { value: true })
    window.dispatchEvent(shown)
    await flushPromises()

    expect(api.getReload.mock.calls.length).toBe(reads + 1)
    expect(page.get('[data-testid="btn-reload-now"]').attributes('disabled')).toBeUndefined()
  })

  it.each([
    ['an app store', { payer: 'other' }],
    // A partner's customer has no payer of their own; the server offers them no reload.
    ['a partner', { payer: 'none' }],
  ])('shows a seat that %s bills its budget, and that it cannot reload here', async (_who, by) => {
    api.getReload.mockResolvedValue(settings({ ...by, replaces_topup: false }))

    const page = await mountPage()

    expect(text(page, 'text-budget-left')).toBe('€11.75 left')
    expect(text(page, 'text-reload-other-payer')).toContain('An app store or a partner bills')
    expect(page.find('[data-testid="btn-reload-now"]').exists()).toBe(false)
    expect(page.find('[data-testid="section-auto-reload"]').exists()).toBe(false)
    expect(page.find('[data-testid="section-reload-history"]').exists()).toBe(false)
    expect(api.getReloadCard).not.toHaveBeenCalled()
  })

  it('lets a seat without an amount choose one, and offers no reload until then', async () => {
    api.getReload.mockResolvedValue(settings({ amount_eur: null, replaces_topup: false }))

    const page = await mountPage()

    expect(page.find('[data-testid="btn-reload-now"]').exists()).toBe(false)
    expect(page.find('[data-testid="text-reload-other-payer"]').exists()).toBe(false)
    expect(page.find('[data-testid="select-reload-amount"]').exists()).toBe(true)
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
    expect(rows[0].text()).toContain('Automated')
    expect(rows[1].text()).toContain('By hand')
    expect(rows[1].text()).toContain('Not charged')
    expect(rows[1].find('[data-testid="btn-reload-invoice"]').exists()).toBe(false)
    expect(rows[0].get('[data-testid="btn-reload-invoice"]').attributes('aria-label')).toMatch(
      /^Invoice for the €10\.00 reload of .*2026/
    )

    await rows[0].get('[data-testid="btn-reload-invoice"]').trigger('click')
    await flushPromises()

    expect(api.getReloadInvoiceUrl).toHaveBeenCalledWith(12)
    expect(tab.opener).toBeNull()
    expect(tab.location.replace).toHaveBeenCalledWith('https://invoice.example/12')
    open.mockRestore()
  })

  it('closes the tab and says so when the invoice cannot be opened', async () => {
    api.getReloadHistory.mockResolvedValue({
      reloads: [
        {
          id: 12,
          created_at: 1798300000,
          paid_at: 1798300020,
          amount_eur: 10,
          trigger: 'manual',
          state: 'paid',
          has_invoice: true,
        },
      ],
    })
    api.getReloadInvoiceUrl.mockRejectedValue(new Error('gone'))
    const tab = { opener: {} as unknown, location: { replace: vi.fn() }, close: vi.fn() }
    const open = vi.spyOn(window, 'open').mockReturnValue(tab as unknown as Window)
    const page = await mountPage()

    await page.get('[data-testid="btn-reload-invoice"]').trigger('click')
    await flushPromises()

    expect(tab.close).toHaveBeenCalledTimes(1)
    expect(tab.location.replace).not.toHaveBeenCalled()
    expect(notify.error).toHaveBeenCalledWith('We could not open the invoice. Please try again.')
    open.mockRestore()
  })
})
