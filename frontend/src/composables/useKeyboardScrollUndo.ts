import { onBeforeUnmount, onMounted } from 'vue'
import { isNativeApp } from '@/services/api/nativeRuntime'
import { isEditableField } from '@/services/keyboardReveal'
import { centerInScroller } from '@/utils/centerInScroller'

/** Slack for rounding when heights are compared. */
const ROUNDING_PX = 1
/** Above this scale the user has zoomed the page (same band as useKeyboardOpen). */
const MAX_UNZOOMED_SCALE = 1.05
/** So much of a field has to show; a tall text field may reach below the keyboard. */
const FIELD_IN_SIGHT_PX = 48
const FINGER_EVENTS = ['touchstart', 'touchend', 'touchcancel'] as const

/** Every box around `field` that scrolls up and down, the closest first. */
function scrollersOf(field: HTMLElement): HTMLElement[] {
  const scrollers: HTMLElement[] = []
  for (let box = field.parentElement; box && box !== document.body; box = box.parentElement) {
    if (
      box.scrollHeight > box.clientHeight &&
      /auto|scroll/.test(window.getComputedStyle(box).overflowY)
    ) {
      scrollers.push(box)
    }
  }
  return scrollers
}

/** Whether enough of `field` shows in `scroller`, on a page of `pageHeight`. */
function isInSight(field: HTMLElement, scroller: HTMLElement, pageHeight: number): boolean {
  const inner = field.getBoundingClientRect()
  const outer = scroller.getBoundingClientRect()
  const bottom = Math.min(outer.bottom, pageHeight)
  const inSight = Math.min(inner.bottom, bottom) - Math.max(inner.top, outer.top)
  return inSight >= Math.min(inner.height, FIELD_IN_SIGHT_PX)
}

/**
 * Bring the focused field into the part of the page that is left above the keyboard.
 * `heightBefore` is the page height until now if the keyboard was already open: a field
 * that did not show in it was scrolled away by the person and stays there.
 */
function revealField(heightBefore = Infinity): void {
  const field = document.activeElement
  if (!isEditableField(field)) return
  const scrollers = scrollersOf(field)
  const { top, bottom } = field.getBoundingClientRect()
  const above = scrollers.some((box) => bottom <= box.getBoundingClientRect().top)
  if (heightBefore < Infinity && (above || top >= heightBefore)) return
  for (const scroller of scrollers) {
    if (!isInSight(field, scroller, document.documentElement.clientHeight)) {
      centerInScroller(scroller, field)
    }
  }
}

/**
 * Keep the page unscrolled while the keyboard has shrunk it, and the focused field in
 * sight. Called once from App.vue, for every page and dialog.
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
 * A field in the lower half of a page ends up behind the keyboard, because the page
 * shrinks from below. The scrollers around it bring it back when the keyboard opens or
 * grows; once the person has scrolled it away, it stays away.
 *
 * The scroll stays while a part of the page is still hidden below, because there it
 * is what keeps the field in sight: under a keyboard that covers the page instead of
 * shrinking it (older iOS), and on a zoomed page. The native shell places the field
 * itself (services/keyboardScrollAssist.ts).
 */
export function useKeyboardScrollUndo(): void {
  let pageWidth = 0
  let pageHeight = 0
  /** The page height before the keyboard took a part of it; 0 while it takes none. */
  let heightBeforeKeyboard = 0
  /** As of the last `resize`: a scroll or a finger can see the new height first. */
  let resizedHeight = 0
  let wasShrunk = false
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
    if (!keyboardShrankPage() || fingerDown || window.scrollY === 0) return
    if (viewport.scale > MAX_UNZOOMED_SCALE) return
    if (window.scrollY + viewport.height < pageHeight - ROUNDING_PX) return
    window.scrollTo(0, 0)
  }

  const onResize = (): void => {
    const heightBefore = resizedHeight
    const wasOpen = wasShrunk
    undo()
    resizedHeight = pageHeight
    wasShrunk = heightBeforeKeyboard > 0
    const scale = window.visualViewport?.scale ?? 1
    if (!wasShrunk || pageHeight >= heightBefore || scale > MAX_UNZOOMED_SCALE) return
    revealField(wasOpen ? heightBefore : undefined)
  }

  const trackFinger = (event: TouchEvent): void => {
    fingerDown = event.touches.length > 0
    undo()
  }

  onMounted(() => {
    if (isNativeApp()) return
    keyboardShrankPage()
    resizedHeight = pageHeight
    window.visualViewport?.addEventListener('resize', onResize)
    window.addEventListener('scroll', undo)
    for (const type of FINGER_EVENTS) window.addEventListener(type, trackFinger, { passive: true })
  })

  onBeforeUnmount(() => {
    window.visualViewport?.removeEventListener('resize', onResize)
    window.removeEventListener('scroll', undo)
    for (const type of FINGER_EVENTS) window.removeEventListener(type, trackFinger)
  })
}
