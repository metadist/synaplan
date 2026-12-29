import { afterEach, describe, expect, it, vi } from 'vitest'
import { modelPickerPanelStyle } from '@/utils/modelPickerPanel'

const place = (element: HTMLElement, left: number, right: number): HTMLElement => {
  vi.spyOn(element, 'getBoundingClientRect').mockReturnValue(new DOMRect(left, 0, right - left, 44))
  return element
}

/** The edges the panel gets on screen, from the style and the button it hangs on. */
const edges = (button: HTMLElement): [number, number] => {
  const style = modelPickerPanelStyle(button)
  const right = button.getBoundingClientRect().right - parseFloat(style?.right ?? '')
  return [right - parseFloat(style?.width ?? ''), right]
}

/** A button in a chat pane; `overflow` says whether the pane cuts what leaves it. */
const buttonIn = (
  pane: [number, number],
  button: [number, number],
  overflow = 'hidden'
): HTMLElement => {
  const outer = place(document.createElement('div'), ...pane)
  outer.style.overflowX = overflow
  const row = place(document.createElement('div'), ...pane)
  const trigger = place(document.createElement('button'), ...button)
  row.append(trigger)
  outer.append(row)
  document.body.append(outer)
  return trigger
}

describe('modelPickerPanelStyle', () => {
  afterEach(() => {
    document.body.replaceChildren()
    vi.unstubAllGlobals()
  })

  it('hangs on the right edge of the button where the chat is wide', () => {
    vi.stubGlobal('innerWidth', 1440)
    expect(edges(buttonIn([336, 1440], [949, 1151]))).toEqual([783, 1151])
  })

  it('moves right to stay inside a narrow chat in a wide window', () => {
    vi.stubGlobal('innerWidth', 1440)
    expect(edges(buttonIn([336, 778], [587, 649]))).toEqual([348, 716])
  })

  it('ignores a parent that does not cut', () => {
    vi.stubGlobal('innerWidth', 1440)
    expect(edges(buttonIn([336, 778], [587, 649], 'visible'))).toEqual([281, 649])
  })

  it('is as wide as the frame allows where 23rem do not fit', () => {
    vi.stubGlobal('innerWidth', 320)
    expect(edges(buttonIn([0, 320], [125, 195]))).toEqual([12, 308])
  })

  it('says nothing about a button that is not on screen', () => {
    expect(modelPickerPanelStyle(place(document.createElement('button'), 0, 0))).toBeNull()
  })
})
