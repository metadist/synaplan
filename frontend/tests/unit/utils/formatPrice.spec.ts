/**
 * Euro amounts of usage as a person reads them: a reload in whole euros, a
 * budget with cents, and a cost below a cent with enough decimals not to
 * read as free.
 */
import { afterEach, describe, expect, it } from 'vitest'
import { i18n } from '@/i18n'
import { formatEuros, formatUsageEuros } from '@/utils/formatPrice'

describe('formatPrice', () => {
  afterEach(() => {
    i18n.global.locale.value = 'en'
  })

  it('writes a budget with its cents and a reload amount without', () => {
    expect(formatEuros(3)).toBe('€3.00')
    expect(formatEuros(11.754)).toBe('€11.75')
    expect(formatEuros(10, true)).toBe('€10')
  })

  it('writes the amount the way the language of the person does', () => {
    i18n.global.locale.value = 'de'

    expect(formatEuros(11.75).replace(/\s/g, ' ')).toBe('11,75 €')
    expect(formatEuros(100, true).replace(/\s/g, ' ')).toBe('100 €')
  })

  it('shows four decimals for a cost below a cent, and two from a cent up', () => {
    expect(formatUsageEuros(0.0004)).toBe('€0.0004')
    expect(formatUsageEuros(0)).toBe('€0.00')
    expect(formatUsageEuros(0.01)).toBe('€0.01')
    expect(formatUsageEuros(1.2549)).toBe('€1.25')
  })
})
