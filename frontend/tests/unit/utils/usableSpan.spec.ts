import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { centerInSpan, usableSpan } from '@/utils/usableSpan'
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
