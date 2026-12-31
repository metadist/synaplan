/** The width of the vertical system bar on one side of the window, in px (see `--edge-bar-*` in style.css). */
function edgeBar(side: 'left' | 'right'): number {
  const value = getComputedStyle(document.documentElement).getPropertyValue(`--edge-bar-${side}`)
  return Number.parseFloat(value) || 0
}

/**
 * The part of the window, left to right, that no vertical system bar covers.
 * For panels a script places: they must not open under the clock and battery
 * that an iPhone Duo shows at the side. Everywhere else it is the full width.
 */
export function usableSpan(): { left: number; right: number } {
  return { left: edgeBar('left'), right: window.innerWidth - edgeBar('right') }
}

/** Where a box of this width is centered as near `centerX` as fits between the bars, `gutter` px from either end. */
export function centerInSpan(centerX: number, width: number, gutter: number): number {
  const { left, right } = usableSpan()
  return Math.min(Math.max(centerX, left + gutter + width / 2), right - gutter - width / 2)
}

/**
 * For a fixed box that a library places against the whole window (the product
 * tour): moves it off a system bar, again after every time the library places
 * it. Uses `translate`, which the library leaves alone. Without a bar the box
 * stays where it was put.
 */
export function keepOffEdgeBar(box: HTMLElement, gutter: number): void {
  const place = () => {
    const span = usableSpan()
    const rect = box.getBoundingClientRect()
    const shifted = Number.parseFloat(box.style.translate) || 0
    const left = rect.left - shifted
    const right = rect.right - shifted
    let shift = 0
    if (span.right < window.innerWidth && right > span.right - gutter) {
      shift = Math.max(span.right - gutter - right, span.left + gutter - left)
    } else if (span.left > 0 && left < span.left + gutter) {
      shift = Math.min(span.left + gutter - left, span.right - gutter - right)
    }
    const translate = shift === 0 ? '' : `${shift}px`
    if (box.style.translate !== translate) box.style.translate = translate
  }
  new MutationObserver(place).observe(box, { attributes: true, attributeFilter: ['style'] })
  place()
}
