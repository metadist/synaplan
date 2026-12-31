/**
 * Scrolls `scroller`, and nothing else, so that `el` sits in its middle.
 *
 * `el.scrollIntoView()` also moves every scroll container around the scroller.
 * <body> is one although it hides its overflow, so the whole page would shift
 * and stay there.
 */
export function centerInScroller(scroller?: HTMLElement | null, el?: HTMLElement): void {
  if (!scroller || !el) return
  const outer = scroller.getBoundingClientRect()
  const inner = el.getBoundingClientRect()
  scroller.scrollTop += inner.top + inner.height / 2 - (outer.top + outer.height / 2)
}
