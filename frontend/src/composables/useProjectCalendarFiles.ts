import { computed, onUnmounted, ref, watch, type ComputedRef, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNotification } from './useNotification'
import type { PageDrop } from './usePageDrop'
import type { ProjectFiles } from './useProjectFiles'
import type { ProjectItems } from './useProjectItems'
import type { ProjectSourceItem } from '@/services/api/projectsApi'
import { isCalendarFile } from '@/utils/projectFiles'

const POLL_MS = 2000
/** After this the file's dates come with the board, and the page stops asking. */
const WAIT_MS = 90_000

/** What the Calendar tab says about one calendar file that was added on it. */
export interface CalendarFileLine {
  id: number
  name: string
  outcome: 'read' | 'nothing' | 'unreadable' | 'tooMany' | 'full'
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
 * Calendar files added on the Calendar tab: they become files of the
 * project like any other, and the tab says what came of them, because the
 * person stays there and looks for the dates.
 */
export function useProjectCalendarFiles(
  projectId: Ref<string>,
  files: ProjectFiles,
  board: Pick<ProjectItems, 'savesDates' | 'load'>,
  tab: Ref<string>
): ProjectCalendarFiles {
  const { t } = useI18n()
  const { error } = useNotification()

  /** The files the project had before the first one was added here; null while none was. */
  const before = ref<Set<number> | null>(null)
  const dismissed = ref(new Set<number>())
  const waiting = ref(false)
  let until = 0
  let timer: ReturnType<typeof setTimeout> | null = null

  const mine = computed(() => {
    const known = before.value
    if (known === null) return []
    return files.files.value.filter(
      (file) => isCalendarFile(file.name) && !known.has(file.id) && !dismissed.value.has(file.id)
    )
  })

  function outcomeOf(file: ProjectSourceItem): CalendarFileLine['outcome'] | null {
    return file.calendar ?? (file.state === 'failed' ? 'unreadable' : null)
  }

  const open = (): boolean => mine.value.some((file) => outcomeOf(file) === null)

  function stop(): void {
    if (timer) clearTimeout(timer)
    timer = null
    waiting.value = false
  }

  function follow(): void {
    if (timer) clearTimeout(timer)
    timer = setTimeout(async () => {
      const project = projectId.value
      await files.load()
      if (project !== projectId.value || !waiting.value) return
      if (open() && Date.now() < until) return follow()
      stop()
      await board.load()
    }, POLL_MS)
  }

  async function send(selection: File[]): Promise<void> {
    const project = projectId.value
    before.value ??= new Set(files.files.value.map((file) => file.id))
    waiting.value = true
    until = Date.now() + WAIT_MS
    await files.upload(selection)
    if (project === projectId.value && waiting.value) follow()
  }

  const here = computed(() => board.savesDates.value && tab.value === 'calendar')

  function take(dropped: PageDrop): boolean {
    if (!here.value) return false
    if (dropped.folders > 0 || dropped.files.length === 0) return false
    if (!dropped.files.every((file) => isCalendarFile(file.name))) return false
    if (!files.loaded.value) {
      // Which files are new cannot be told before the list is there.
      error(t('projects.files.errorUpload'))
      return true
    }
    void send(dropped.files)
    return true
  }

  watch(projectId, () => {
    stop()
    before.value = null
    dismissed.value = new Set()
  })
  onUnmounted(stop)

  return {
    on: computed(() => board.savesDates.value),
    here,
    reading: computed(() => waiting.value),
    lines: computed(() =>
      mine.value.flatMap((file) => {
        const outcome = outcomeOf(file)
        return outcome === null ? [] : [{ id: file.id, name: file.name, outcome }]
      })
    ),
    take,
    dismiss: (id) => {
      dismissed.value = new Set(dismissed.value).add(id)
    },
  }
}
