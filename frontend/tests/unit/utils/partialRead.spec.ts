import { describe, expect, it } from 'vitest'
import { partialReadNotice } from '@/utils/partialRead'

describe('partialReadNotice', () => {
  it('names how many pages were read', () => {
    expect(partialReadNotice('plan.pdf', { unit: 'page', total: 40, unread: 30 })).toEqual({
      key: 'chatInput.documentPartiallyRead.pages',
      params: { filename: 'plan.pdf', read: 10, total: 40 },
    })
  })

  it('counts slides for a deck', () => {
    expect(partialReadNotice('plan.pptx', { unit: 'slide', total: 12, unread: 9 })).toEqual({
      key: 'chatInput.documentPartiallyRead.slides',
      params: { filename: 'plan.pptx', read: 3, total: 12 },
    })
  })

  it('stays general when the server could not count', () => {
    const general = {
      key: 'chatInput.documentPartiallyRead.unknown',
      params: { filename: 'scan.docx' },
    }

    expect(partialReadNotice('scan.docx', { unit: 'page', total: null, unread: null })).toEqual(
      general
    )
    expect(partialReadNotice('scan.docx')).toEqual(general)
    expect(partialReadNotice('scan.docx', null)).toEqual(general)
  })

  it('does not say "0 of 40 pages" when nothing was read as a page', () => {
    expect(partialReadNotice('deck.pdf', { unit: 'page', total: 40, unread: 40 }).key).toBe(
      'chatInput.documentPartiallyRead.unknown'
    )
  })
})
