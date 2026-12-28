const PREFERRED_WIDTH = 368
const MARGIN = 12

/**
 * The part of the window in which the element can be seen, left to right:
 * every ancestor that clips cuts it down. A chat beside a project page is far
 * narrower than the window.
 */
function visibleFrame(element: HTMLElement): { left: number; right: number } {
  let left = 0
  let right = window.innerWidth
  for (let node = element.parentElement; node; node = node.parentElement) {
    const overflow = getComputedStyle(node).overflowX
    if (overflow === 'visible' || overflow === '') continue
    const rect = node.getBoundingClientRect()
    left = Math.max(left, rect.left)
    right = Math.min(right, rect.right)
  }
  return { left, right }
}

/**
 * The model chip sits left of the send button, so a right-aligned panel can
 * run off the left edge of a phone or of a narrow chat. Grow it to at most
 * 23rem, then shift it right until both edges stay inside the visible frame.
 */
export function modelPickerPanelStyle(
  trigger: HTMLElement
): { width: string; right: string } | null {
  const rect = trigger.getBoundingClientRect()
  if (rect.width === 0 && rect.right === 0) return null

  const frame = visibleFrame(trigger)
  const preferred = Math.min(PREFERRED_WIDTH, frame.right - frame.left - MARGIN * 2)
  const spaceLeft = rect.right - frame.left - MARGIN
  if (spaceLeft >= preferred) {
    return { width: `${preferred}px`, right: '0px' }
  }

  const maxShift = Math.max(0, frame.right - MARGIN - rect.right)
  const shift = Math.min(Math.max(0, preferred - spaceLeft), maxShift)
  return {
    width: `${Math.max(0, spaceLeft + shift)}px`,
    right: `${-shift}px`,
  }
}
