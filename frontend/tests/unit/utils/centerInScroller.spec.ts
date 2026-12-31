import { describe, expect, it, vi } from 'vitest'
import { centerInScroller } from '@/utils/centerInScroller'

function box(top: number, height: number): HTMLElement {
  const el = document.createElement('div')
  vi.spyOn(el, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, top, 300, height))
  return el
}

describe('centerInScroller', () => {
  it('moves the middle of the element to the middle of the scroller', () => {
    const scroller = box(100, 400)
    scroller.scrollTop = 50

    centerInScroller(scroller, box(700, 40))
    expect(scroller.scrollTop).toBe(50 + 720 - 300)
  })

  it('leaves every container around the scroller where it is', () => {
    const outer = document.createElement('div')
    const scroller = box(100, 400)
    const item = box(700, 40)
    item.scrollIntoView = vi.fn()
    outer.append(scroller)
    scroller.append(item)

    centerInScroller(scroller, item)
    expect(outer.scrollTop).toBe(0)
    expect(item.scrollIntoView).not.toHaveBeenCalled()
  })

  it('does nothing without a scroller or an element', () => {
    const scroller = box(100, 400)

    centerInScroller(scroller, undefined)
    centerInScroller(null, scroller)
    expect(scroller.scrollTop).toBe(0)
  })
})
