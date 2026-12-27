/**
 * The card of the automatic reload: what it lets a person ask for, and what
 * it refuses to ask. It decides nothing about money, so every test reads
 * what it emits to the page.
 */
import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import BillingAutoReloadCard from '@/components/billing/BillingAutoReloadCard.vue'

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
    reloads_this_period: 1,
    cap: 3,
    auto_available: true,
    payer: 'stripe',
    replaces_topup: true,
    seat_budget: true,
    plan_renews: true,
    limits: { min_eur: 10, max_eur: 100, trigger_eur: 1 },
    ...overrides,
  }
}

const VISA = {
  known: true,
  card: { kind: 'card', brand: 'visa', last4: '4242', exp_month: 3, exp_year: 2031 },
}

function mountCard(props: Record<string, unknown> = {}) {
  return mount(BillingAutoReloadCard, {
    props: {
      settings: settings(),
      card: VISA,
      cardLabel: 'Visa ending in 4242',
      busy: false,
      ...props,
    } as never,
  })
}

const id = (name: string): string => `[data-testid="${name}"]`

describe('BillingAutoReloadCard', () => {
  it('offers the amounts the install allows as buttons', () => {
    const card = mountCard({
      settings: settings({ limits: { min_eur: 20, max_eur: 50, trigger_eur: 1 } }),
    })

    expect(card.find(id('btn-amount-10')).exists()).toBe(false)
    expect(card.find(id('btn-amount-20')).exists()).toBe(true)
    expect(card.find(id('btn-amount-50')).exists()).toBe(true)
    expect(card.find(id('btn-amount-100')).exists()).toBe(false)
  })

  it('asks to switch on for the amount that is picked', async () => {
    const card = mountCard()

    await card.get(id('btn-amount-50')).trigger('click')
    await card.get(id('toggle-auto-reload')).trigger('click')

    expect(card.emitted('set-auto')).toEqual([[true, 50]])
  })

  it('takes a typed amount inside the range', async () => {
    const card = mountCard()

    await card.get(id('input-reload-amount')).setValue('35')
    await card.get(id('btn-save-reload-amount')).trigger('click')

    expect(card.emitted('save-amount')).toEqual([[35]])
  })

  it.each(['9', '101', '12.5', ''])('asks for nothing with the amount "%s"', async (typed) => {
    const card = mountCard()

    await card.get(id('input-reload-amount')).setValue(typed)
    await card.get(id('toggle-auto-reload')).trigger('click')

    expect(card.emitted('set-auto')).toBeUndefined()
    expect(card.get(id('error-reload-amount')).text()).toBe(
      'Choose a whole amount between €10 and €100.'
    )
    expect(card.get(id('btn-save-reload-amount')).attributes('disabled')).toBeDefined()
  })

  it('can always be switched off, also while it cannot be switched on', async () => {
    const card = mountCard({ settings: settings({ auto: true, auto_available: false }) })

    expect(card.get(id('pill-auto-reload')).text()).toBe('Paused')
    await card.get(id('toggle-auto-reload')).trigger('click')

    expect(card.emitted('set-auto')).toEqual([[false, null]])
  })

  it('cannot be switched on without a subscription that is paid by card, and says so', () => {
    const card = mountCard({ settings: settings({ payer: 'none' }), card: null, cardLabel: null })

    expect(card.get(id('toggle-auto-reload')).attributes('disabled')).toBeDefined()
    expect(card.get(id('text-auto-reload-blocked')).text()).toContain(
      'This account has no subscription that is paid by card'
    )
    expect(card.find(id('btn-change-card')).exists()).toBe(false)
  })

  it('cannot be switched on while the provider knows of no saved card', () => {
    const card = mountCard({ card: { known: true, card: null }, cardLabel: null })

    expect(card.get(id('toggle-auto-reload')).attributes('disabled')).toBeDefined()
    expect(card.get(id('text-auto-reload-blocked')).text()).toContain('No card or Link is saved')
    expect(card.get(id('btn-change-card')).text()).toBe('Add payment method')
  })

  it('does not block the switch when the provider did not answer about the card', () => {
    const card = mountCard({ card: { known: false, card: null }, cardLabel: null })

    expect(card.get(id('toggle-auto-reload')).attributes('disabled')).toBeUndefined()
    expect(card.get(id('text-saved-card')).text()).toBe(
      'We could not read your payment method at the moment.'
    )
  })

  it('says that it is checking while the provider was not asked about the card yet', () => {
    const card = mountCard({ card: null, cardLabel: null })

    expect(card.get(id('text-saved-card')).text()).toBe('Checking your payment method…')
    expect(card.get(id('btn-change-card')).text()).toBe('Change')
    expect(card.get(id('toggle-auto-reload')).attributes('disabled')).toBeUndefined()
  })

  it('ties the reason to the switch it blocks, for a screen reader', () => {
    const blocked = mountCard({
      settings: settings({ payer: 'none' }),
      card: null,
      cardLabel: null,
    })
    const free = mountCard()

    expect(blocked.get(id('toggle-auto-reload')).attributes('aria-describedby')).toBe(
      blocked.get(id('text-auto-reload-blocked')).attributes('id')
    )
    expect(free.get(id('toggle-auto-reload')).attributes('aria-describedby')).toBeUndefined()
  })

  it('announces an amount outside the range and ties it to the field', async () => {
    const card = mountCard()
    const field = card.get(id('input-reload-amount'))
    expect(field.attributes('aria-invalid')).toBe('false')

    await field.setValue('5')

    const refusal = card.get(id('error-reload-amount'))
    expect(refusal.attributes('role')).toBe('alert')
    expect(refusal.text()).toBe('Choose a whole amount between €10 and €100.')
    expect(field.attributes('aria-invalid')).toBe('true')
    expect(field.attributes('aria-describedby')).toBe(refusal.attributes('id'))
    expect(card.get(id('btn-save-reload-amount')).attributes('disabled')).toBeDefined()
  })

  it('names the saved card with its expiry and the cap with its count', () => {
    const card = mountCard()

    expect(card.get(id('text-saved-card')).text()).toBe('Visa ending in 4242, expires 03/2031')
    expect(card.get(id('list-auto-reload-facts')).text()).toContain(
      'At most 3 automatic reloads in one billing month. 1 of 3 used so far.'
    )
  })

  it('is the amount and the payment method alone where the automatic reload is not on offer', () => {
    const card = mountCard({ settings: settings({ auto_available: false }) })

    expect(card.get('#auto-reload-title').text()).toBe('Reload amount')
    expect(card.find(id('toggle-auto-reload')).exists()).toBe(false)
    expect(card.find(id('pill-auto-reload')).exists()).toBe(false)
    expect(card.find(id('list-auto-reload-facts')).exists()).toBe(false)
    expect(card.find(id('input-reload-amount')).exists()).toBe(true)
    expect(card.find(id('text-saved-card')).exists()).toBe(true)
  })
})
