import { watch, type Ref } from 'vue'
import { useBoardNow } from '@/composables/useBoardNow'
import { projectBoardApi } from '@/services/api/projectBoardApi'

/**
 * Tells the server that the board of a project came on screen: once per
 * visit, and once more on a new day for a page that stays open. The server
 * adds one to the project's count of that day; it does not note who it was.
 *
 * A page in the background is not looked at, so it counts once it is seen.
 */
export function useProjectBoardOpened(
  projectId: Ref<string>,
  /** Whether a tab of the board is on screen, and not only on its way. */
  onScreen: Ref<boolean>
): void {
  const now = useBoardNow()
  let counted = ''

  watch(
    [projectId, onScreen, now],
    ([project, shown]) => {
      if (!shown || document.visibilityState === 'hidden') return
      const visit = `${project}|${now.value.toDateString()}`
      if (counted === visit) return
      counted = visit
      // A count that fails is lost; the page is not disturbed for it.
      projectBoardApi.opened(project).catch(() => undefined)
    },
    { immediate: true }
  )
}
