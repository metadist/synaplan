import { watch, type Ref } from 'vue'
import type { ProjectItems } from '@/composables/useProjectItems'
import { useProjectsStore } from '@/stores/projects'

/** What the costs of a board say: which ones, how much and in which currency. */
function costsOf(board: ProjectItems): string {
  return board.items.value
    .filter((item) => item.kind === 'cost')
    .map((item) => `${item.id}:${item.amount ?? ''}:${item.currency ?? ''}`)
    .join('|')
}

/**
 * Keeps the currency of a project's costs as the server has it. The first
 * cost that names a currency gives the project its currency, and undoing
 * that cost takes it back: the server changes the project then, and the
 * board only brings the items. So the project is read again whenever its
 * costs changed.
 */
export function useProjectCostCurrency(projectId: Ref<string>, board: ProjectItems): void {
  const projects = useProjectsStore()
  watch(
    () => costsOf(board),
    () => void projects.refresh(projectId.value)
  )
}
