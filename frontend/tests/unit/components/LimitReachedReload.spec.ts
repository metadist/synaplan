/**
 * The reload offer of the limit dialog: what a person on a seat sees when
 * their budget is used up, and what each answer to the charge shows. The
 * API client is a double here, so nothing is charged; the amounts in the
 * copy are the ones the double returns.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import LimitReachedReload from '@/components/common/LimitReachedReload.vue'

const api = vi.hoisted(() => ({
  getReload: vi.fn(),
  reloadNow: vi.fn(),
  retryReload: vi.fn(),
  createPortalSession: vi.fn(),
}))
const notify = vi.hoisted(() => ({ success: vi.fn() }))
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
vi.mock('@/composables/useNotification', () => ({ useNotification: () => notify }))
vi.mock('@/services/api/httpClient', () => http)

/** The reload settings of a seat with nothing in flight. */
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
    auto_available: false,
    payer: 'stripe',
    replaces_topup: true,
    limits: { min_eur: 10, max_eur: 500, trigger_eur: 1 },
    ...overrides,
  }
}

/** The reload settings of a seat whose reload of `amount` euros is open in `state`. */
function open(state: string, amount = 10, overrides: Record<string, unknown> = {}) {
  return settings({ state, reload_id: 7, reload_amount_eur: amount, ...overrides })
}

function charge(state: string, overrides: Record<string, unknown> = {}) {
  return {
    state,
    reload_id: 7,
    amount_eur: 10,
    credit_eur: null,
    hosted_invoice_url: null,
    error_code: null,
    ...overrides,
  }
}

async function mountOffer() {
  const wrapper = mount(LimitReachedReload, { global: { stubs: { Icon: true } } })
  await flushPromises()
  return wrapper
}

/** The last value the component gave its `offered` model. */
function offered(wrapper: Awaited<ReturnType<typeof mountOffer>>): unknown {
  return wrapper.emitted('update:offered')?.at(-1)?.[0]
}

describe('LimitReachedReload', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    api.getReload.mockResolvedValue(settings())
  })

  it('offers a seat a reload of the amount the server names', async () => {
    api.getReload.mockResolvedValue(settings({ amount_eur: 30 }))

    const wrapper = await mountOffer()

    expect(wrapper.get('[data-testid="btn-reload"]').text()).toBe('Reload €30')
    expect(offered(wrapper)).toBe(true)
    expect(wrapper.find('[data-testid="reload-failed"]').exists()).toBe(false)
  })

  it('links to the billing page for another amount', async () => {
    const wrapper = await mountOffer()

    const link = wrapper.get('[data-testid="link-reload-settings"]')
    expect(link.text()).toBe('Other amount')
    expect(link.attributes('href')).toBe('/settings/billing')

    await link.trigger('click')
    expect(wrapper.emitted('leave')).toEqual([['/settings/billing']])
  })

  it('names the automatic reload on the link where it can be switched on', async () => {
    api.getReload.mockResolvedValue(settings({ auto_available: true }))
    const open = await mountOffer()
    expect(open.get('[data-testid="link-reload-settings"]').text()).toBe(
      'Reload automatically next time'
    )

    api.getReload.mockResolvedValue(settings({ auto_available: true, auto: true }))
    const on = await mountOffer()
    expect(on.get('[data-testid="link-reload-settings"]').text()).toBe('Other amount')
  })

  it('sends an account an app store or a partner bills to no billing page', async () => {
    api.getReload.mockResolvedValue(settings({ payer: 'other' }))

    const wrapper = await mountOffer()

    expect(wrapper.find('[data-testid="link-reload-settings"]').exists()).toBe(false)
  })

  it('says under the button that its amount is usage, plus VAT where it applies', async () => {
    const offer = await mountOffer()
    expect(offer.get('[data-testid="reload-tax-line"]').text()).toBe(
      '€10 of usage, plus VAT where it applies.'
    )

    api.getReload.mockResolvedValue(open('failed', 30, { amount_eur: 10 }))
    const retry = await mountOffer()
    expect(retry.get('[data-testid="reload-tax-line"]').text()).toBe(
      '€30 of usage, plus VAT where it applies.'
    )

    // A button that names no amount needs no line.
    api.getReload.mockResolvedValue(open('pending'))
    const pending = await mountOffer()
    expect(pending.find('[data-testid="reload-tax-line"]').exists()).toBe(false)
  })

  it('shows nothing and leaves the top-up to the dialog on the other levels', async () => {
    api.getReload.mockResolvedValue(settings({ replaces_topup: false }))

    const wrapper = await mountOffer()

    expect(wrapper.find('[data-testid="limit-reload"]').exists()).toBe(false)
    expect(offered(wrapper)).toBe(false)
  })

  it('leaves the top-up to the dialog when the settings cannot be read', async () => {
    api.getReload.mockRejectedValue(new Error('offline'))

    const wrapper = await mountOffer()

    expect(wrapper.find('[data-testid="limit-reload"]').exists()).toBe(false)
    expect(offered(wrapper)).toBe(false)
  })

  it('forgets the answer of an earlier opening until the server has answered again', () => {
    api.getReload.mockReturnValue(new Promise(() => {}))

    const wrapper = mount(LimitReachedReload, {
      props: { offered: false },
      global: { stubs: { Icon: true } },
    })

    expect(offered(wrapper)).toBe(null)
    expect(wrapper.find('[data-testid="limit-reload"]').exists()).toBe(false)
  })

  it('charges the amount on the button and closes the dialog when it is paid', async () => {
    api.reloadNow.mockResolvedValue(charge('paid', { credit_eur: 8.4 }))
    const wrapper = await mountOffer()

    await wrapper.get('[data-testid="btn-reload"]').trigger('click')
    await flushPromises()

    expect(api.reloadNow).toHaveBeenCalledExactlyOnceWith(10)
    expect(notify.success).toHaveBeenCalledExactlyOnceWith('€8.40 added to your usage budget.')
    expect(wrapper.emitted('reloaded')).toHaveLength(1)
  })

  it('charges once however often the button is clicked', async () => {
    let finish: (value: unknown) => void = () => {}
    api.reloadNow.mockReturnValue(new Promise((resolve) => (finish = resolve)))
    const wrapper = await mountOffer()

    await wrapper.get('[data-testid="btn-reload"]').trigger('click')
    await wrapper.get('[data-testid="btn-reload"]').trigger('click')
    expect(wrapper.get('[data-testid="btn-reload"]').attributes('disabled')).toBeDefined()
    finish(charge('paid', { credit_eur: 10 }))
    await flushPromises()

    expect(api.reloadNow).toHaveBeenCalledTimes(1)
    expect(wrapper.emitted('reloaded')).toHaveLength(1)
  })

  it('says the card could not be charged and offers a retry', async () => {
    api.reloadNow.mockResolvedValue(
      charge('failed', {
        error_code: 'card_declined',
        hosted_invoice_url: 'https://invoice.example.test/in_1',
      })
    )
    api.retryReload.mockResolvedValue(charge('paid', { credit_eur: 10 }))
    const wrapper = await mountOffer()

    await wrapper.get('[data-testid="btn-reload"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="reload-failed"]').text()).toBe(
      'We could not charge your card.'
    )
    expect(wrapper.find('[data-testid="btn-reload"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="btn-reload-retry"]').text()).toBe('Try €10 again')
    expect(wrapper.emitted('reloaded')).toBeUndefined()
    expect(notify.success).not.toHaveBeenCalled()

    await wrapper.get('[data-testid="btn-reload-retry"]').trigger('click')
    await flushPromises()

    expect(api.retryReload).toHaveBeenCalledExactlyOnceWith(10, 7)
    expect(api.reloadNow).toHaveBeenCalledTimes(1)
    expect(wrapper.emitted('reloaded')).toHaveLength(1)
  })

  it('shows a reload that failed earlier with its retry when the dialog opens', async () => {
    api.getReload.mockResolvedValue(open('failed', 10, { last_error_code: 'card_declined' }))

    const wrapper = await mountOffer()

    expect(wrapper.get('[data-testid="reload-failed"]').text()).toBe(
      'We could not charge your card.'
    )
    expect(wrapper.get('[data-testid="btn-reload-retry"]').text()).toBe('Try €10 again')
  })

  it('names the amount of the open reload on the retry, not the amount chosen since', async () => {
    // Declined at 30 euros; the person lowered their amount to 10 afterwards.
    api.getReload.mockResolvedValue(open('failed', 30, { amount_eur: 10 }))
    api.retryReload.mockResolvedValue(charge('paid', { amount_eur: 30, credit_eur: 30 }))

    const wrapper = await mountOffer()

    expect(wrapper.get('[data-testid="btn-reload-retry"]').text()).toBe('Try €30 again')

    await wrapper.get('[data-testid="btn-reload-retry"]').trigger('click')
    await flushPromises()

    expect(api.retryReload).toHaveBeenCalledExactlyOnceWith(30, 7)
    expect(api.reloadNow).not.toHaveBeenCalled()
    expect(notify.success).toHaveBeenCalledExactlyOnceWith('€30.00 added to your usage budget.')
  })

  it('sends the person to the invoice page when the bank or a missing card needs them', async () => {
    api.reloadNow.mockResolvedValue(
      charge('action_required', { hosted_invoice_url: 'https://invoice.example.test/in_2' })
    )
    api.retryReload.mockResolvedValue(charge('paid', { credit_eur: 10 }))
    const wrapper = await mountOffer()

    await wrapper.get('[data-testid="btn-reload"]').trigger('click')
    await flushPromises()

    const link = wrapper.get('[data-testid="link-reload-invoice"]')
    expect(link.attributes('href')).toBe('https://invoice.example.test/in_2')
    expect(link.attributes('target')).toBe('_blank')
    expect(link.attributes('rel')).toBe('noopener noreferrer')
    expect(wrapper.get('[data-testid="reload-action-required"]').text()).toContain(
      'Pay the invoice for your €10 reload on its page.'
    )
    expect(wrapper.get('[data-testid="btn-reload-retry"]').text()).toBe('I have paid')

    await wrapper.get('[data-testid="btn-reload-retry"]').trigger('click')
    await flushPromises()

    expect(api.retryReload).toHaveBeenCalledExactlyOnceWith(10, 7)
    expect(wrapper.emitted('reloaded')).toHaveLength(1)
  })

  it('tells a person who paid on the invoice page that it was added, whoever booked it first', async () => {
    // The dialog opens on a reload that waits for the person. They pay, and
    // the provider's event credits the reload before they click.
    api.getReload.mockResolvedValue(
      open('action_required', 10, { hosted_invoice_url: 'https://invoice.example.test/in_9' })
    )
    api.retryReload.mockResolvedValue(charge('paid', { credit_eur: 10 }))
    const wrapper = await mountOffer()

    await wrapper.get('[data-testid="btn-reload-retry"]').trigger('click')
    await flushPromises()

    expect(api.retryReload).toHaveBeenCalledExactlyOnceWith(10, 7)
    expect(notify.success).toHaveBeenCalledExactlyOnceWith('€10.00 added to your usage budget.')
    expect(wrapper.emitted('reloaded')).toHaveLength(1)
    expect(wrapper.find('[data-testid="reload-error"]').exists()).toBe(false)
    expect(api.reloadNow).not.toHaveBeenCalled()
  })

  it('reads the server again before it offers a reload after one was given up', async () => {
    api.getReload.mockResolvedValue(open('failed'))
    api.retryReload.mockResolvedValue(charge('none'))
    const wrapper = await mountOffer()
    api.getReload.mockResolvedValue(settings({ amount_eur: 20 }))

    await wrapper.get('[data-testid="btn-reload-retry"]').trigger('click')
    await flushPromises()

    expect(api.getReload).toHaveBeenCalledTimes(2)
    expect(wrapper.get('[data-testid="btn-reload"]').text()).toBe('Reload €20')
    expect(wrapper.emitted('reloaded')).toBeUndefined()
    expect(notify.success).not.toHaveBeenCalled()
  })

  it('reads the server again when an answer names a state it does not know', async () => {
    api.reloadNow.mockResolvedValue(charge('refunded'))
    const wrapper = await mountOffer()
    api.getReload.mockResolvedValue(open('pending'))

    await wrapper.get('[data-testid="btn-reload"]').trigger('click')
    await flushPromises()

    expect(api.getReload).toHaveBeenCalledTimes(2)
    expect(wrapper.get('[data-testid="btn-reload-retry"]').text()).toBe('Check again')
  })

  it('offers to check again while a payment is not settled', async () => {
    api.getReload.mockResolvedValue(open('pending'))

    const wrapper = await mountOffer()

    expect(wrapper.get('[data-testid="reload-pending"]').text()).toBe(
      'The payment for your €10 reload is still being processed.'
    )
    expect(wrapper.get('[data-testid="btn-reload-retry"]').text()).toBe('Check again')
  })

  it('shows the new amount when the server refuses the one on the button', async () => {
    api.reloadNow.mockRejectedValue(new http.ApiError('changed', 409, 'RELOAD_AMOUNT_CHANGED'))
    const wrapper = await mountOffer()
    api.getReload.mockResolvedValue(settings({ amount_eur: 50 }))

    await wrapper.get('[data-testid="btn-reload"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="reload-error"]').text()).toContain(
      'The reload amount has changed'
    )
    expect(wrapper.get('[data-testid="btn-reload"]').text()).toBe('Reload €50')
    expect(wrapper.emitted('reloaded')).toBeUndefined()
  })

  it('says that it did not work when the call fails, and shows what is open now', async () => {
    api.reloadNow.mockRejectedValue(new http.ApiError('gateway', 502, 'RELOAD_GATEWAY_UNAVAILABLE'))
    const wrapper = await mountOffer()
    api.getReload.mockResolvedValue(open('pending'))

    await wrapper.get('[data-testid="btn-reload"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="reload-error"]').text()).toBe(
      'That did not work. Please try again in a moment.'
    )
    expect(wrapper.get('[data-testid="btn-reload-retry"]').text()).toBe('Check again')
    expect(notify.success).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="btn-reload-portal"]').exists()).toBe(false)
  })

  it('keeps the offer and its error when the read after a failed charge fails too', async () => {
    api.reloadNow.mockRejectedValue(new http.ApiError('gateway', 502, 'RELOAD_GATEWAY_UNAVAILABLE'))
    const wrapper = await mountOffer()
    api.getReload.mockRejectedValue(new Error('offline'))

    await wrapper.get('[data-testid="btn-reload"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="reload-error"]').text()).toBe(
      'That did not work. Please try again in a moment.'
    )
    expect(wrapper.get('[data-testid="btn-reload"]').text()).toBe('Reload €10')
    expect(offered(wrapper)).toBe(true)
  })

  it('keeps an open reload with its retry and invoice page when the read after a retry fails', async () => {
    api.getReload.mockResolvedValue(
      open('failed', 10, { hosted_invoice_url: 'https://invoice.example.test/in_3' })
    )
    api.retryReload.mockRejectedValue(
      new http.ApiError('gateway', 502, 'RELOAD_GATEWAY_UNAVAILABLE')
    )
    const wrapper = await mountOffer()
    api.getReload.mockRejectedValue(new Error('offline'))

    await wrapper.get('[data-testid="btn-reload-retry"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="reload-error"]').text()).toBe(
      'That did not work. Please try again in a moment.'
    )
    expect(wrapper.find('[data-testid="reload-failed"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="btn-reload-retry"]').text()).toBe('Try €10 again')
    expect(wrapper.get('[data-testid="link-reload-invoice"]').attributes('href')).toBe(
      'https://invoice.example.test/in_3'
    )
    expect(offered(wrapper)).toBe(true)
  })

  it('says that an administrator acting as the person cannot charge their reload', async () => {
    api.reloadNow.mockRejectedValue(new http.ApiError('acting as', 403, 'IMPERSONATION'))
    api.retryReload.mockRejectedValue(new http.ApiError('acting as', 403, 'IMPERSONATION'))
    const wrapper = await mountOffer()

    await wrapper.get('[data-testid="btn-reload"]').trigger('click')
    await flushPromises()

    const sentence = 'An administrator acting as this person cannot change or charge their reload.'
    expect(wrapper.get('[data-testid="reload-error"]').text()).toBe(sentence)
    expect(wrapper.get('[data-testid="btn-reload"]').text()).toBe('Reload €10')
    expect(wrapper.find('[data-testid="btn-reload-portal"]').exists()).toBe(false)
    expect(wrapper.emitted('reloaded')).toBeUndefined()

    // The same sentence for a reload that is open and is retried.
    api.getReload.mockResolvedValue(open('failed'))
    const reopened = await mountOffer()
    await reopened.get('[data-testid="btn-reload-retry"]').trigger('click')
    await flushPromises()

    expect(api.retryReload).toHaveBeenCalledExactlyOnceWith(10, 7)
    expect(reopened.get('[data-testid="reload-error"]').text()).toBe(sentence)
  })

  it('asks for a billing address and offers the portal when the tax cannot be worked out', async () => {
    api.reloadNow.mockRejectedValue(
      new http.ApiError('no address', 409, 'RELOAD_TAX_LOCATION_MISSING')
    )
    api.createPortalSession.mockResolvedValue({ url: 'https://portal.example.test/session' })
    const assign = vi.fn()
    vi.stubGlobal('location', {
      set href(url: string) {
        assign(url)
      },
    })
    const wrapper = await mountOffer()

    await wrapper.get('[data-testid="btn-reload"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="reload-error"]').text()).toContain(
      'We need a billing address to work out the tax. Nothing was charged.'
    )
    expect(wrapper.get('[data-testid="btn-reload"]').text()).toBe('Reload €10')
    expect(wrapper.emitted('reloaded')).toBeUndefined()

    await wrapper.get('[data-testid="btn-reload-portal"]').trigger('click')
    await flushPromises()

    expect(api.createPortalSession).toHaveBeenCalledTimes(1)
    expect(assign).toHaveBeenCalledWith('https://portal.example.test/session')
    vi.unstubAllGlobals()
  })

  it('says that it did not work when the portal cannot be opened', async () => {
    api.reloadNow.mockRejectedValue(
      new http.ApiError('no address', 409, 'RELOAD_TAX_LOCATION_MISSING')
    )
    api.createPortalSession.mockRejectedValue(new Error('offline'))
    const wrapper = await mountOffer()
    await wrapper.get('[data-testid="btn-reload"]').trigger('click')
    await flushPromises()

    await wrapper.get('[data-testid="btn-reload-portal"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="reload-error"]').text()).toBe(
      'That did not work. Please try again in a moment.'
    )
    expect(wrapper.get('[data-testid="btn-reload-portal"]').attributes('disabled')).toBeUndefined()
  })

  it('offers nothing to click when the server names no amount', async () => {
    api.getReload.mockResolvedValue(settings({ amount_eur: null, replaces_topup: false }))

    const wrapper = await mountOffer()

    expect(wrapper.find('[data-testid="limit-reload"]').exists()).toBe(false)
    expect(offered(wrapper)).toBe(false)
    expect(api.reloadNow).not.toHaveBeenCalled()
  })
})
