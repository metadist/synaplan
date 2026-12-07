import { nextTick, onBeforeUnmount, onMounted, watch, type Ref } from 'vue'
import { modalAbovePalette } from './modalAbovePalette'

/** Where focus may go while the palette is open: dialogs and the Undo toasts. */
const FOCUS_ALLOWED = '[role="dialog"], [data-testid="comp-notification-container"]'

/**
 * Modal focus for the palette: the field is focused on open, focus returns
 * to where it was on close, and a view that autofocuses after mounting (the
 * chat composer) cannot pull the keyboard behind the open palette. Focus
 * that falls to the page while the palette stays open comes back to the field.
 */
export function usePaletteFocus(
  isOpen: Ref<boolean>,
  input: Ref<HTMLInputElement | null>,
  onOpen: () => void
) {
  let previouslyFocused: HTMLElement | null = null
  let refocusTimer: ReturnType<typeof setTimeout> | null = null

  watch(isOpen, async (open) => {
    if (open) {
      previouslyFocused =
        document.activeElement instanceof HTMLElement ? document.activeElement : null
      onOpen()
      await nextTick()
      input.value?.focus()
      input.value?.select()
      return
    }
    const restore = previouslyFocused
    previouslyFocused = null
    await nextTick()
    restore?.focus()
  })

  const onFocusIn = (event: FocusEvent) => {
    if (!isOpen.value) return
    if (event.target instanceof Element && event.target.closest(FOCUS_ALLOWED)) return
    input.value?.focus()
  }

  // The focused element left the page: a confirmation that closed, an Undo
  // toast that went away. Focus lands on <body>, so it goes back to the
  // field. Chromium reports this with a focusout; where a browser does not,
  // usePaletteKeys still sends the palette keys to the field. A blur of an
  // element that is still there (a tap that closes the phone keyboard) stays.
  const onFocusOut = (event: FocusEvent) => {
    if (!isOpen.value || event.relatedTarget !== null) return
    const lost = event.target
    if (refocusTimer !== null) clearTimeout(refocusTimer)
    refocusTimer = setTimeout(() => {
      refocusTimer = null
      if (!isOpen.value || modalAbovePalette()) return
      if (lost instanceof Node && lost.isConnected) return
      const active = document.activeElement
      if (active !== null && active !== document.body) return
      input.value?.focus()
    }, 0)
  }

  onMounted(() => {
    document.addEventListener('focusin', onFocusIn)
    document.addEventListener('focusout', onFocusOut)
  })
  onBeforeUnmount(() => {
    document.removeEventListener('focusin', onFocusIn)
    document.removeEventListener('focusout', onFocusOut)
    if (refocusTimer !== null) clearTimeout(refocusTimer)
  })
}
