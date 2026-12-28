/**
 * The lists of the automated reload and the rule they make: what is offered
 * is what the server accepts, and a consent carries the whole rule.
 */
import { describe, expect, it } from 'vitest'
import type { ReloadSettings } from '@/services/api/subscriptionApi'
import { amountChoices, changedNumbers, lineChoices, lineUnder, ruleOf } from '@/utils/reloadRule'

function settings(overrides: Record<string, unknown> = {}): ReloadSettings {
  return {
    amount_eur: 10,
    trigger_eur: 1,
    cap: 5,
    limits: { min_eur: 10, max_eur: 200, trigger_eur: 1, max_per_period: 5 },
    ...overrides,
  } as unknown as ReloadSettings
}

describe('reloadRule', () => {
  it('offers the common amounts inside the limits, the limits, and the stored amount', () => {
    expect(amountChoices(settings())).toEqual([10, 20, 30, 50, 100, 150, 200])
    expect(
      amountChoices(
        settings({
          amount_eur: 35,
          limits: { min_eur: 15, max_eur: 120, trigger_eur: 1, max_per_period: 5 },
        })
      )
    ).toEqual([15, 20, 30, 35, 50, 100, 120])
    expect(amountChoices(settings({ amount_eur: null }))).toEqual([10, 20, 30, 50, 100, 150, 200])
  })

  it('offers only lines under the amount, with the one the server holds and the one picked', () => {
    expect(lineChoices(settings(), 10, 1)).toEqual([1, 2, 5])
    expect(lineChoices(settings(), 200, 1)).toEqual([1, 2, 5, 10, 20, 50, 100])
    expect(lineChoices(settings({ trigger_eur: 2.5 }), 10, 5)).toEqual([1, 2, 2.5, 5])
    // A stored line at or above a lower amount is not offered for it.
    expect(lineChoices(settings({ trigger_eur: 50 }), 20, 10)).toEqual([1, 2, 5, 10])
    // Without an amount the largest one bounds the list.
    expect(lineChoices(settings(), null, 1)).toEqual([1, 2, 5, 10, 20, 50, 100])
    expect(lineChoices(settings({ trigger_eur: 1 }), 1, 1)).toEqual([])
  })

  it('names the highest common line under an amount', () => {
    expect(lineUnder(20)).toBe(10)
    expect(lineUnder(10)).toBe(5)
    expect(lineUnder(1)).toBeNull()
  })

  it('lists only what differs from the server', () => {
    expect(changedNumbers(settings(), { amount: 10, trigger: 1, cap: 5 })).toEqual({})
    expect(changedNumbers(settings(), { amount: 20, trigger: 5, cap: 5 })).toEqual({
      amountEur: 20,
      triggerEur: 5,
    })
    expect(
      changedNumbers(settings({ amount_eur: null }), { amount: null, trigger: 1, cap: 2 })
    ).toEqual({ maxPerPeriod: 2 })
  })

  it('makes the whole rule of what is picked, and leaves out what cannot be sent', () => {
    expect(ruleOf(settings(), { amount: 20, trigger: 5, cap: 3 })).toEqual({
      amountEur: 20,
      triggerEur: 5,
      maxPerPeriod: 3,
    })
    // The install's own line is no whole euro: the server keeps it.
    expect(ruleOf(settings(), { amount: 20, trigger: 2.5, cap: 3 })).toEqual({
      amountEur: 20,
      maxPerPeriod: 3,
    })
    // "When nothing is left", and a line at or above the amount, are the server's to hold as well.
    expect(ruleOf(settings(), { amount: 20, trigger: 0, cap: 3 })).toEqual({
      amountEur: 20,
      maxPerPeriod: 3,
    })
    expect(ruleOf(settings(), { amount: 10, trigger: 10, cap: 3 })).toEqual({
      amountEur: 10,
      maxPerPeriod: 3,
    })
    // A month that allows none has no number to choose.
    expect(
      ruleOf(
        settings({ limits: { min_eur: 10, max_eur: 200, trigger_eur: 1, max_per_period: 0 } }),
        {
          amount: 20,
          trigger: 5,
          cap: 0,
        }
      )
    ).toEqual({ amountEur: 20, triggerEur: 5 })
    expect(ruleOf(settings(), { amount: null, trigger: 1, cap: 5 })).toEqual({ maxPerPeriod: 5 })
  })
})
