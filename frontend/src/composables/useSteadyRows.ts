import { computed, ref, type Ref } from 'vue'
import type { ProjectSourceItem } from '@/services/api/projectsApi'

/**
 * Keeps the rows of a list where they are while the person is on it.
 *
 * Files find their group in the background, and every answer of the server
 * would move rows between the groups: a click meant for one file lands on
 * the file that slid under the pointer. So while the pointer rests on the
 * list, the keyboard focus is in it, or the menu of a row is open (it covers
 * the page and takes both away), each file stays in the group and at the
 * place it had. What a row says (read, name, summary) stays current. A
 * file that arrives meanwhile is shown at the end, outside the groups. When
 * the person leaves the list, the rows go where they belong.
 */
export function useSteadyRows(files: Ref<ProjectSourceItem[]>) {
  /** Each file's group as it was shown when the person came; the order is the shown order. */
  const placed = ref<Map<number, string | null> | null>(null)
  let pointerInside = false
  let focusInside = false
  let rowMenuOpen = false

  function snapshot(): Map<number, string | null> {
    return new Map(files.value.map((file) => [file.id, file.group ?? null]))
  }

  function sync(): void {
    if (!pointerInside && !focusInside && !rowMenuOpen) placed.value = null
    else if (placed.value === null) placed.value = snapshot()
  }

  function onPointerEnter(): void {
    pointerInside = true
    sync()
  }

  function onPointerLeave(): void {
    pointerInside = false
    sync()
  }

  function onFocusIn(): void {
    focusInside = true
    sync()
  }

  function onFocusOut(event: FocusEvent): void {
    const list = event.currentTarget
    const next = event.relatedTarget
    if (list instanceof Node && next instanceof Node && list.contains(next)) return
    focusInside = false
    sync()
  }

  function onRowMenu(open: boolean): void {
    rowMenuOpen = open
    sync()
  }

  /** The person changed the list themself (a move, a new group name): show it now. */
  function settle(): void {
    if (placed.value !== null) placed.value = snapshot()
  }

  const rows = computed<ProjectSourceItem[]>(() => {
    const held = placed.value
    if (held === null) return files.value
    const byId = new Map(files.value.map((file) => [file.id, file]))
    const kept: ProjectSourceItem[] = []
    for (const [id, group] of held) {
      const file = byId.get(id)
      if (!file) continue
      kept.push((file.group ?? null) === group ? file : { ...file, group })
    }
    const arrived = files.value
      .filter((file) => !held.has(file.id))
      .map((file) => (file.group ? { ...file, group: null } : file))
    return [...kept, ...arrived]
  })

  return { rows, onPointerEnter, onPointerLeave, onFocusIn, onFocusOut, onRowMenu, settle }
}
