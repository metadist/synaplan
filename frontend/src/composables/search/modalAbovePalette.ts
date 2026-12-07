/** z-index of the palette overlay (`z-[9000]` in SmartSearchPalette.vue). */
export const PALETTE_LAYER = 9000

const MODAL = '.modal-overlay, [aria-modal="true"]'

/** The z-index the element's outermost layer has on the page. */
function pageLayer(element: Element): number {
  let layer = 0
  let node: Element | null = element
  while (node && node !== document.body) {
    const z = Number.parseInt(getComputedStyle(node).zIndex, 10)
    if (!Number.isNaN(z)) layer = z
    node = node.parentElement
  }
  return layer
}

/**
 * A modal sits on top of the palette, such as a pending confirmation. It
 * answers first: the palette does not open behind it and does not take the
 * keyboard back from it. A modal below the palette, like the file viewer,
 * does not count, and neither does one that is already fading out.
 */
export function modalAbovePalette(): boolean {
  return Array.from(document.querySelectorAll(MODAL)).some(
    (modal) => !modal.closest('[class*="-leave-active"]') && pageLayer(modal) > PALETTE_LAYER
  )
}
