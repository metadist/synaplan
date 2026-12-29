import { computed, onUnmounted, ref, watch, type ComputedRef, type Ref } from 'vue'
import type { PageDrop } from './usePageDrop'
import type { ProjectBoardFiles } from './useProjectBoardFiles'
import type { ProjectFiles } from './useProjectFiles'
import type { ProjectItems } from './useProjectItems'
import type { ProjectSourceItem } from '@/services/api/projectsApi'
import { calendarOutcomeOf, isCalendarFile } from '@/utils/projectFiles'

const POLL_MS = 2000
/** After this the page says that the file takes longer, and asks less often. */
const WAIT_MS = 90_000
/** From then on it waits twice as long each time, up to five minutes: a page left open asks little. */
const POLL_LATE_MS = 15_000
const POLL_LATE_MAX_MS = 300_000

/** What the Calendar tab says about one calendar file that was added on it. */
export interface CalendarFileLine {
  id: number
  name: string
  /**
   * `read` while one of its dates waits for a yes, `done` after that;
   * `later` when it is still not read after a while.
   */
  outcome: 'read' | 'done' | 'nothing' | 'older' | 'unreadable' | 'tooMany' | 'full' | 'later'
}

export interface ProjectCalendarFiles {
  /** Whether calendar files can be added on the Calendar tab. */
  on: ComputedRef<boolean>
  /** Whether the tab that is open takes them. */
  here: ComputedRef<boolean>
  /** Whether one that was added is still on its way. */
  reading: ComputedRef<boolean>
  lines: ComputedRef<CalendarFileLine[]>
  /** Takes calendar files. False when there is anything else among them, which goes to the Files tab. */
  take: (dropped: PageDrop) => boolean
  dismiss: (id: number) => void
}

/**
 * Asks again and again until what was added has been sent and read, and
 * reads the board whenever one more file was read. After a while it asks
 * less often and says so: a busy queue reads a file later, not never.
 */
function createWait(
  projectId: Ref<string>,
  files: ProjectFiles,
  board: Pick<ProjectItems, 'load'>,
  /** The added files that were read, and how many are still open. */
  added: () => { read: number[]; open: number }
) {
  const phase = ref<'idle' | 'soon' | 'late'>('idle')
  /** The files whose dates the board was read for. */
  const onBoard = ref(new Set<number>())
  let until = 0
  let pause = POLL_MS
  let timer: ReturnType<typeof setTimeout> | null = null

  function start(): void {
    phase.value = 'soon'
    until = Date.now() + WAIT_MS
    pause = POLL_MS
  }

  function stop(): void {
    if (timer) clearTimeout(timer)
    timer = null
    phase.value = 'idle'
  }

  function reset(): void {
    stop()
    onBoard.value = new Set()
  }

  function follow(): void {
    if (phase.value === 'idle') return
    if (timer) clearTimeout(timer)
    timer = setTimeout(() => void ask(), pause)
  }

  async function ask(): Promise<void> {
    const project = projectId.value
    const left = (): boolean => project !== projectId.value || phase.value === 'idle'
    if (files.uploading.value) {
      // One that was added while another is sent waits for its turn.
      start()
      return follow()
    }
    const round = until
    await files.load()
    if (left()) return
    const { read } = added()
    if (read.some((id) => !onBoard.value.has(id))) {
      await board.load()
      if (left()) return
      onBoard.value = new Set(read)
    }
    // A file added meanwhile goes on waiting.
    if (added().open === 0 && round === until && !files.uploading.value) return stop()
    if (Date.now() >= until) {
      pause = phase.value === 'late' ? Math.min(pause * 2, POLL_LATE_MAX_MS) : POLL_LATE_MS
      phase.value = 'late'
    }
    follow()
  }

  return {
    soon: computed(() => phase.value === 'soon'),
    late: computed(() => phase.value === 'late'),
    onBoard,
    start,
    reset,
    follow,
  }
}

/**
 * Calendar files added on the Calendar tab: they become files of the
 * project like any other, and the tab says what came of them, because the
 * person stays there and looks for the dates.
 */
export function useProjectCalendarFiles(
  projectId: Ref<string>,
  files: ProjectFiles,
  board: Pick<ProjectItems, 'items' | 'savesDates' | 'load'>,
  tab: Ref<string>,
  /** The files the board has yet to read: one that found the project full is read again there. */
  left?: ProjectBoardFiles
): ProjectCalendarFiles {
  /** The files that were added here: the tab speaks of these only. */
  const sent = ref(new Set<number>())
  const dismissed = ref(new Set<number>())

  const mine = computed(() =>
    files.files.value.filter((file) => sent.value.has(file.id) && !dismissed.value.has(file.id))
  )

  function outcomeOf(file: ProjectSourceItem): CalendarFileLine['outcome'] | null {
    return calendarOutcomeOf(file) ?? (file.state === 'failed' ? 'unreadable' : null)
  }

  /** Whether a date of this file still waits for a yes. */
  function waits(file: ProjectSourceItem): boolean {
    return board.items.value.some(
      (item) =>
        (item.state === 'proposed' && item.sourceFile?.id === file.id) ||
        item.proposedChangeFile?.id === file.id
    )
  }

  const wait = createWait(projectId, files, board, () => {
    const read = mine.value.filter((file) => outcomeOf(file) !== null).map((file) => file.id)
    return { read, open: mine.value.length - read.length }
  })

  /** Nothing is said of a file's dates before the board has them. */
  function lineOf(file: ProjectSourceItem): CalendarFileLine['outcome'] | null {
    const outcome = outcomeOf(file)
    if (outcome === null) return wait.late.value ? 'later' : null
    if (outcome !== 'read' || waits(file)) return outcome
    return wait.onBoard.value.has(file.id) ? 'done' : null
  }

  async function send(selection: File[]): Promise<void> {
    const project = projectId.value
    wait.start()
    await files.upload(selection, (added) => {
      sent.value = new Set([...sent.value, ...added.map((file) => file.id)])
    })
    if (project === projectId.value) wait.follow()
  }

  const here = computed(() => board.savesDates.value && tab.value === 'calendar')

  function take(dropped: PageDrop): boolean {
    if (!here.value) return false
    if (dropped.folders > 0 || dropped.files.length === 0) return false
    if (!dropped.files.every((file) => isCalendarFile(file.name))) return false
    void send(dropped.files)
    return true
  }

  watch(projectId, () => {
    wait.reset()
    sent.value = new Set()
    dismissed.value = new Set()
  })
  // The board reads a file again once the project has room. Its line here follows.
  watch(
    () => `${left?.value?.reading} ${left?.value?.waiting} ${left?.value?.waitsFor}`,
    () => {
      if (mine.value.some((file) => file.calendar === 'full')) void files.load()
    }
  )
  onUnmounted(wait.reset)

  return {
    on: computed(() => board.savesDates.value),
    here,
    reading: wait.soon,
    lines: computed(() =>
      mine.value.flatMap((file) => {
        const outcome = lineOf(file)
        return outcome === null ? [] : [{ id: file.id, name: file.name, outcome }]
      })
    ),
    take,
    dismiss: (id) => {
      dismissed.value = new Set(dismissed.value).add(id)
    },
  }
}
