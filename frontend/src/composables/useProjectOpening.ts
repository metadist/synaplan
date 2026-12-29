import { nextTick, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { provideBoardSpot } from '@/composables/useBoardSpot'
import { useNotification } from '@/composables/useNotification'
import type { ProjectItems } from '@/composables/useProjectItems'
import { highlightMessageElement } from '@/composables/useScrollToMessage'
import type { BoardItem } from '@/services/api/projectBoardApi'
import type { WorkspaceTabId } from '@/utils/projectLinks'

/** The tab that shows an item: what waits for a first yes stands on the Overview. */
function tabOf(item: BoardItem): WorkspaceTabId {
  if (item.kind === 'note') return 'ai'
  if (item.state === 'proposed') return 'overview'
  if (item.kind === 'task') return 'tasks'
  return item.kind === 'date' ? 'calendar' : 'overview'
}

/** Goes to a tab of the project page, to a line on it or to one item; the keyboard goes along. */
export function useProjectOpening(
  root: Ref<HTMLElement | null>,
  board: ProjectItems,
  pick: (tab: WorkspaceTabId) => void
) {
  const { t } = useI18n()
  const notify = useNotification()
  const spot = provideBoardSpot()

  function first(target: string): HTMLElement | undefined {
    const found = [...(root.value?.querySelectorAll<HTMLElement>(target) ?? [])]
    return found.find((el) => el.offsetParent !== null) ?? found[0]
  }

  function row(itemId: string): string {
    return `[data-testid="item-project-board-${itemId}"]`
  }

  /** Has the lists of the page show an item they may hide. */
  async function reveal(item: BoardItem): Promise<void> {
    spot.value = item
    // One tick mounts the tab, one shows what it had hidden.
    await nextTick()
    await nextTick()
    spot.value = null
  }

  /** From the Overview to a tab: to the tab itself, to its line to add something, or to one item. */
  async function openFrom(
    id: 'tasks' | 'calendar',
    focus: 'tab' | 'line' | 'item',
    itemId?: string
  ): Promise<void> {
    pick(id)
    const asked = focus === 'item' && board.items.value.find((item) => item.id === itemId)
    await (asked ? reveal(asked) : nextTick())
    // An item that is not in the tab's list leaves the keyboard on the tab.
    const inRow =
      focus === 'item' && itemId ? first(`${row(itemId)} input, ${row(itemId)} button`) : undefined
    inRow?.scrollIntoView?.({ block: 'nearest' })
    const target =
      focus === 'line' ? '[data-testid="input-project-quick"]' : `[data-testid="tab-project-${id}"]`
    ;(inRow ?? first(target))?.focus()
  }

  /** One item, wherever it is listed: filters and short lists give way to it. */
  async function openItem(itemId: string): Promise<void> {
    const find = () =>
      board.items.value.find((item) => item.id === itemId && item.state !== 'dropped')
    // It may be in the part of a long list that is still on its way.
    if (!find()) await board.arrived()
    // The list on hand may be older than the search.
    if (!find()) await board.load()
    const item = find()
    if (!item) {
      notify.info(t('projects.search.gone'))
      return
    }
    pick(tabOf(item))
    await reveal(item)
    const line = first(row(itemId))
    if (!line) return
    line.scrollIntoView?.({ block: 'center' })
    // The line itself: its first control may be the one that removes it.
    line.tabIndex = -1
    line.focus({ preventScroll: true })
    highlightMessageElement(line)
  }

  return { openFrom, openItem }
}
