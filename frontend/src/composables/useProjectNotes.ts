import { computed, ref, watch, type Ref } from 'vue'
import { ApiError } from '@/services/api/httpClient'
import { NOTE_TITLE_MAX, projectBoardApi, type BoardItem } from '@/services/api/projectBoardApi'
import { useProjectsStore } from '@/stores/projects'
import type { ProjectItems } from './useProjectItems'

export type NoteProblem = 'tooLong' | 'projectFull' | 'failed'

/** The line to add a note with, and what became of what was typed last. */
export interface NoteLine {
  text: string
  adding: boolean
  problem: NoteProblem | null
  added: string
}

/**
 * The notes of one project and the line to add one. A note is kept as it
 * was typed. What is typed survives a change of the project and stays in
 * the line when it could not be added.
 */
export function useProjectNotes(
  projectId: Ref<string>,
  board: Pick<ProjectItems, 'items' | 'add'>
) {
  const projects = useProjectsStore()
  const byProject = ref<Record<string, NoteLine>>({})
  watch(
    projectId,
    (project) => {
      byProject.value[project] ??= { text: '', adding: false, problem: null, added: '' }
    },
    { immediate: true, flush: 'sync' }
  )
  const line = computed(() => byProject.value[projectId.value])

  /** The newest first; a corrected note keeps its place. */
  const notes = computed(() =>
    board.items.value
      .filter((item) => item.kind === 'note' && item.state !== 'dropped')
      .sort((a, b) => Date.parse(b.createdAt) - Date.parse(a.createdAt))
  )
  const proposed = computed(() => notes.value.filter((note) => note.state === 'proposed'))
  const kept = computed(() => notes.value.filter((note) => note.state !== 'proposed'))

  /** What became of the last words is history: the next ones are typed, or a note changed. */
  function forget(): void {
    Object.assign(line.value, { problem: null, added: '' })
  }

  async function add(): Promise<BoardItem | null> {
    const project = projectId.value
    const at = line.value
    const text = at.text.trim()
    if (text === '' || at.adding) return null
    forget()
    // Counted as the server counts, by character: an emoji is one.
    if ([...text].length > NOTE_TITLE_MAX) {
      at.problem = 'tooLong'
      return null
    }
    at.adding = true
    try {
      const note = await projectBoardApi.addNote(project, text)
      Object.assign(at, { text: '', added: note.title })
      if (project === projectId.value) board.add([note])
      return note
    } catch (error) {
      if (!(await projects.stillThere(project))) return null
      const full = error instanceof ApiError && error.code === 'project_full'
      at.problem = full ? 'projectFull' : 'failed'
      return null
    } finally {
      at.adding = false
    }
  }

  return { line, proposed, kept, add, forget }
}
