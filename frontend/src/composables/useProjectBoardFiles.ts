import { computed, onScopeDispose, ref, watch, type ComputedRef, type Ref } from 'vue'
import type { ProjectFiles } from '@/composables/useProjectFiles'
import type { ProjectItems } from '@/composables/useProjectItems'
import { projectBoardApi, type BoardFiles } from '@/services/api/projectBoardApi'

/** While files are being read their number is asked for this often, */
const READING_MS = 5000
/** and while they only wait for something, this often. */
const WAITING_MS = 60000

export type ProjectBoardFiles = Ref<BoardFiles | null>

/**
 * The files the board of a project has yet to read. Asking for them, when
 * the project opens and when another file became ready, also has the server
 * queue the ones nobody queued: files from before the board was on. While
 * some are left the page asks again, so the line about them goes when they
 * are done, and a file that waited goes on soon after its obstacle is gone.
 * What the files say reaches the list of items on its own.
 */
export function useProjectBoardFiles(
  projectId: Ref<string>,
  list: Pick<ProjectFiles, 'files'>,
  board: Pick<ProjectItems, 'items'>
): ProjectBoardFiles {
  const state = ref<BoardFiles | null>(null)
  const ready: ComputedRef<number> = computed(
    () => list.files.value.filter((file) => file.state === 'ready').length
  )
  let asks = 0
  let timer: ReturnType<typeof setTimeout> | null = null

  function forget(): void {
    if (timer) clearTimeout(timer)
    timer = null
  }

  function again(): void {
    forget()
    const left = state.value
    // A page nobody looks at asks when it is seen again.
    if (!left || document.visibilityState === 'hidden') return
    if (left.reading > 0) timer = setTimeout(() => void ask(), READING_MS)
    else if (left.waiting > 0) timer = setTimeout(() => void ask(), WAITING_MS)
  }

  async function ask(): Promise<void> {
    forget()
    const mine = ++asks
    try {
      const answer = await projectBoardApi.readFiles(projectId.value)
      // A later question, or another project, came in between.
      if (mine === asks) state.value = answer
    } catch {
      // The line is an extra: what it said last stays until the next answer.
    }
    if (mine === asks) again()
  }

  function seen(): void {
    if (document.visibilityState === 'visible' && state.value) void ask()
  }

  watch(projectId, () => {
    state.value = null
    void ask()
  })
  watch(ready, (now, before) => {
    if (now > before) void ask()
  })
  watch(
    () => board.items.value.length,
    (now, before) => {
      // Somebody made room in a full project: its files go on right away.
      if (now < before && state.value?.waitsFor === 'full') void ask()
    }
  )
  document.addEventListener('visibilitychange', seen)
  onScopeDispose(() => {
    asks++
    forget()
    document.removeEventListener('visibilitychange', seen)
  })
  void ask()

  return state
}
