import { onScopeDispose, ref, watch, type Ref } from 'vue'
import { useBoardNow } from '@/composables/useBoardNow'
import type { ProjectItems } from '@/composables/useProjectItems'
import { projectBoardApi } from '@/services/api/projectBoardApi'
import { useProjectStatusStore } from '@/stores/projectStatus'
import { statusLanguage } from '@/utils/projectStatusText'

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

/** The day on the person's screen, as the status line counts its days. */
function dayOnScreen(date: Date): string {
  return `${date.getFullYear()}-${date.getMonth()}-${date.getDate()}`
}

/**
 * Asks the server for a new status when the one that was read is of an
 * earlier day, missing, or in another language than the page.
 */
function useRenewal(
  projectId: Ref<string>,
  { text, at }: ProjectStatus,
  now: Ref<Date>,
  language: Ref<string>,
  askLater: () => void
): () => Promise<void> {
  /** The project, day and language a new status was last asked for. */
  let asked = ''

  return async () => {
    const written = text.value === null ? null : statusLanguage(text.value)
    const foreign = written !== null && written !== language.value
    const today = dayOnScreen(now.value)
    if (!foreign && at.value && dayOnScreen(at.value) === today) return
    const asking = `${projectId.value}|${today}|${language.value}`
    if (asked === asking) return
    asked = asking
    try {
      const queued = await projectBoardApi.refresh(projectId.value, language.value)
      if (asked !== asking) return
      if (!queued) {
        if (!foreign) return
        // A change is still waiting for its own status, in the old language: ask after that one.
        asked = ''
      }
      // The server says so when it has written; this is for a page that missed it.
      askLater()
    } catch {
      // The status is an extra: the one that is there stays.
    }
  }
}

/**
 * The written status of one project's board: read when the project opens,
 * when the server says it wrote a new one, and once more a while after the
 * list of items changed. A new status follows a change, which another tab
 * or another member may have made: the list is read again with it, so the
 * status never names an item the page does not show.
 *
 * A status is written after a change, so a project nobody changed keeps
 * the words of the day it was last touched. When the page finds a status
 * of an earlier day, or none, it asks the server for a new one, once per
 * project and day; the server decides whether there is one to write.
 *
 * It asks as well when the status is in another language than the page,
 * and again a while later when the server could not take that up yet.
 */
export function useProjectStatus(
  projectId: Ref<string>,
  list: Pick<ProjectItems, 'items' | 'loading' | 'rest' | 'load'>,
  /** The language of the page. */
  language: Ref<string>
): ProjectStatus {
  const signal = useProjectStatusStore()
  const text = ref<string | null>(null)
  const at = ref<Date | null>(null)
  let reads = 0
  let timer: ReturnType<typeof setTimeout> | null = null
  let rereading = false
  const now = useBoardNow()
  const renew = useRenewal(projectId, { text, at }, now, language, askLater)

  function forget(): void {
    if (timer) clearTimeout(timer)
    timer = null
  }

  function askLater(): void {
    forget()
    timer = setTimeout(() => void load(), ASK_AGAIN_MS)
  }

  async function load(): Promise<void> {
    const read = ++reads
    try {
      const status = await projectBoardApi.board(projectId.value)
      // A later read, or another project, answered first.
      if (read !== reads) return
      text.value = status.statusText
      at.value = status.statusAt ? new Date(status.statusAt) : null
      void renew()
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
    () => [projectId.value, signal.written[projectId.value]] as const,
    async ([project, count], [before, countBefore]) => {
      // Another project was opened, or the status of another one was written:
      // neither is a new status of this one.
      if (project !== before || count === countBefore) return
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
      // The list a project opens with is no change of it, nor is its second half.
      // Nor is the list read again for a status that is already written.
      if (list.loading.value || list.rest.value === 'loading' || rereading) return
      askLater()
    },
    // At the moment the list is set: it still says whether it is the first read.
    { flush: 'sync' }
  )
  // A page left open over midnight: the status it shows is now of an earlier day.
  watch(
    () => dayOnScreen(now.value),
    () => void renew()
  )
  // Read first: the status may have been written in this language meanwhile.
  watch(language, () => void load())
  onScopeDispose(forget)
  void load()

  return { text, at }
}
