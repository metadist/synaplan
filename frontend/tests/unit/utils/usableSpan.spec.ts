import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { centerInSpan, keepOffEdgeBar, usableSpan } from '@/utils/usableSpan'
import { visibleSpan } from '@/utils/visibleSpan'

const root = document.documentElement

beforeEach(() => vi.stubGlobal('innerWidth', 466))
afterEach(() => {
  root.style.removeProperty('--edge-bar-left')
  root.style.removeProperty('--edge-bar-right')
  vi.unstubAllGlobals()
})

describe('usableSpan', () => {
  it('is the whole window without a side bar', () => {
    expect(usableSpan()).toEqual({ left: 0, right: 466 })
  })

  it('ends where the bar at the right begins', () => {
    root.style.setProperty('--edge-bar-right', '84px')
    expect(usableSpan()).toEqual({ left: 0, right: 382 })
  })

  it('starts after the bar at the left', () => {
    root.style.setProperty('--edge-bar-left', '84px')
    expect(usableSpan()).toEqual({ left: 84, right: 466 })
  })

  it('limits what counts as visible, so menus stay clear of the bar', () => {
    root.style.setProperty('--edge-bar-right', '84px')
    expect(visibleSpan(document.body)).toEqual({ left: 0, right: 382 })
  })
})

describe('centerInSpan', () => {
  it('leaves a box where it is while it fits', () => {
    expect(centerInSpan(200, 100, 16)).toBe(200)
  })

  it('moves a box off the bar and off the window edge', () => {
    root.style.setProperty('--edge-bar-right', '84px')
    expect(centerInSpan(400, 100, 16)).toBe(382 - 16 - 50)
    expect(centerInSpan(10, 100, 16)).toBe(16 + 50)
  })
})

describe('keepOffEdgeBar', () => {
  /** A box whose painted place follows its `left` and `translate`, as in a browser. */
  function box(left: number, width: number): HTMLElement {
    const el = document.createElement('div')
    el.style.left = `${left}px`
    el.getBoundingClientRect = () => {
      const x = Number.parseFloat(el.style.left) + (Number.parseFloat(el.style.translate) || 0)
      return new DOMRect(x, 0, width, 40)
    }
    return el
  }

  it('leaves the box alone where no bar exists', () => {
    const el = box(150, 316)
    keepOffEdgeBar(el, 6)
    expect(el.style.translate).toBe('')
  })

  it('moves it off a bar at the right', () => {
    root.style.setProperty('--edge-bar-right', '84px')
    const el = box(120, 300)
    keepOffEdgeBar(el, 6)
    expect(el.getBoundingClientRect().right).toBe(382 - 6)
  })

  it('moves it off a bar at the left', () => {
    root.style.setProperty('--edge-bar-left', '84px')
    const el = box(10, 300)
    keepOffEdgeBar(el, 6)
    expect(el.getBoundingClientRect().left).toBe(84 + 6)
  })

  it('follows when the library places the box again', async () => {
    root.style.setProperty('--edge-bar-right', '84px')
    const el = box(120, 300)
    keepOffEdgeBar(el, 6)
    el.style.left = '20px'
    await vi.waitFor(() => expect(el.style.translate).toBe(''))
  })
})
