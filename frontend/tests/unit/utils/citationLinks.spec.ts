import { describe, it, expect } from 'vitest'
import { citedSourceNumbers, replaceCitationMarkers } from '@/utils/citationLinks'
import { breakPlaceholdersInAttributes } from '@/utils/placeholderGuard'

describe('replaceCitationMarkers', () => {
  it('replaces a bare [1] marker with a source-ref anchor', () => {
    const result = replaceCitationMarkers('Paris [1]', 3)
    expect(result).toContain('class="source-ref')
    expect(result).toContain('data-source-index="0"')
    expect(result).toContain('>1<')
  })

  it('keeps its classes on the way through the markdown renderer', () => {
    const badge = replaceCitationMarkers('[1]', 1)
    expect(breakPlaceholdersInAttributes(badge)).toBe(badge)
  })

  it('replaces [1†source] (dagger suffix) with a source-ref anchor', () => {
    const result = replaceCitationMarkers('Paris [1†source]', 3)
    expect(result).toContain('class="source-ref')
    expect(result).toContain('data-source-index="0"')
    expect(result).toContain('>1<')
    expect(result).not.toContain('†source')
  })

  it('replaces [1↑source] (arrow suffix) with a source-ref anchor', () => {
    const result = replaceCitationMarkers('Paris [1↑source]', 3)
    expect(result).toContain('class="source-ref')
    expect(result).toContain('data-source-index="0"')
    expect(result).not.toContain('↑source')
  })

  it('replaces [1‡source] (double-dagger suffix) with a source-ref anchor', () => {
    const result = replaceCitationMarkers('Paris [1‡source]', 3)
    expect(result).toContain('class="source-ref')
    expect(result).toContain('data-source-index="0"')
    expect(result).not.toContain('‡source')
  })

  it('replaces multiple citations in one string', () => {
    const result = replaceCitationMarkers('Paris [1†source] and Berlin [2†source].', 3)
    expect(result).toContain('data-source-index="0"')
    expect(result).toContain('data-source-index="1"')
  })

  it('uses 0-based index (citation [2] → data-source-index="1")', () => {
    const result = replaceCitationMarkers('text [2]', 3)
    expect(result).toContain('data-source-index="1"')
    expect(result).toContain('>2<')
  })

  it('leaves a citation unchanged when index exceeds sourceCount', () => {
    const result = replaceCitationMarkers('text [5†source]', 3)
    expect(result).toBe('text [5†source]')
  })

  it('leaves a citation unchanged when sourceCount is 0', () => {
    const result = replaceCitationMarkers('text [1]', 0)
    expect(result).toBe('text [1]')
  })

  it('does not match [1 und 2] (space after digit, no dagger)', () => {
    const result = replaceCitationMarkers('see [1 und 2]', 5)
    expect(result).toBe('see [1 und 2]')
  })

  it('returns content unchanged when there are no citation markers', () => {
    const text = 'No citations here at all.'
    expect(replaceCitationMarkers(text, 5)).toBe(text)
  })

  it('anchor includes href="#" but no inline event handler', () => {
    const result = replaceCitationMarkers('[1]', 1)
    expect(result).toContain('href="#"')
    // No inline onclick: DOMPurify strips event-handler attributes, so the
    // default navigation is prevented in the Vue click handler instead.
    expect(result).not.toContain('onclick')
  })
})

describe('citedSourceNumbers', () => {
  const cited = (answer: string, highest = 20) =>
    [...citedSourceNumbers(answer, highest)].sort((a, b) => a - b)

  it('reads single, adjacent and listed citations', () => {
    expect(cited('See [3], then [1][18] and [2, 4; 5].')).toEqual([1, 2, 3, 4, 5, 18])
  })

  it('reads the label the context gives a source, and a provider suffix', () => {
    expect(cited('In [Source 3] and [sources 4, 5], also [7†source].')).toEqual([3, 4, 5, 7])
  })

  it('reads a range and stops at the highest source', () => {
    expect(cited('Covered in [3-5] and [18–99999999999].')).toEqual([3, 4, 5, 18, 19, 20])
  })

  it('skips code and Markdown links', () => {
    const answer = 'Use `rows[1]`, see [2](https://example.com).\n```js\nconst a = list[3]\n```'
    expect(cited(answer)).toEqual([])
  })

  it('reads nothing from other brackets', () => {
    expect(cited('In [2024-2025], [Memory:4], [x] and [0].')).toEqual([])
  })
})
