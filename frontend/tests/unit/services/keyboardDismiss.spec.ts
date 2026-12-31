import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  CLICK_WAIT_MS,
  KEYBOARD_TAP_MOVE_TOLERANCE_PX,
  initKeyboardDismiss,
} from '@/services/keyboardDismiss'

function pointer(type: string, el: Element, x: number, y: number): void {
  el.dispatchEvent(new PointerEvent(type, { bubbles: true, clientX: x, clientY: y }))
}

describe('initKeyboardDismiss', () => {
  let stop: () => void = () => {}
  let field: HTMLTextAreaElement
  let page: HTMLDivElement

  beforeEach(() => {
    document.body.replaceChildren()
    field = document.createElement('textarea')
    page = document.createElement('div')
    document.body.append(field, page)
    stop = initKeyboardDismiss()
    field.focus()
    expect(document.activeElement).toBe(field)
  })

  afterEach(() => {
    stop()
  })

  it('blurs the focused field on a tap outside it', () => {
    pointer('pointerdown', page, 100, 300)
    pointer('pointerup', page, 104, 296)
    expect(document.activeElement).not.toBe(field)
  })

  it('keeps the keyboard when the gesture was a scroll', () => {
    pointer('pointerdown', page, 100, 300)
    pointer('pointerup', page, 100, 300 - KEYBOARD_TAP_MOVE_TOLERANCE_PX - 1)
    expect(document.activeElement).toBe(field)
  })

  it('keeps the keyboard when the browser claims the gesture', () => {
    pointer('pointerdown', page, 100, 300)
    pointer('pointercancel', page, 100, 300)
    pointer('pointerup', page, 100, 300)
    expect(document.activeElement).toBe(field)
  })

  it('never dismisses for a press that starts on the field itself', () => {
    pointer('pointerdown', field, 10, 10)
    pointer('pointerup', field, 10, 10)
    expect(document.activeElement).toBe(field)
  })

  it('lets a tap on another field hand over focus', () => {
    const other = document.createElement('input')
    document.body.appendChild(other)
    pointer('pointerdown', page, 50, 50)
    pointer('pointerup', other, 50, 50)
    expect(document.activeElement).toBe(field)
  })

  it('keeps focus when a mouse press prevents its default to keep it', () => {
    const row = document.createElement('div')
    row.addEventListener('mousedown', (event) => event.preventDefault())
    document.body.appendChild(row)
    pointer('pointerdown', row, 100, 300)
    row.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }))
    pointer('pointerup', row, 100, 300)
    expect(document.activeElement).toBe(field)
  })

  it('still dismisses after a mouse press that keeps its default', () => {
    pointer('pointerdown', page, 100, 300)
    page.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }))
    pointer('pointerup', page, 100, 300)
    expect(document.activeElement).not.toBe(field)
  })

  /** A tap on touch: the click follows the pointer events. */
  function tapWithoutClick(el: Element): void {
    pointer('pointerdown', el, 100, 300)
    pointer('pointerup', el, 100, 300)
  }

  // A keyboard that closes before the click moves the page, and Safari on an iPhone
  // drops a click whose target has moved.
  it.each([
    ['a button', '<button>Cancel</button>'],
    ['an icon inside a button', '<button><svg></svg></button>'],
    ['a link', '<a href="#x">More</a>'],
    ['a label', '<label>Remember</label>'],
    ['a menu entry', '<div role="menuitem">Rename</div>'],
    ['a row that shows a pointer', '<div style="cursor: pointer">Chat</div>'],
  ])('closes the keyboard with the click on %s, not before', (_name, html) => {
    page.innerHTML = html
    const target = page.querySelector('svg') ?? page.firstElementChild!
    const focusedInHandler: (Element | null)[] = []
    target.addEventListener('click', () => focusedInHandler.push(document.activeElement))

    tapWithoutClick(target)
    expect(document.activeElement).toBe(field)

    target.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }))
    expect(focusedInHandler).toEqual([document.body])
    expect(document.activeElement).not.toBe(field)
  })

  it('leaves the focus with a control that takes it back in its click', () => {
    page.innerHTML = '<button>Send</button>'
    const button = page.firstElementChild as HTMLButtonElement
    button.addEventListener('click', () => field.focus())

    tapWithoutClick(button)
    button.click()
    expect(document.activeElement).toBe(field)
  })

  it('closes the keyboard at once on a disabled button, which sends no click', () => {
    page.innerHTML = '<button disabled style="cursor: pointer">Send</button>'
    tapWithoutClick(page.firstElementChild!)
    expect(document.activeElement).not.toBe(field)
  })

  describe('when no click follows', () => {
    beforeEach(() => vi.useFakeTimers())
    afterEach(() => vi.useRealTimers())

    it('closes the keyboard a moment later, also when the control has gone', () => {
      page.innerHTML = '<button>Remove</button>'
      tapWithoutClick(page.firstElementChild!)
      page.replaceChildren()

      vi.advanceTimersByTime(CLICK_WAIT_MS - 1)
      expect(document.activeElement).toBe(field)
      vi.advanceTimersByTime(1)
      expect(document.activeElement).not.toBe(field)
    })

    it('leaves a field alone that was tapped in the meantime', () => {
      page.innerHTML = '<button>Remove</button>'
      tapWithoutClick(page.firstElementChild!)
      pointer('pointerdown', field, 10, 10)
      pointer('pointerup', field, 10, 10)

      vi.advanceTimersByTime(CLICK_WAIT_MS)
      expect(document.activeElement).toBe(field)
    })

    it('leaves the focus that a click handler has set', () => {
      page.innerHTML = '<button>Send</button>'
      const button = page.firstElementChild as HTMLButtonElement
      button.addEventListener('click', () => field.focus())
      tapWithoutClick(button)
      button.click()

      vi.advanceTimersByTime(CLICK_WAIT_MS)
      expect(document.activeElement).toBe(field)
    })
  })

  it('forgets a tap whose click never came', () => {
    page.innerHTML = '<button>Cancel</button>'
    tapWithoutClick(page.firstElementChild!)
    pointer('pointerdown', field, 10, 10)
    pointer('pointerup', field, 10, 10)
    field.click()
    expect(document.activeElement).toBe(field)
  })

  it('does nothing while no text field is focused', () => {
    const checkbox = document.createElement('input')
    checkbox.type = 'checkbox'
    document.body.appendChild(checkbox)
    checkbox.focus()
    pointer('pointerdown', page, 100, 300)
    pointer('pointerup', page, 100, 300)
    expect(document.activeElement).toBe(checkbox)
  })
})
