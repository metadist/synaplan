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
