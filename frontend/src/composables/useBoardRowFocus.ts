import { nextTick, type Ref } from 'vue'
import type { BoardItem } from '@/services/api/projectBoardApi'

const ROW_ID = 'item-project-board-'
const ROWS = `[data-testid^="${ROW_ID}"]`
const REMOVE = 'btn-project-item-remove'

function rowOf(root: HTMLElement, id: string): HTMLElement | null {
  return root.querySelector<HTMLElement>(`[data-testid="${ROW_ID}${id}"]`)
}

/** The ids of the rows on the page, top to bottom. */
function rowIds(root: HTMLElement | null): string[] {
  return [...(root?.querySelectorAll<HTMLElement>(ROWS) ?? [])].map((row) =>
    (row.dataset.testid ?? '').slice(ROW_ID.length)
  )
}

/** The row that stood below the one that left, else the one above it. */
function neighbourOf(root: HTMLElement, before: string[], id: string): HTMLElement | null {
  const at = before.indexOf(id)
  if (at < 0) return null
  const order = [...before.slice(at + 1), ...before.slice(0, at).reverse()]
  for (const other of order) {
    const row = rowOf(root, other)
    if (row) return row
  }
  return null
}

/**
 * Keeps the keyboard where it was through a change of a board item. A
 * changed item moves to another group, or leaves the list, and takes the
 * focus with it: it goes back to the same control of the item. When the
 * item is gone it goes to that control of the row below, else of the row
 * above, and to `fallback` when no row is left, unless the person moved on
 * meanwhile. A row that lost the control, as an accepted proposal does, gives
 * its first control that is not the cross, else `fallback`. `listOf` names the list a row belongs to where a page has
 * several: the focus stays in it, so a key pressed once more never acts on
 * an item of another list.
 */
export function useBoardRowFocus(
  root: Ref<HTMLElement | null>,
  fallback: (root: HTMLElement) => HTMLElement | null,
  listOf: (row: HTMLElement) => HTMLElement | null = () => null
) {
  return async function keepingFocus(item: BoardItem, change: () => Promise<void>): Promise<void> {
    const control = document.activeElement?.getAttribute('data-testid')
    const standing = root.value ? rowOf(root.value, item.id) : null
    const before = rowIds((standing && listOf(standing)) ?? root.value)
    await change()
    await nextTick()
    const el = root.value
    const at = document.activeElement
    if (!el || (at && at !== document.body && !el.contains(at))) return
    if (at instanceof HTMLElement && el.contains(at) && at !== el && !at.matches(':disabled'))
      return
    const row = rowOf(el, item.id) ?? neighbourOf(el, before, item.id)
    const same = control ? row?.querySelector<HTMLElement>(`[data-testid="${control}"]`) : null
    // Never the cross: a key pressed once more would remove the item.
    const other = row?.querySelector<HTMLElement>(`input, button:not([data-testid="${REMOVE}"])`)
    const next = same ?? other ?? fallback(el)
    next?.focus()
  }
}
