import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import { useKeyboardScrollUndo } from '@/composables/useKeyboardScrollUndo'

const native = vi.hoisted(() => ({ value: false }))
vi.mock('@/services/api/nativeRuntime', () => ({ isNativeApp: () => native.value }))

/** Sizes measured in Safari on an iPhone 17 (iOS 27.3), portrait. */
const PAGE_WIDTH = 402
const FULL_PAGE = 714
const SHRUNK_PAGE = 384
/** What Safari leaves scrolled behind the keyboard. */
const LEFTOVER = 98

class FakeViewport extends EventTarget {
  height = FULL_PAGE
  scale = 1
}

describe('useKeyboardScrollUndo', () => {
  let viewport: FakeViewport
  let active: boolean
  let wrapper: VueWrapper
  let field: HTMLInputElement
  const scrollTo = vi.fn(() => vi.stubGlobal('scrollY', 0))

  function mountComposable(): void {
    wrapper = mount(
      defineComponent({
        setup() {
          useKeyboardScrollUndo(() => active)
          return () => h('div')
        },
      })
    )
  }

  /** What Safari reports at one moment: the page, its scroll, and the part in sight. */
  function report(pageHeight: number, scrollY: number, visibleHeight: number): void {
    vi.spyOn(document.documentElement, 'clientHeight', 'get').mockReturnValue(pageHeight)
    vi.stubGlobal('scrollY', scrollY)
    viewport.height = visibleHeight
  }

  /** One `resize` event of the visual viewport. */
  function resize(pageHeight: number, scrollY: number, visibleHeight: number): void {
    report(pageHeight, scrollY, visibleHeight)
    viewport.dispatchEvent(new Event('resize'))
  }

  /** One `scroll` event of the page. */
  function scroll(scrollY: number, visibleHeight: number): void {
    report(document.documentElement.clientHeight, scrollY, visibleHeight)
    window.dispatchEvent(new Event('scroll'))
  }

  /** A finger goes down (1) or lifts (0). */
  function finger(type: 'touchstart' | 'touchend' | 'touchcancel', fingersDown: number): void {
    window.dispatchEvent(Object.assign(new Event(type), { touches: { length: fingersDown } }))
  }

  /** The keyboard opens for the focused field and the page shrinks to the rest. */
  function openKeyboard(): void {
    field.focus()
    resize(SHRUNK_PAGE, 0, SHRUNK_PAGE)
  }

  function closeKeyboard(): void {
    field.blur()
    resize(FULL_PAGE, 0, FULL_PAGE)
  }

  beforeEach(() => {
    viewport = new FakeViewport()
    active = true
    native.value = false
    scrollTo.mockClear()
    vi.stubGlobal('visualViewport', viewport)
    vi.stubGlobal('scrollTo', scrollTo)
    vi.stubGlobal('scrollY', 0)
    vi.spyOn(document.documentElement, 'clientWidth', 'get').mockReturnValue(PAGE_WIDTH)
    vi.spyOn(document.documentElement, 'clientHeight', 'get').mockReturnValue(FULL_PAGE)
    field = document.createElement('input')
    document.body.appendChild(field)
    mountComposable()
  })

  afterEach(() => {
    wrapper.unmount()
    field.remove()
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
  })

  it('undoes the scroll that follows the shrinking of the page, as it happens', () => {
    openKeyboard()
    expect(scrollTo).not.toHaveBeenCalled()

    scroll(LEFTOVER, SHRUNK_PAGE)
    expect(scrollTo).toHaveBeenCalledExactlyOnceWith(0, 0)
  })

  it('undoes a scroll that is first seen when the visible part changes', () => {
    openKeyboard()

    resize(SHRUNK_PAGE, LEFTOVER, SHRUNK_PAGE - LEFTOVER)
    expect(scrollTo).toHaveBeenCalledExactlyOnceWith(0, 0)
  })

  it('accepts heights that differ by a fraction of a pixel', () => {
    openKeyboard()

    resize(SHRUNK_PAGE, LEFTOVER, SHRUNK_PAGE - LEFTOVER - 0.6)
    expect(scrollTo).toHaveBeenCalledOnce()
  })

  it('leaves the page to a finger that drags it and takes it back when the finger lifts', () => {
    openKeyboard()

    finger('touchstart', 1)
    for (const dragged of [9, 38, LEFTOVER]) {
      resize(SHRUNK_PAGE, dragged, SHRUNK_PAGE - dragged)
      scroll(dragged, SHRUNK_PAGE - dragged)
    }
    expect(scrollTo).not.toHaveBeenCalled()

    finger('touchend', 0)
    expect(scrollTo).toHaveBeenCalledExactlyOnceWith(0, 0)
  })

  it('waits for the last of two fingers', () => {
    openKeyboard()
    finger('touchstart', 2)
    scroll(LEFTOVER, SHRUNK_PAGE - LEFTOVER)

    finger('touchend', 1)
    expect(scrollTo).not.toHaveBeenCalled()

    finger('touchcancel', 0)
    expect(scrollTo).toHaveBeenCalledOnce()
  })

  it('takes back what the page glides on after the finger has lifted', () => {
    openKeyboard()
    finger('touchstart', 1)
    finger('touchend', 0)

    for (const glided of [20, 12, 3]) scroll(glided, SHRUNK_PAGE - glided)
    expect(scrollTo).toHaveBeenCalledTimes(3)
  })

  it('works again each time the keyboard opens', () => {
    for (let round = 1; round <= 2; round++) {
      openKeyboard()
      scroll(LEFTOVER, SHRUNK_PAGE)
      expect(scrollTo).toHaveBeenCalledTimes(round)
      closeKeyboard()
    }
  })

  it('keeps working when the keyboard changes its height', () => {
    openKeyboard()
    resize(SHRUNK_PAGE + 40, 0, SHRUNK_PAGE + 40)

    scroll(LEFTOVER, SHRUNK_PAGE + 40)
    expect(scrollTo).toHaveBeenCalledOnce()
  })

  it('keeps working while the keyboard stays open between two fields', () => {
    openKeyboard()
    field.blur()
    finger('touchend', 0)
    field.focus()

    scroll(LEFTOVER, SHRUNK_PAGE)
    expect(scrollTo).toHaveBeenCalledOnce()
  })

  it('knows a keyboard that was open before it became active', () => {
    active = false
    openKeyboard()
    scroll(LEFTOVER, SHRUNK_PAGE)
    expect(scrollTo).not.toHaveBeenCalled()

    active = true
    resize(SHRUNK_PAGE, LEFTOVER, SHRUNK_PAGE - LEFTOVER)
    expect(scrollTo).toHaveBeenCalledOnce()
  })

  it('leaves a scroll alone once the keyboard is closed', () => {
    openKeyboard()
    closeKeyboard()

    scroll(30, FULL_PAGE)
    expect(scrollTo).not.toHaveBeenCalled()
  })

  it('does not take a page that shrinks without a focused field for a keyboard', () => {
    resize(SHRUNK_PAGE, 0, SHRUNK_PAGE)
    field.focus()

    scroll(LEFTOVER, SHRUNK_PAGE)
    expect(scrollTo).not.toHaveBeenCalled()
  })

  it('keeps the scroll under a keyboard that covers the page', () => {
    field.focus()
    resize(FULL_PAGE, 182, SHRUNK_PAGE)
    scroll(FULL_PAGE - SHRUNK_PAGE, SHRUNK_PAGE)
    finger('touchend', 0)
    expect(scrollTo).not.toHaveBeenCalled()
  })

  it('keeps the scroll after a turn of the device, even at the end of the page', () => {
    field.focus()
    vi.spyOn(document.documentElement, 'clientWidth', 'get').mockReturnValue(874)

    resize(340, 210, 130)
    finger('touchend', 0)
    expect(scrollTo).not.toHaveBeenCalled()
  })

  it('forgets the keyboard after a turn of the device', () => {
    openKeyboard()
    vi.spyOn(document.documentElement, 'clientWidth', 'get').mockReturnValue(874)

    resize(150, 60, 90)
    expect(scrollTo).not.toHaveBeenCalled()
  })

  it('keeps the scroll while a part of the shrunk page is still hidden below', () => {
    openKeyboard()

    resize(SHRUNK_PAGE, 40, 200)
    expect(scrollTo).not.toHaveBeenCalled()
  })

  it('keeps the scroll on a zoomed page', () => {
    openKeyboard()
    viewport.scale = 1.142

    resize(SHRUNK_PAGE, 133, SHRUNK_PAGE - 133)
    expect(scrollTo).not.toHaveBeenCalled()
  })

  it('does nothing while it is not active', () => {
    active = false
    openKeyboard()

    scroll(LEFTOVER, SHRUNK_PAGE)
    finger('touchend', 0)
    expect(scrollTo).not.toHaveBeenCalled()
  })

  it('does nothing in the native app', () => {
    wrapper.unmount()
    native.value = true
    mountComposable()
    openKeyboard()

    scroll(LEFTOVER, SHRUNK_PAGE)
    resize(SHRUNK_PAGE, LEFTOVER, SHRUNK_PAGE - LEFTOVER)
    finger('touchend', 0)
    expect(scrollTo).not.toHaveBeenCalled()
  })

  it('does nothing in a browser without a visual viewport', () => {
    wrapper.unmount()
    vi.stubGlobal('visualViewport', null)
    mountComposable()
    field.focus()
    report(SHRUNK_PAGE, LEFTOVER, SHRUNK_PAGE)

    window.dispatchEvent(new Event('scroll'))
    finger('touchend', 0)
    expect(scrollTo).not.toHaveBeenCalled()
  })

  it('stops listening after unmount', () => {
    openKeyboard()
    wrapper.unmount()

    scroll(LEFTOVER, SHRUNK_PAGE)
    resize(SHRUNK_PAGE, LEFTOVER, SHRUNK_PAGE - LEFTOVER)
    finger('touchend', 0)
    expect(scrollTo).not.toHaveBeenCalled()
  })
})
