import { watch, type Ref } from 'vue'
import type { ProjectItems } from '@/composables/useProjectItems'
import { projectsApi } from '@/services/api/projectsApi'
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
 * costs changed. A project that left the list meanwhile stays out, and a
 * read that fails keeps what is there: the next read of the list brings it.
 */
export function useProjectCostCurrency(projectId: Ref<string>, board: ProjectItems): void {
  const store = useProjectsStore()

  async function readAgain(): Promise<void> {
    try {
      const project = await projectsApi.get(projectId.value)
      if (!store.projectById(project.id)) return
      store.projects = store.projects.map((one) => (one.id === project.id ? project : one))
    } catch {
      // Nothing to say: the costs still read as before.
    }
  }

  watch(
    () => costsOf(board),
    () => void readAgain()
  )
}
