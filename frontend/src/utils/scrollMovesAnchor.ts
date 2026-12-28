/**
 * Whether a scroll leaves an open menu in the wrong place. A capturing
 * listener on the window hears every scroll of the page, also that of a
 * neighbour such as the chat that follows its answer: only a container of
 * the element the menu is anchored to moves it. An anchor that left the page
 * holds no menu, and the menu's own entries may always scroll.
 */
export function scrollMovesAnchor(
  event: Event,
  anchor: Element | null,
  panel: Element | null
): boolean {
  const { target } = event
  if (!(target instanceof Node) || panel?.contains(target)) return false
  return !anchor?.isConnected || target.contains(anchor)
}
