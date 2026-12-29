import { nextTick, onBeforeUnmount, watch, type Ref } from 'vue'

const FOCUSABLE =
  'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), video[controls], audio[controls], [tabindex]:not([tabindex="-1"])'

export interface ModalFocusOptions {
  /** True while another modal sits on top of this one and owns the keyboard. */
  paused?: () => boolean
}

/**
 * Keeps Tab and Shift+Tab inside an open modal panel, calls `onEscape` on
 * Escape, and gives focus back to the control that opened the modal.
 *
 * A key that something else already handled (`defaultPrevented`: an open
 * menu, a dialog on top) is left alone, so Escape closes one layer at a time.
 */
export function useModalFocus(
  panel: Ref<HTMLElement | null>,
  open: Ref<boolean>,
  onEscape: () => void,
  options: ModalFocusOptions = {}
) {
  let opener: HTMLElement | null = null

  function focusable(): HTMLElement[] {
    return panel.value ? Array.from(panel.value.querySelectorAll<HTMLElement>(FOCUSABLE)) : []
  }

  function onKeydown(event: KeyboardEvent) {
    if (event.defaultPrevented || options.paused?.()) return
    if (event.key === 'Escape') {
      event.preventDefault()
      onEscape()
      return
    }
    if (event.key !== 'Tab') return
    const nodes = focusable()
    if (!nodes.length) {
      event.preventDefault()
      return
    }
    const first = nodes[0]
    const last = nodes[nodes.length - 1]
    const active = document.activeElement
    const outside = !panel.value?.contains(active)
    if (event.shiftKey && (active === first || outside)) {
      event.preventDefault()
      last.focus()
    } else if (!event.shiftKey && (active === last || outside)) {
      event.preventDefault()
      first.focus()
    }
  }

  function stop() {
    document.removeEventListener('keydown', onKeydown)
  }

  watch(
    open,
    (isOpen) => {
      if (isOpen) {
        opener = document.activeElement instanceof HTMLElement ? document.activeElement : null
        document.addEventListener('keydown', onKeydown)
        return
      }
      stop()
      const restore = opener
      opener = null
      void nextTick(() => {
        // The page behind has not moved for the reader, so it stays where it is.
        if (restore?.isConnected) restore.focus({ preventScroll: true })
      })
    },
    { immediate: true }
  )

  onBeforeUnmount(stop)
}
