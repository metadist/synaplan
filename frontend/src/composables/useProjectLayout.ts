import { computed, ref } from 'vue'
import { useAuthStore } from '@/stores/auth'

/** Which side of the project page is hidden. */
export type HiddenPane = 'none' | 'chat' | 'tabs'

export const CHAT_WIDTH_MIN = 25
export const CHAT_WIDTH_MAX = 70
export const CHAT_WIDTH_DEFAULT = 40
/** One press of an arrow key on the divider. */
export const CHAT_WIDTH_STEP = 2

const KEY = 'synaplan.projectLayout'
const HIDDEN: readonly HiddenPane[] = ['none', 'chat', 'tabs']

interface StoredLayout {
  chatWidth: number
  hidden: HiddenPane
}

function clamp(percent: number): number {
  if (!Number.isFinite(percent)) return CHAT_WIDTH_DEFAULT
  return Math.min(CHAT_WIDTH_MAX, Math.max(CHAT_WIDTH_MIN, Math.round(percent)))
}

function read(key: string): StoredLayout {
  const fallback: StoredLayout = { chatWidth: CHAT_WIDTH_DEFAULT, hidden: 'none' }
  try {
    const parsed: unknown = JSON.parse(localStorage.getItem(key) ?? 'null')
    if (typeof parsed !== 'object' || parsed === null) return fallback
    const { chatWidth, hidden } = parsed as Record<string, unknown>
    return {
      chatWidth: typeof chatWidth === 'number' ? clamp(chatWidth) : CHAT_WIDTH_DEFAULT,
      hidden: HIDDEN.find((value) => value === hidden) ?? 'none',
    }
  } catch {
    return fallback
  }
}

/**
 * How a person laid out the project page: the chat's share of the width and
 * the side they hid. Kept in this browser, per account, for every project.
 */
export function useProjectLayout() {
  const auth = useAuthStore()
  const key = `${KEY}.${auth.user?.id ?? 'anon'}`
  const stored = read(key)
  const chatWidth = ref(stored.chatWidth)
  const hidden = ref<HiddenPane>(stored.hidden)

  function save(): void {
    try {
      localStorage.setItem(
        key,
        JSON.stringify({ chatWidth: chatWidth.value, hidden: hidden.value })
      )
    } catch {
      // A full or blocked storage: the layout holds until the page is left.
    }
  }

  /** The divider was dragged to this share of the page's width. */
  function setChatWidth(percent: number): void {
    chatWidth.value = clamp(percent)
    save()
  }

  /** Hide a side, or bring it back when it is the hidden one. */
  function toggle(pane: 'chat' | 'tabs'): void {
    hidden.value = hidden.value === pane ? 'none' : pane
    save()
  }

  return {
    chatWidth: computed(() => chatWidth.value),
    hidden: computed(() => hidden.value),
    setChatWidth,
    toggle,
  }
}
