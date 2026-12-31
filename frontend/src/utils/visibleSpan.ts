import { usableSpan } from './usableSpan'

/**
 * The part of the window in which the element can be seen, left to right:
 * every ancestor that clips cuts it down. A chat beside a project page is far
 * narrower than the window.
 */
export function visibleSpan(element: HTMLElement): { left: number; right: number } {
  let { left, right } = usableSpan()
  for (let node = element.parentElement; node; node = node.parentElement) {
    const overflow = getComputedStyle(node).overflowX
    if (overflow === 'visible' || overflow === '') continue
    const rect = node.getBoundingClientRect()
    left = Math.max(left, rect.left)
    right = Math.min(right, rect.right)
  }
  return { left, right }
}
