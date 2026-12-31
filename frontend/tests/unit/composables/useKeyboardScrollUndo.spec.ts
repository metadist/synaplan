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
  let wrapper: VueWrapper
  let field: HTMLInputElement
  const scrollTo = vi.fn(() => vi.stubGlobal('scrollY', 0))

  function mountComposable(): void {
    wrapper = mount(
      defineComponent({
        setup() {
          useKeyboardScrollUndo()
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

  describe('the focused field', () => {
    /** The page's own scroller, as tall as the page, with the field at `top`. */
    function fieldInScroller(top: number, height = 46): HTMLElement {
      const scroller = document.createElement('main')
      scroller.style.overflowY = 'auto'
      document.body.append(scroller)
      scroller.append(field)
      vi.spyOn(scroller, 'scrollHeight', 'get').mockReturnValue(1300)
      vi.spyOn(scroller, 'clientHeight', 'get').mockReturnValue(SHRUNK_PAGE)
      vi.spyOn(scroller, 'getBoundingClientRect').mockReturnValue(
        new DOMRect(0, 0, PAGE_WIDTH, SHRUNK_PAGE)
      )
      vi.spyOn(field, 'getBoundingClientRect').mockImplementation(
        () => new DOMRect(0, top - scroller.scrollTop, 300, height)
      )
      return scroller
    }

    afterEach(() => document.querySelector('main')?.remove())

    it('comes back into sight when the keyboard has covered it', () => {
      const scroller = fieldInScroller(630)
      openKeyboard()
      expect(scroller.scrollTop).toBe(630 + 23 - SHRUNK_PAGE / 2)
    })

    it('comes back when only a part of it shows', () => {
      const scroller = fieldInScroller(SHRUNK_PAGE - 20)
      openKeyboard()
      expect(scroller.scrollTop).toBeGreaterThan(0)
    })

    it.each([
      ['a field that shows', 200, 46],
      ['a tall text field that reaches below the keyboard', 200, 300],
    ])('stays where it is: %s', (_name, top, height) => {
      const scroller = fieldInScroller(top, height)
      openKeyboard()
      expect(scroller.scrollTop).toBe(0)
    })

    it('may be scrolled away while the keyboard stays open', () => {
      const scroller = fieldInScroller(200)
      openKeyboard()
      scroller.scrollTop = 600

      resize(SHRUNK_PAGE, 20, SHRUNK_PAGE - 20)
      resize(SHRUNK_PAGE, 0, SHRUNK_PAGE)
      expect(scroller.scrollTop).toBe(600)
    })

    it('comes back although a scroll of the page has seen the new height first', () => {
      const scroller = fieldInScroller(630)
      field.focus()
      report(SHRUNK_PAGE, 0, SHRUNK_PAGE)
      window.dispatchEvent(new Event('scroll'))
      viewport.dispatchEvent(new Event('resize'))
      expect(scroller.scrollTop).toBe(630 + 23 - SHRUNK_PAGE / 2)
    })

    it('comes back when a taller keyboard covers it', () => {
      const scroller = fieldInScroller(SHRUNK_PAGE - 50)
      openKeyboard()
      expect(scroller.scrollTop).toBe(0)

      resize(SHRUNK_PAGE - 45, 0, SHRUNK_PAGE - 45)
      expect(scroller.scrollTop).toBeGreaterThan(0)
    })

    it.each([
      ['above', 600],
      ['below', -200],
    ])('stays away %s when the keyboard grows after the person scrolled', (_name, scrolled) => {
      const scroller = fieldInScroller(200)
      openKeyboard()
      vi.spyOn(field, 'getBoundingClientRect').mockReturnValue(
        new DOMRect(0, 200 - scrolled, 300, 46)
      )

      resize(SHRUNK_PAGE - 45, 0, SHRUNK_PAGE - 45)
      expect(scroller.scrollTop).toBe(0)
    })

    it('comes back through a scroller inside the page scroller', () => {
      const page = fieldInScroller(630)
      const list = document.createElement('div')
      list.style.overflowY = 'auto'
      page.append(list)
      list.append(field)
      vi.spyOn(list, 'scrollHeight', 'get').mockReturnValue(400)
      vi.spyOn(list, 'clientHeight', 'get').mockReturnValue(200)
      vi.spyOn(list, 'getBoundingClientRect').mockImplementation(
        () => new DOMRect(0, 600 - page.scrollTop, PAGE_WIDTH, 200)
      )

      openKeyboard()
      expect(page.scrollTop).toBe(630 + 23 - SHRUNK_PAGE / 2)
    })

    it('is left alone when the keyboard closes', () => {
      const scroller = fieldInScroller(200)
      openKeyboard()
      scroller.scrollTop = 600
      resize(FULL_PAGE, 0, FULL_PAGE)
      expect(scroller.scrollTop).toBe(600)
    })

    it('is left alone on a zoomed page', () => {
      const scroller = fieldInScroller(630)
      viewport.scale = 1.142
      openKeyboard()
      expect(scroller.scrollTop).toBe(0)
    })
  })
})
