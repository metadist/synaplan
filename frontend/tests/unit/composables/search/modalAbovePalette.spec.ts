import { afterEach, describe, expect, it } from 'vitest'
import { PALETTE_LAYER, modalAbovePalette } from '@/composables/search/modalAbovePalette'

/** A fixed overlay at `zIndex` with the given modal inside. */
const layer = (zIndex: number, modal: (panel: HTMLElement) => void, overlayClass = '') => {
  const overlay = document.createElement('div')
  overlay.className = overlayClass
  overlay.style.cssText = `position: fixed; z-index: ${zIndex}`
  const panel = document.createElement('div')
  modal(panel)
  overlay.appendChild(panel)
  document.body.appendChild(overlay)
  return overlay
}
const ariaModal = (panel: HTMLElement) => panel.setAttribute('aria-modal', 'true')

describe('modalAbovePalette', () => {
  afterEach(() => document.body.replaceChildren())

  it('is false with no modal and for the palette itself', () => {
    expect(modalAbovePalette()).toBe(false)
    layer(PALETTE_LAYER, ariaModal)
    expect(modalAbovePalette()).toBe(false)
  })

  it('sees a confirmation above the palette, marked aria-modal or as a modal overlay', () => {
    layer(10000, ariaModal)
    expect(modalAbovePalette()).toBe(true)
    document.body.replaceChildren()
    layer(10000, () => undefined, 'modal-overlay')
    expect(modalAbovePalette()).toBe(true)
  })

  it('ignores modals below the palette, toasts above it and a modal that fades out', () => {
    layer(80, ariaModal)
    layer(9999, () => undefined)
    layer(10000, ariaModal, 'modal-overlay dialog-fade-leave-active')
    expect(modalAbovePalette()).toBe(false)
  })
})
