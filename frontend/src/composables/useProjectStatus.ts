import { onScopeDispose, ref, watch, type Ref } from 'vue'
import type { ProjectItems } from '@/composables/useProjectItems'
import { projectBoardApi } from '@/services/api/projectBoardApi'
import { useProjectStatusStore } from '@/stores/projectStatus'

/**
 * The server writes the status half a minute after the last change and
 * says so on the user channel. A page that missed that event asks once
 * more after this time.
 */
const ASK_AGAIN_MS = 45000

export interface ProjectStatus {
  /** The status as stored, with its markers; null when there is none. */
  text: Ref<string | null>
  at: Ref<Date | null>
}

/**
 * The written status of one project's board: read when the project opens,
 * when the server says it wrote a new one, and once more a while after the
 * list of items changed. A new status follows a change, which another tab
 * or another member may have made: the list is read again with it, so the
 * status never names an item the page does not show.
 */
export function useProjectStatus(
  projectId: Ref<string>,
  list: Pick<ProjectItems, 'items' | 'loading' | 'load'>
): ProjectStatus {
  const signal = useProjectStatusStore()
  const text = ref<string | null>(null)
  const at = ref<Date | null>(null)
  let reads = 0
  let timer: ReturnType<typeof setTimeout> | null = null
  let rereading = false

  function forget(): void {
    if (timer) clearTimeout(timer)
    timer = null
  }

  async function load(): Promise<void> {
    const read = ++reads
    try {
      const status = await projectBoardApi.board(projectId.value)
      // A later read, or another project, answered first.
      if (read !== reads) return
      text.value = status.statusText
      at.value = status.statusAt ? new Date(status.statusAt) : null
    } catch {
      // The status is an extra: the Overview stands without it.
    }
  }

  watch(projectId, () => {
    forget()
    text.value = null
    at.value = null
    void load()
  })
  watch(
    () => signal.written[projectId.value],
    async () => {
      forget()
      void load()
      rereading = true
      try {
        await list.load()
      } finally {
        rereading = false
      }
    }
  )
  watch(
    list.items,
    () => {
      // The list a project opens with is no change of it.
      // Nor is the list read again for a status that is already written.
      if (list.loading.value || rereading) return
      forget()
      timer = setTimeout(() => void load(), ASK_AGAIN_MS)
    },
    // At the moment the list is set: it still says whether it is the first read.
    { flush: 'sync' }
  )
  onScopeDispose(forget)
  void load()

  return { text, at }
}
