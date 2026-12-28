import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import { useKeyboardScrollUndo } from '@/composables/useKeyboardScrollUndo'

const native = vi.hoisted(() => ({ value: false }))
vi.mock('@/services/api/nativeRuntime', () => ({ isNativeApp: () => native.value }))

/** Page heights measured in Safari on an iPhone 17 (iOS 27.3), portrait. */
const FULL_PAGE = 714
const SHRUNK_PAGE = 384

class FakeViewport extends EventTarget {
  height = FULL_PAGE
  scale = 1
}

describe('useKeyboardScrollUndo', () => {
  let viewport: FakeViewport
  let active: boolean
  let wrapper: VueWrapper
  const scrollTo = vi.fn(() => vi.stubGlobal('scrollY', 0))

  /** One `resize` event of the visual viewport, with what Safari reports at that moment. */
  function resize(pageHeight: number, scrollY: number, visibleHeight: number): void {
    vi.spyOn(document.documentElement, 'clientHeight', 'get').mockReturnValue(pageHeight)
    vi.stubGlobal('scrollY', scrollY)
    viewport.height = visibleHeight
    viewport.dispatchEvent(new Event('resize'))
  }

  beforeEach(() => {
    viewport = new FakeViewport()
    active = true
    native.value = false
    scrollTo.mockClear()
    vi.stubGlobal('visualViewport', viewport)
    vi.stubGlobal('scrollTo', scrollTo)
    vi.stubGlobal('scrollY', 0)
    vi.spyOn(document.documentElement, 'clientHeight', 'get').mockReturnValue(FULL_PAGE)
    wrapper = mount(
      defineComponent({
        setup() {
          useKeyboardScrollUndo(() => active)
          return () => h('div')
        },
      })
    )
  })

  afterEach(() => {
    wrapper.unmount()
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
  })

  it('undoes a scroll that comes with the shrinking of the page', () => {
    resize(SHRUNK_PAGE, 182, SHRUNK_PAGE)
    expect(scrollTo).toHaveBeenCalledExactlyOnceWith(0, 0)
  })

  it('undoes a scroll that comes after the shrinking of the page', () => {
    resize(SHRUNK_PAGE, 0, SHRUNK_PAGE)
    expect(scrollTo).not.toHaveBeenCalled()

    resize(SHRUNK_PAGE, 98, SHRUNK_PAGE - 98)
    expect(scrollTo).toHaveBeenCalledExactlyOnceWith(0, 0)
  })

  it('accepts heights that differ by a fraction of a pixel', () => {
    resize(SHRUNK_PAGE, 98, SHRUNK_PAGE - 98.6)
    expect(scrollTo).toHaveBeenCalledOnce()
  })

  it('leaves the page to the finger that drags it later', () => {
    resize(SHRUNK_PAGE, 182, SHRUNK_PAGE)
    scrollTo.mockClear()

    for (const scrolled of [9, 38, 98]) resize(SHRUNK_PAGE, scrolled, SHRUNK_PAGE - scrolled)
    expect(scrollTo).not.toHaveBeenCalled()
  })

  it('works again each time the keyboard opens', () => {
    for (let round = 1; round <= 2; round++) {
      resize(SHRUNK_PAGE, 98, SHRUNK_PAGE - 98)
      expect(scrollTo).toHaveBeenCalledTimes(round)
      resize(FULL_PAGE, 0, FULL_PAGE)
    }
  })

  it('keeps the scroll under a keyboard that covers the page', () => {
    resize(FULL_PAGE, 182, SHRUNK_PAGE)
    expect(scrollTo).not.toHaveBeenCalled()
  })

  it('keeps the scroll while a part of a lower page is hidden, as after a rotation', () => {
    resize(340, 120, 130)
    expect(scrollTo).not.toHaveBeenCalled()
  })

  it('keeps the scroll on a zoomed page', () => {
    viewport.scale = 1.142
    resize(SHRUNK_PAGE, 133, SHRUNK_PAGE - 133)
    expect(scrollTo).not.toHaveBeenCalled()
  })

  it('does nothing while it is not active', () => {
    active = false
    resize(SHRUNK_PAGE, 182, SHRUNK_PAGE)
    expect(scrollTo).not.toHaveBeenCalled()
  })

  it('does nothing in the native app', () => {
    native.value = true
    resize(SHRUNK_PAGE, 182, SHRUNK_PAGE)
    expect(scrollTo).not.toHaveBeenCalled()
  })

  it('stops listening after unmount', () => {
    wrapper.unmount()
    resize(SHRUNK_PAGE, 182, SHRUNK_PAGE)
    expect(scrollTo).not.toHaveBeenCalled()
  })
})
