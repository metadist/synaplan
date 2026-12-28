import { onBeforeUnmount, onMounted } from 'vue'
import { isNativeApp } from '@/services/api/nativeRuntime'
import { isEditableField } from '@/services/keyboardReveal'

/** Slack for rounding when heights are compared. */
const ROUNDING_PX = 1
/** Above this scale the user has zoomed the page (same band as useKeyboardOpen). */
const MAX_UNZOOMED_SCALE = 1.05
const FINGER_EVENTS = ['touchstart', 'touchend', 'touchcancel'] as const

/**
 * Keep the page unscrolled while the keyboard has shrunk it and `active` says so.
 *
 * A tap on a field makes Safari on an iPhone scroll the page to that field. The
 * page also shrinks to the space above the keyboard (`interactive-widget` in
 * index.html), and a centered dialog moves up with it. The scroll stays on top of
 * that: the dialog is cut off at the top, and an empty strip shows between the end
 * of the page and the keyboard. A finger can drag the shrunk page into the same
 * state.
 *
 * The shrunk page shows everything it has, so its scroll is taken back as it
 * happens. A finger on the screen keeps the page until it lifts: a page pulled
 * away under a finger fights the drag.
 *
 * The scroll stays while a part of the page is still hidden below, because there it
 * is what keeps the field in sight: under a keyboard that covers the page instead of
 * shrinking it (older iOS), and on a zoomed page. The native shell places the field
 * itself (services/keyboardScrollAssist.ts).
 */
export function useKeyboardScrollUndo(active: () => boolean): void {
  let pageWidth = 0
  let pageHeight = 0
  /** The page height before the keyboard took a part of it; 0 while it takes none. */
  let heightBeforeKeyboard = 0
  let fingerDown = false

  /**
   * A keyboard that shrinks the page shows as a page that gets shorter at the same
   * width while a field has the focus, and it is gone once that height is back.
   * After a turn of the device the heights no longer compare.
   */
  const keyboardShrankPage = (): boolean => {
    const { clientWidth, clientHeight } = document.documentElement
    const shorter = clientHeight < pageHeight - ROUNDING_PX
    if (clientWidth !== pageWidth) {
      heightBeforeKeyboard = 0
    } else if (!heightBeforeKeyboard && shorter && isEditableField(document.activeElement)) {
      heightBeforeKeyboard = pageHeight
    } else if (clientHeight > heightBeforeKeyboard - ROUNDING_PX) {
      heightBeforeKeyboard = 0
    }
    pageWidth = clientWidth
    pageHeight = clientHeight
    return heightBeforeKeyboard > 0
  }

  const undo = (): void => {
    const viewport = window.visualViewport
    if (!viewport) return
    if (!keyboardShrankPage() || fingerDown || !active() || window.scrollY === 0) return
    if (viewport.scale > MAX_UNZOOMED_SCALE) return
    if (window.scrollY + viewport.height < pageHeight - ROUNDING_PX) return
    window.scrollTo(0, 0)
  }

  const trackFinger = (event: TouchEvent): void => {
    fingerDown = event.touches.length > 0
    undo()
  }

  onMounted(() => {
    if (isNativeApp()) return
    keyboardShrankPage()
    window.visualViewport?.addEventListener('resize', undo)
    window.addEventListener('scroll', undo)
    for (const type of FINGER_EVENTS) window.addEventListener(type, trackFinger, { passive: true })
  })

  onBeforeUnmount(() => {
    window.visualViewport?.removeEventListener('resize', undo)
    window.removeEventListener('scroll', undo)
    for (const type of FINGER_EVENTS) window.removeEventListener(type, trackFinger)
  })
}
