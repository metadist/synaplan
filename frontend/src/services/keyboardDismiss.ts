/**
 * Dismiss the on-screen keyboard when the user *taps* outside the focused
 * field, on every page: iOS and Android keep a text control focused (keyboard
 * up) until it is explicitly blurred, so a tap on empty page area would
 * otherwise never close it. Sign-in, setup and dialogs outside MainLayout get
 * the same behavior as the chat.
 *
 * A TAP is not a SCROLL: blurring on `pointerdown` would kill the keyboard the
 * moment the user starts scrolling. The start position is recorded and the
 * blur happens on `pointerup` only when the pointer barely moved. A scroll or
 * drag moves past the tolerance and leaves the keyboard open; the keyboard
 * then only closes on a real tap or the native swipe-down gesture.
 *
 * A tap on a CONTROL closes the keyboard with its click, not before: the page
 * grows as soon as the keyboard closes, a centered dialog moves with it, and
 * Safari on an iPhone drops a click whose target has moved. The person would have
 * to tap twice. The blur still runs before the control's own click handler, so a
 * handler that puts the focus back into the field keeps the keyboard open. A tap
 * without a click (the control went away under the finger, a long press) closes
 * the keyboard a moment later.
 */
import { isEditableField } from '@/services/keyboardReveal'

export const KEYBOARD_TAP_MOVE_TOLERANCE_PX = 10
/** The click follows the lifted finger at once, or 300ms later where a double tap zooms. */
export const CLICK_WAIT_MS = 400

/** A press that starts on one of these keeps the keyboard; the control owns the tap. */
const FIELD_SELECTOR = 'input, textarea, select, [contenteditable=""], [contenteditable="true"]'

/** Controls that act on a click. A disabled one sends none. */
const CONTROL_SELECTOR =
  'button:not(:disabled), a[href], label, summary, [role="button"], [role="menuitem"], [role="option"], [role="tab"], [role="switch"]'

let installed = false
let tapStartX = 0
let tapStartY = 0
let tapCandidate = false
/** The field to leave with the click of the control that was just tapped. */
let leaveOnClick: HTMLElement | null = null
let clickWait: ReturnType<typeof setTimeout> | undefined

function forgetTap(): void {
  clearTimeout(clickWait)
  leaveOnClick = null
}

function leaveField(): void {
  const field = leaveOnClick
  forgetTap()
  if (field && field === document.activeElement) field.blur()
}

function startsOnField(target: EventTarget | null): boolean {
  return target instanceof Element && target.closest(FIELD_SELECTOR) !== null
}

/** A row or card with a click handler and no role shows itself by its pointer cursor. */
function endsOnControl(target: EventTarget | null): boolean {
  if (!(target instanceof Element)) return false
  if (target.closest(CONTROL_SELECTOR)) return true
  if (target.closest('button')) return false
  return window.getComputedStyle(target).cursor === 'pointer'
}

function onPointerDown(event: PointerEvent): void {
  tapCandidate = false
  forgetTap()
  if (!isEditableField(document.activeElement)) return
  if (startsOnField(event.target)) return
  tapStartX = event.clientX
  tapStartY = event.clientY
  tapCandidate = true
}

// A mouse press runs mousedown before pointerup. A control that prevents its
// default keeps focus in the field on purpose (a result row under a search
// field), so that press is no dismiss. A touch sends mousedown only after
// pointerup, so a tap still closes the keyboard.
function onMouseDown(event: MouseEvent): void {
  if (event.defaultPrevented) tapCandidate = false
}

function onPointerUp(event: PointerEvent): void {
  if (!tapCandidate) return
  tapCandidate = false
  if (
    Math.abs(event.clientX - tapStartX) > KEYBOARD_TAP_MOVE_TOLERANCE_PX ||
    Math.abs(event.clientY - tapStartY) > KEYBOARD_TAP_MOVE_TOLERANCE_PX
  ) {
    return
  }
  const active = document.activeElement
  if (!isEditableField(active)) return
  // Released over another field: let it take focus.
  if (startsOnField(event.target)) return
  if (endsOnControl(event.target)) {
    leaveOnClick = active
    clickWait = setTimeout(leaveField, CLICK_WAIT_MS)
    return
  }
  active.blur()
}

// A touch that turns into a scroll fires pointercancel, not pointerup, once
// the browser claims the gesture. Reset so no stray blur happens afterwards.
function onPointerCancel(): void {
  tapCandidate = false
}

/**
 * Wire the global tap-to-dismiss. Idempotent; called once from App.vue.
 * Returns the teardown (tests); the app keeps it for its lifetime.
 */
export function initKeyboardDismiss(): () => void {
  if (installed) return () => {}
  installed = true
  document.addEventListener('pointerdown', onPointerDown)
  document.addEventListener('mousedown', onMouseDown)
  document.addEventListener('pointerup', onPointerUp)
  document.addEventListener('pointercancel', onPointerCancel)
  // Capture: before the control's own handler, and also when that one stops the event.
  document.addEventListener('click', leaveField, true)
  return () => {
    document.removeEventListener('pointerdown', onPointerDown)
    document.removeEventListener('mousedown', onMouseDown)
    document.removeEventListener('pointerup', onPointerUp)
    document.removeEventListener('pointercancel', onPointerCancel)
    document.removeEventListener('click', leaveField, true)
    tapCandidate = false
    forgetTap()
    installed = false
  }
}
