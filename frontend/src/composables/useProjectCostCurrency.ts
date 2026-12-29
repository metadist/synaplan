import { watch, type Ref } from 'vue'
import type { ProjectItems } from '@/composables/useProjectItems'
import type { BoardItem } from '@/services/api/projectBoardApi'
import { projectsApi } from '@/services/api/projectsApi'
import { useProjectBoardStore } from '@/stores/projectBoard'
import { useProjectsStore } from '@/stores/projects'

/** What a list's costs say: which ones, how much and in which currency. */
function costsOf(items: BoardItem[]): string {
  return items
    .filter((item) => item.kind === 'cost')
    .map((item) => `${item.id}:${item.amount ?? ''}:${item.currency ?? ''}`)
    .join('|')
}

/**
 * Keeps the currency of a project's costs as the server has it. The first
 * cost that names a currency gives the project its currency, and undoing
 * that cost takes it back: the server changes the project then, and the
 * board only brings the items. So the project is read again when the list
 * is replaced and its costs read differently, and also when an answer, a
 * file or an undo wrote on the board since the list was last read and it
 * holds a cost: a cost that says "500 USD" where it said "500" looks the
 * same in a project whose costs read in USD already. A project that left
 * the list meanwhile stays out, and a read that fails keeps what is there:
 * the next read of the list brings it. Two reads can be under way at once,
 * and the person can pick a currency while one is: only the read that
 * began last counts, and not when the currency changed here meanwhile.
 */
export function useProjectCostCurrency(projectId: Ref<string>, board: ProjectItems): void {
  const store = useProjectsStore()
  const written = useProjectBoardStore()
  let seen = written.revision

  let reads = 0

  async function readAgain(): Promise<void> {
    const mine = ++reads
    const had = store.projectById(projectId.value)?.currency
    try {
      const project = await projectsApi.get(projectId.value)
      const held = store.projectById(project.id)
      if (!held || mine !== reads || held.currency !== had) return
      store.projects = store.projects.map((one) => (one.id === project.id ? project : one))
    } catch {
      // Nothing to say: the costs still read as before.
    }
  }

  watch(
    () => board.items.value,
    (now, before) => {
      const wroteSince = seen !== written.revision
      seen = written.revision
      const costs = costsOf(now)
      if (costs !== costsOf(before) || (wroteSince && costs !== '')) void readAgain()
    }
  )
}
