import { nextTick, type Ref } from 'vue'
import type { BoardItem } from '@/services/api/projectBoardApi'

/**
 * Keeps the keyboard where it was through a change of a board item. A
 * changed item moves to another group, or leaves the list, and takes the
 * focus with it: it goes back to the same control of the item, or to
 * `fallback` when the item is gone, unless the person moved on meanwhile.
 */
export function useBoardRowFocus(
  root: Ref<HTMLElement | null>,
  fallback: (root: HTMLElement) => HTMLElement | null
) {
  return async function keepingFocus(item: BoardItem, change: () => Promise<void>): Promise<void> {
    const control = document.activeElement?.getAttribute('data-testid')
    await change()
    await nextTick()
    const el = root.value
    const at = document.activeElement
    if (!el || (at && at !== document.body && !el.contains(at))) return
    if (at instanceof HTMLElement && el.contains(at) && at !== el && !at.matches(':disabled'))
      return
    const row = el.querySelector<HTMLElement>(`[data-testid="item-project-board-${item.id}"]`)
    const same = control ? row?.querySelector<HTMLElement>(`[data-testid="${control}"]`) : null
    const next = same ?? row?.querySelector<HTMLElement>('input, button') ?? fallback(el)
    next?.focus()
  }
}
