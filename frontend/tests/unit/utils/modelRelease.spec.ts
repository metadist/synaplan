import { describe, expect, it } from 'vitest'
import { formatReleaseMonth, withReleaseMonth } from '@/utils/modelRelease'

describe('modelRelease', () => {
  it('formats the month in the reader language', () => {
    expect(formatReleaseMonth('2026-09', 'en')).toBe('Sep 2026')
    expect(formatReleaseMonth('2026-03', 'de')).toBe('März 2026')
  })

  it('follows a change of language after the first format', () => {
    expect(formatReleaseMonth('2026-05', 'en')).toBe('May 2026')
    expect(formatReleaseMonth('2026-05', 'fr')).toBe('mai 2026')
    expect(formatReleaseMonth('2026-05', 'en')).toBe('May 2026')
  })

  it('stays on the given month in every time zone', () => {
    expect(formatReleaseMonth('2026-01', 'en')).toBe('Jan 2026')
    expect(formatReleaseMonth('2026-12', 'en')).toBe('Dec 2026')
  })

  it('shows nothing for a missing or malformed month', () => {
    expect(formatReleaseMonth(null, 'en')).toBe('')
    expect(formatReleaseMonth(undefined, 'en')).toBe('')
    expect(formatReleaseMonth('2026-13', 'en')).toBe('')
    expect(formatReleaseMonth('2026-09-28', 'en')).toBe('')
  })

  it('joins a label and the month with a middle dot, or shows the label alone', () => {
    expect(withReleaseMonth('Anthropic', '2026-09', 'en')).toBe('Anthropic · Sep 2026')
    expect(withReleaseMonth('Anthropic', null, 'en')).toBe('Anthropic')
  })
})
