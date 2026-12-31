import { ref, watch, type Ref } from 'vue'
import { useRoute } from 'vue-router'
import type { ProjectItems } from './useProjectItems'
import { asksForWorkspaceTab, openingWorkspaceTab, type WorkspaceTabId } from '@/utils/projectLinks'
import { overviewOf } from '@/utils/projectOverview'

/**
 * The tab a project page shows. It opens on the tab its link asks for, else
 * on the Overview when the project has a plan and on Files when it has
 * none; in one column, in the chat. A board that could not be read stays on
 * the Overview, which says so and offers to try again. Once a person chose a
 * tab, by a click, a drop or a link, the page leaves it alone.
 */
export function useProjectWorkspaceTab(
  projectId: Ref<string>,
  board: Pick<ProjectItems, 'items' | 'loading' | 'failed' | 'rest'>,
  wide: Ref<boolean>,
  /** Whether the project has a tab for its people. */
  people: Ref<boolean> = ref(false)
) {
  const route = useRoute()

  /**
   * Whether the board has something for the Overview. While its first read
   * is on the way the page counts on it, so a project with a plan does not
   * show its files first. A read that failed counts too: the files would
   * hide that the plan is missing. So does a list of which a part is missing.
   */
  function boardFilled(): boolean {
    if (board.loading.value || board.failed.value || board.rest.value !== null) return true
    return !overviewOf(board.items.value, new Date()).empty
  }

  function opening(twoPanes: boolean): WorkspaceTabId {
    return openingWorkspaceTab(route.query.tab, twoPanes, boardFilled(), people.value)
  }

  const tab = ref<WorkspaceTabId>(opening(true))
  const chosen = ref(asksForWorkspaceTab(route.query.tab, people.value))
  /** Whether the first read of this project's board is still on its way, in part or in full. */
  const reading = (): boolean => board.loading.value || board.rest.value === 'loading'
  /** Whether it has come in. */
  let settled = !reading()

  function pick(id: string): void {
    tab.value = id as WorkspaceTabId
    chosen.value = true
  }

  /** The page was measured: two panes have no chat tab, one column lands in the chat. */
  function fitted(first: boolean): void {
    if (wide.value && tab.value === 'chat') tab.value = opening(true)
    else if (first && !chosen.value) tab.value = opening(wide.value)
  }

  // Another project opens on its own tab.
  watch(projectId, () => {
    chosen.value = asksForWorkspaceTab(route.query.tab, people.value)
    settled = false
    tab.value = opening(wide.value)
  })

  // Sharing was switched off: there are no people to show any more.
  watch(people, (shown) => {
    if (!shown && tab.value === 'people') tab.value = opening(wide.value)
  })

  // The first read of the board is in: a project without a plan opens on its
  // files. Only that read moves the page: a later one, as after "Try again",
  // leaves the person where they are.
  watch(reading, (busy) => {
    if (busy || settled) return
    settled = true
    if (!chosen.value && tab.value === 'overview') tab.value = opening(wide.value)
  })

  return { tab, pick, reading, fitted }
}
