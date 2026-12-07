import { onBeforeUnmount, onMounted, type Ref } from 'vue'
import type { SearchResult, SettingControl } from './types'

/** Keys the palette still answers when focus has fallen to the page. */
const PALETTE_KEYS: ReadonlySet<string> = new Set([
  'ArrowDown',
  'ArrowUp',
  'Home',
  'End',
  'Enter',
  'Escape',
  'Tab',
])

/**
 * Keyboard model of the palette: arrows, Home/End, Enter (Ctrl/Cmd for a
 * new tab, Shift to switch the active setting), Tab for the action pane and
 * then the inline setting control, Esc, plus the global Ctrl/Cmd+K shortcut.
 */
export function usePaletteKeys(state: {
  query: Ref<string>
  results: Ref<SearchResult[]>
  activeIndex: Ref<number>
  activeSetting: Ref<SettingControl | null>
  select: (result: SearchResult, newTab: boolean) => void
  switchSetting: (control: SettingControl) => void
  close: () => void
  toggle: () => void
  isOpen: () => boolean
  canOpen: () => boolean
  /** A modal sits on top of the palette and keeps the keyboard. */
  modalAbove: () => boolean
  /** Moves focus to the search field. */
  focusField: () => void
  /** Moves focus to the active row's setting control; false when there is none. */
  focusSetting: () => boolean
  /** The Tab action pane; it gets the keys first while it is open. */
  actions: {
    isOpen: Ref<boolean>
    open: () => boolean
    handle: (event: KeyboardEvent) => boolean
  }
}) {
  const move = (delta: number) => {
    const total = state.results.value.length
    if (total === 0) return
    state.activeIndex.value = (state.activeIndex.value + delta + total) % total
  }

  const jump = (event: KeyboardEvent, index: number) => {
    if (state.results.value.length === 0 || state.query.value !== '') return
    event.preventDefault()
    state.activeIndex.value = index
  }

  const onKeydown = (event: KeyboardEvent) => {
    // Enter and Esc belong to the field. A confirmation opened by this key
    // listens for Enter on document and would confirm itself unseen; a modal
    // under the palette listens for Esc and would close with it.
    if (event.key === 'Enter' || event.key === 'Escape') event.stopPropagation()
    // An IME picks or cancels its candidate with these keys (Safari: 229).
    if (event.isComposing || event.keyCode === 229) return
    const paneWasOpen = state.actions.isOpen.value
    if (state.actions.handle(event)) {
      event.stopPropagation()
      return
    }
    switch (event.key) {
      case 'ArrowDown':
        event.preventDefault()
        move(1)
        break
      case 'ArrowUp':
        event.preventDefault()
        move(-1)
        break
      case 'Home':
        jump(event, 0)
        break
      case 'End':
        jump(event, state.results.value.length - 1)
        break
      case 'Enter': {
        event.preventDefault()
        if (event.shiftKey) {
          if (state.activeSetting.value) state.switchSetting(state.activeSetting.value)
          break
        }
        const result = state.results.value[state.activeIndex.value]
        if (result) state.select(result, event.ctrlKey || event.metaKey)
        break
      }
      case 'Escape':
        event.preventDefault()
        state.close()
        break
      case 'Tab':
        event.preventDefault()
        if (event.shiftKey || !state.results.value[state.activeIndex.value]) break
        if (paneWasOpen || !state.actions.open()) state.focusSetting()
        break
    }
  }

  useWindowKeys(state, onKeydown)

  return { onKeydown }
}

/**
 * Keys on window, in the capture phase, so inputs that stop propagation
 * (composer palettes, editors) cannot swallow them: the global Ctrl/Cmd+K
 * shortcut, and the palette's own keys once focus has fallen to the page.
 */
function useWindowKeys(
  state: {
    toggle: () => void
    isOpen: () => boolean
    canOpen: () => boolean
    modalAbove: () => boolean
    focusField: () => void
  },
  onKeydown: (event: KeyboardEvent) => void
) {
  const shortcut = (event: KeyboardEvent) => {
    if (!state.isOpen() && !state.canOpen()) return
    event.preventDefault()
    // A pending confirmation sits above the palette, which must stay below
    // it for its own confirmations. Opening now would put the palette, and
    // the keyboard with it, behind the dialog.
    if (state.modalAbove()) return
    state.toggle()
  }

  // A click on the preview, or a confirmation that closed in a browser that
  // does not report the lost focus, leaves focus on <body>. The palette is
  // still open and modal, so its keys go to the field, not to the page.
  const strayKey = (event: KeyboardEvent) => {
    if (!state.isOpen() || !PALETTE_KEYS.has(event.key) || state.modalAbove()) return
    const active = document.activeElement
    if (active !== null && active !== document.body) return
    state.focusField()
    onKeydown(event)
    event.stopPropagation()
  }

  const onWindowKeydown = (event: KeyboardEvent) => {
    // Autofill, password managers and IMEs dispatch keydown events with no key.
    // A throw here is a window error and replaces the whole signed-in app.
    if (typeof event.key !== 'string') return
    const isShortcut =
      event.key.toLowerCase() === 'k' &&
      (event.metaKey || event.ctrlKey) &&
      !event.altKey &&
      !event.shiftKey
    if (isShortcut) shortcut(event)
    else strayKey(event)
  }

  onMounted(() => window.addEventListener('keydown', onWindowKeydown, { capture: true }))
  onBeforeUnmount(() => window.removeEventListener('keydown', onWindowKeydown, { capture: true }))
}
