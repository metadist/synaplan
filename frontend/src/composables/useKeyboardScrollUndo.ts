import { onBeforeUnmount, onMounted } from 'vue'
import { isNativeApp } from '@/services/api/nativeRuntime'

/** Slack for rounding when heights are compared. */
const ROUNDING_PX = 1
/** Above this scale the user has zoomed the page (same band as useKeyboardOpen). */
const MAX_UNZOOMED_SCALE = 1.05

/**
 * Take back the scroll that Safari on an iPhone leaves behind the keyboard.
 *
 * A tap on a field scrolls the page to that field. The page also shrinks to the
 * space above the keyboard (`interactive-widget` in index.html), and a centered
 * dialog moves up with it. The scroll stays on top of that: the dialog is cut off
 * at the top, and an empty strip shows between the end of the page and the keyboard.
 *
 * The scroll comes with the shrinking or shortly after it, so it is undone once per
 * change of the page height. Later scrolls are the user's own: Safari lets a finger
 * move the page while the keyboard is open.
 *
 * The scroll stays while a part of the page is still hidden below, because there it
 * is what keeps the field in sight: under a keyboard that covers the page instead of
 * shrinking it (older iOS), and on a zoomed page. The native shell places the field
 * itself (services/keyboardScrollAssist.ts).
 */
export function useKeyboardScrollUndo(active: () => boolean): void {
  let pageHeight = 0
  let pending = false

  const undo = (): void => {
    const viewport = window.visualViewport
    if (!viewport) return
    const { clientHeight } = document.documentElement
    if (clientHeight !== pageHeight) pending = true
    pageHeight = clientHeight

    if (!pending || !active() || window.scrollY === 0 || isNativeApp()) return
    if (viewport.scale > MAX_UNZOOMED_SCALE) return
    if (window.scrollY + viewport.height < clientHeight - ROUNDING_PX) return
    pending = false
    window.scrollTo(0, 0)
  }

  onMounted(() => {
    pageHeight = document.documentElement.clientHeight
    window.visualViewport?.addEventListener('resize', undo)
  })
  onBeforeUnmount(() => window.visualViewport?.removeEventListener('resize', undo))
}
