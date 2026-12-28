/**
 * Whether the button a menu hangs on has left the place where the menu was
 * put. A capturing listener on the window hears every scroll of the page,
 * also that of a neighbour such as the chat that follows its answer, so a
 * scroll alone says nothing about the menu. A button that is gone has moved.
 */
export function anchorMoved(anchor: Element | null, placedAt: DOMRect): boolean {
  if (!anchor?.isConnected) return true
  const now = anchor.getBoundingClientRect()
  return Math.abs(now.top - placedAt.top) > 1 || Math.abs(now.left - placedAt.left) > 1
}
