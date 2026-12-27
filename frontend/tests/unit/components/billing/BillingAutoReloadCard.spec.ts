/**
 * The card of the automated reload: the rule a person sets (when this much
 * is left, add this much, at most this often), and what the card refuses to
 * ask. It decides nothing about money, so every test reads what it emits to
 * the page.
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
type Card = ReturnType<typeof mountCard>
/** The values a dropdown offers, in its order. */
const offered = (card: Card, name: string): string[] =>
  card
    .get(id(name))
    .findAll('option')
    .map((option) => option.attributes('value') ?? '')
const labels = (card: Card, name: string): string[] =>
  card
    .get(id(name))
    .findAll('option')
    .map((option) => option.text())

describe('BillingAutoReloadCard', () => {
  it('offers the amounts the install allows, with its smallest and its largest', () => {
    const card = mountCard({
      settings: settings({
        amount_eur: 25,
        limits: { min_eur: 15, max_eur: 60, trigger_eur: 1, max_per_period: 5 },
      }),
    })

    // 15 and 60 are the limits, 25 is what the person stored earlier.
    expect(offered(card, 'select-reload-amount')).toEqual(['15', '20', '25', '30', '50', '60'])
    expect(labels(card, 'select-reload-amount')[0]).toBe('€15')
  })

  it('offers amounts up to 200 euros by default', () => {
    expect(offered(mountCard(), 'select-reload-amount')).toEqual([
      '10',
      '20',
      '30',
      '50',
      '100',
      '150',
      '200',
    ])
  })

  it('offers only budget lines under the amount, and one to the most reloads a month', () => {
    const card = mountCard({ settings: settings({ amount_eur: 20, trigger_eur: 5, cap: 2 }) })

    expect(offered(card, 'select-reload-trigger')).toEqual(['1', '2', '5', '10'])
    expect((card.get(id('select-reload-trigger')).element as HTMLSelectElement).value).toBe('5')
    expect(offered(card, 'select-reload-cap')).toEqual(['1', '2', '3', '4', '5'])
    expect(labels(card, 'select-reload-cap').slice(0, 2)).toEqual(['1 reload', '2 reloads'])
    expect((card.get(id('select-reload-cap')).element as HTMLSelectElement).value).toBe('2')
  })

  it('keeps the line of the install in the list while the person chose none', () => {
    const card = mountCard({ settings: settings({ trigger_eur: 2.5 }) })

    expect(offered(card, 'select-reload-trigger')).toEqual(['1', '2', '2.5', '5'])
    expect(labels(card, 'select-reload-trigger')[2]).toBe('€2.50')
  })

  it('asks to switch on with the numbers that are picked', async () => {
    const card = mountCard()

    await card.get(id('select-reload-amount')).setValue('50')
    await card.get(id('select-reload-trigger')).setValue('5')
    await card.get(id('select-reload-cap')).setValue('3')
    await card.get(id('toggle-auto-reload')).trigger('click')

    expect(card.emitted('set-auto')).toEqual([
      [true, { amountEur: 50, triggerEur: 5, maxPerPeriod: 3 }],
    ])
  })

  it('sends the whole rule with the switch, also when nothing was changed', async () => {
    const card = mountCard()

    await card.get(id('toggle-auto-reload')).trigger('click')

    // The consent names three numbers, so the call carries the three.
    expect(card.emitted('set-auto')).toEqual([
      [true, { amountEur: 10, triggerEur: 1, maxPerPeriod: 5 }],
    ])
  })

  it('leaves a line that is no whole euro to the server, which holds it', async () => {
    const card = mountCard({ settings: settings({ trigger_eur: 2.5 }) })

    await card.get(id('toggle-auto-reload')).trigger('click')

    expect(card.emitted('set-auto')).toEqual([[true, { amountEur: 10, maxPerPeriod: 5 }]])
  })

  it('saves only the numbers that changed while the automated reload is off', async () => {
    const card = mountCard({ settings: settings({ amount_eur: 20 }) })
    expect(card.find(id('btn-save-reload')).exists()).toBe(false)

    await card.get(id('select-reload-trigger')).setValue('10')
    await card.get(id('btn-save-reload')).trigger('click')

    expect(card.emitted('save')).toEqual([[{ triggerEur: 10 }]])
  })

  it('saves the whole rule while the automated reload is on, because that is a new consent', async () => {
    const card = mountCard({ settings: settings({ amount_eur: 20, auto: true }) })

    await card.get(id('select-reload-trigger')).setValue('10')
    await card.get(id('btn-save-reload')).trigger('click')

    expect(card.emitted('save')).toEqual([[{ amountEur: 20, triggerEur: 10, maxPerPeriod: 5 }]])
  })

  it('keeps the line the server holds in the list after another one was picked', async () => {
    const card = mountCard({ settings: settings({ trigger_eur: 2.5 }) })

    await card.get(id('select-reload-trigger')).setValue('5')

    expect(offered(card, 'select-reload-trigger')).toEqual(['1', '2', '2.5', '5'])
    await card.get(id('select-reload-trigger')).setValue('2.5')
    expect(card.find(id('btn-save-reload')).exists()).toBe(false)
  })

  it('moves the line under an amount that was lowered to it', async () => {
    const card = mountCard({ settings: settings({ amount_eur: 100, trigger_eur: 50 }) })

    await card.get(id('select-reload-amount')).setValue('20')

    expect((card.get(id('select-reload-trigger')).element as HTMLSelectElement).value).toBe('10')
    await card.get(id('btn-save-reload')).trigger('click')
    expect(card.emitted('save')).toEqual([[{ amountEur: 20, triggerEur: 10 }]])
  })

  it('shows what the server holds again after it answered', async () => {
    const card = mountCard()
    await card.get(id('select-reload-amount')).setValue('50')

    await card.setProps({ settings: settings({ amount_eur: 50 }) } as never)

    expect(card.find(id('btn-save-reload')).exists()).toBe(false)
    expect((card.get(id('select-reload-amount')).element as HTMLSelectElement).value).toBe('50')
  })

  it('asks for nothing without an amount, and says that one is needed', async () => {
    const card = mountCard({ settings: settings({ amount_eur: null }) })
    const field = card.get(id('select-reload-amount'))
    expect(field.attributes('aria-invalid')).toBe('false')

    await card.get(id('toggle-auto-reload')).trigger('click')

    expect(card.emitted('set-auto')).toBeUndefined()
    const refusal = card.get(id('error-reload-amount'))
    expect(refusal.attributes('role')).toBe('alert')
    expect(refusal.text()).toBe('Choose a whole amount between €10 and €200.')
    expect(field.attributes('aria-invalid')).toBe('true')
    expect(field.attributes('aria-describedby')).toBe(refusal.attributes('id'))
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

  it('says the rule in one sentence once it is on', () => {
    const card = mountCard({
      settings: settings({ auto: true, amount_eur: 20, trigger_eur: 5, cap: 3 }),
    })

    expect(card.get('#auto-reload-title').text()).toContain('Automated reload')
    expect(card.get(id('pill-auto-reload')).text()).toBe('On')
    expect(card.get(id('text-auto-reload-status')).text()).toBe(
      'On: when €5 or less is left, we add €20. At most 3 per billing month.'
    )
  })

  it('names the saved card with its expiry and how many reloads the month has had', () => {
    const card = mountCard()

    expect(card.get(id('text-saved-card')).text()).toBe('Visa ending in 4242, expires 03/2031')
    expect(card.get(id('list-auto-reload-facts')).text()).toContain(
      '1 of 5 automated reloads used in this billing month.'
    )
  })

  it('has no number of reloads to choose where the install allows one', () => {
    const card = mountCard({
      settings: settings({
        cap: 1,
        limits: { min_eur: 10, max_eur: 200, trigger_eur: 1, max_per_period: 1 },
      }),
    })

    expect(card.find(id('select-reload-cap')).exists()).toBe(false)
    expect(card.find(id('select-reload-trigger')).exists()).toBe(true)
  })

  it('is the amount and the payment method alone where the automated reload is not on offer', async () => {
    const card = mountCard({ settings: settings({ auto_available: false }) })

    expect(card.get('#auto-reload-title').text()).toBe('Reload amount')
    expect(card.find(id('toggle-auto-reload')).exists()).toBe(false)
    expect(card.find(id('pill-auto-reload')).exists()).toBe(false)
    expect(card.find(id('list-auto-reload-facts')).exists()).toBe(false)
    expect(card.find(id('select-reload-trigger')).exists()).toBe(false)
    expect(card.find(id('select-reload-cap')).exists()).toBe(false)
    expect(card.find(id('text-saved-card')).exists()).toBe(true)

    await card.get(id('select-reload-amount')).setValue('30')
    await card.get(id('btn-save-reload')).trigger('click')
    expect(card.emitted('save')).toEqual([[{ amountEur: 30 }]])
  })
})
