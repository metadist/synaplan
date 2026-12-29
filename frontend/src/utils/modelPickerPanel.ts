import { visibleSpan } from './visibleSpan'

const PREFERRED_WIDTH = 368
const MARGIN = 12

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

  const frame = visibleSpan(trigger)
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
