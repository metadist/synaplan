import { computed, ref, watch, type ComputedRef, type Ref } from 'vue'
import { ApiError } from '@/services/api/httpClient'
import { projectBoardApi, type BoardItem } from '@/services/api/projectBoardApi'
import { useProjectsStore } from '@/stores/projects'
import { browserTimezone } from '@/utils/zonedDay'

export type QuickAddKind = 'task' | 'date'
export type QuickAddProblem = 'dayMissing' | 'notRead' | 'projectFull' | 'failed'

/** One line to type in, and what became of what was typed last. */
export interface QuickAddLine {
  text: string
  adding: boolean
  problem: QuickAddProblem | null
  added: BoardItem[]
  asTyped: boolean
}

export interface ProjectQuickAdd {
  lines: ComputedRef<Record<QuickAddKind, QuickAddLine>>
  /** The items the line became; none when it could not be added. */
  submit: (kind: QuickAddKind) => Promise<BoardItem[]>
  /** What became of the last words is history: the next ones are typed, or the item changed. */
  forget: (kind: QuickAddKind) => void
}

const PROBLEMS: Record<string, QuickAddProblem> = {
  day_missing: 'dayMissing',
  not_read: 'notRead',
  project_full: 'projectFull',
}

function emptyLine(): QuickAddLine {
  return { text: '', adding: false, problem: null, added: [], asTyped: false }
}

/**
 * The "Add a task …" and "Add a date …" lines of a project. What is typed
 * survives a change of the tab and of the project, and stays in the line
 * when it could not be added.
 */
export function useProjectQuickAdd(
  projectId: Ref<string>,
  onAdded: (items: BoardItem[]) => void
): ProjectQuickAdd {
  const projects = useProjectsStore()
  const byProject = ref<Record<string, Record<QuickAddKind, QuickAddLine>>>({})
  watch(
    projectId,
    (project) => {
      byProject.value[project] ??= { task: emptyLine(), date: emptyLine() }
    },
    { immediate: true, flush: 'sync' }
  )
  const lines = computed(() => byProject.value[projectId.value])

  function forget(kind: QuickAddKind): void {
    Object.assign(lines.value[kind], { problem: null, added: [], asTyped: false })
  }

  async function submit(kind: QuickAddKind): Promise<BoardItem[]> {
    const project = projectId.value
    const line = lines.value[kind]
    const text = line.text.trim()
    if (text === '' || line.adding) return []
    forget(kind)
    line.adding = true
    try {
      const { items, asTyped } = await projectBoardApi.quick(project, kind, text, browserTimezone())
      Object.assign(line, { text: '', added: items, asTyped })
      if (project === projectId.value) onAdded(items)
      return items
    } catch (error) {
      if (!(await projects.stillThere(project))) return []
      line.problem = (error instanceof ApiError && PROBLEMS[error.code ?? '']) || 'failed'
      return []
    } finally {
      line.adding = false
    }
  }

  return { lines, submit, forget }
}
