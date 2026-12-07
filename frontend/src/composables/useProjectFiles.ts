import { computed, onUnmounted, ref, watch, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  projectsApi,
  type AddSourcesResult,
  type ProjectSourceItem,
} from '@/services/api/projectsApi'
import { ApiError } from '@/services/api/httpClient'
import { useNotification } from '@/composables/useNotification'
import { UPLOAD_BATCH, chunk, commonGroup } from '@/utils/projectFiles'

const POLL_FAST_MS = 2000
const POLL_SLOW_MS = 6000
const POLL_FAST_ROUNDS = 15
const UNDO_TOAST_MS = 8000

export interface UploadProgress {
  done: number
  total: number
}

interface Move {
  id: number
  group: string | null
}

type Translate = ReturnType<typeof useI18n>['t']
type Notify = ReturnType<typeof useNotification>

/** The list of one project's files and the polling that keeps it current. */
function createFileList(projectId: Ref<string>) {
  const files = ref<ProjectSourceItem[]>([])
  const loaded = ref(false)
  const loadFailed = ref(false)
  const busyIds = ref(new Set<number>())
  /** Run after every load that brought a list. */
  const afterLoad: (() => void)[] = []
  let timer: ReturnType<typeof setTimeout> | null = null
  let rounds = 0
  let disposed = false

  /** An answer for a project the page has left is dropped. */
  const stale = (id: string): boolean => disposed || id !== projectId.value

  function stopPolling(): void {
    if (timer) clearTimeout(timer)
    timer = null
  }

  /** A file that is still read or waits for its group is asked for again until it settles. */
  function schedulePoll(): void {
    stopPolling()
    if (disposed || !files.value.some((f) => f.state === 'reading' || f.sorting)) {
      rounds = 0
      return
    }
    const delay = rounds < POLL_FAST_ROUNDS ? POLL_FAST_MS : POLL_SLOW_MS
    rounds++
    timer = setTimeout(() => void load(), delay)
  }

  function pollSoon(): void {
    rounds = 0
    schedulePoll()
  }

  function setBusy(ids: number[], on: boolean): void {
    const next = new Set(busyIds.value)
    for (const id of ids) {
      if (on) next.add(id)
      else next.delete(id)
    }
    busyIds.value = next
  }

  function replace(changed: ProjectSourceItem[]): void {
    const byId = new Map(changed.map((f) => [f.id, f]))
    files.value = files.value.map((f) => byId.get(f.id) ?? f)
    schedulePoll()
  }

  async function load(): Promise<void> {
    const id = projectId.value
    try {
      const list = await projectsApi.listSources(id)
      if (stale(id)) return
      files.value = list
      loadFailed.value = false
      for (const run of afterLoad) run()
    } catch {
      if (stale(id)) return
      loadFailed.value = !loaded.value
    } finally {
      if (!stale(id)) {
        loaded.value = true
        schedulePoll()
      }
    }
  }

  function reset(): void {
    stopPolling()
    files.value = []
    loaded.value = false
    loadFailed.value = false
    rounds = 0
  }

  function dispose(): void {
    disposed = true
    stopPolling()
  }

  return {
    files,
    loaded,
    loadFailed,
    busyIds,
    afterLoad,
    stale,
    pollSoon,
    setBusy,
    replace,
    load,
    reset,
    dispose,
  }
}

type FileList = ReturnType<typeof createFileList>

/** Moving files between groups, with Undo, and renaming a group. */
function createMoves(projectId: Ref<string>, list: FileList, t: Translate, notify: Notify) {
  function announce(group: string, undo: Move[]): void {
    notify.push({
      type: 'success',
      message: t('projects.files.sortedInto', { group }),
      duration: UNDO_TOAST_MS,
      action: { label: t('projects.files.undo'), onClick: () => void apply(undo, false) },
    })
  }

  /** Moves each file. A file that cannot be moved stays where it was and the page says so. */
  async function apply(moves: Move[], withUndo: boolean): Promise<void> {
    if (moves.length === 0) return
    const id = projectId.value
    const before = new Map(list.files.value.map((f) => [f.id, f.group]))
    const ids = moves.map((m) => m.id)
    list.setBusy(ids, true)
    const moved: ProjectSourceItem[] = []
    let failed = 0
    for (const move of moves) {
      try {
        moved.push(await projectsApi.moveSource(id, move.id, move.group))
      } catch {
        failed++
      }
    }
    list.setBusy(ids, false)
    if (list.stale(id)) return
    list.replace(moved)
    if (failed > 0) notify.error(t('projects.files.moveFailed'))
    if (!withUndo || moved.length === 0) return
    announce(
      moves[0].group ?? t('projects.files.other'),
      moved.map((f) => ({ id: f.id, group: before.get(f.id) ?? null }))
    )
  }

  function move(ids: number[], group: string | null): Promise<void> {
    const current = new Map(list.files.value.map((f) => [f.id, f.group]))
    const moves = ids
      .filter((id) => current.has(id) && (current.get(id) ?? null) !== group)
      .map((id) => ({ id, group }))
    return apply(moves, true)
  }

  async function renameGroup(from: string, to: string): Promise<boolean> {
    try {
      await projectsApi.renameGroup(projectId.value, from, to)
      await list.load()
      return true
    } catch {
      notify.error(t('projects.files.renameGroupFailed'))
      return false
    }
  }

  return { announce, move, renameGroup }
}

/** Adding files: the upload in requests of 20 and the one sentence on where they went. */
function createIntake(
  projectId: Ref<string>,
  list: FileList,
  t: Translate,
  notify: Notify,
  announce: (group: string, undo: Move[]) => void
) {
  const uploading = ref<UploadProgress | null>(null)
  /** A drop brought no file: the page says what to do with a mail program. */
  const dropWithoutFile = ref(false)
  /** Files of the last upload that still wait for their group. */
  let awaitingSort = new Set<number>()

  /** Once per upload: where the files went, with Undo (`03` §20.4). */
  list.afterLoad.push(() => {
    if (awaitingSort.size === 0) return
    const mine = list.files.value.filter((f) => awaitingSort.has(f.id))
    if (mine.some((f) => f.state === 'reading' || f.sorting)) return
    awaitingSort = new Set()
    const group = commonGroup(mine)
    if (group === null) return
    announce(
      group,
      mine.filter((f) => f.group).map((f) => ({ id: f.id, group: null }))
    )
  })

  function add(result: AddSourcesResult): void {
    const known = new Set(list.files.value.map((f) => f.id))
    list.files.value = [...result.sources.filter((f) => !known.has(f.id)), ...list.files.value]
    for (const f of result.sources) awaitingSort.add(f.id)
    for (const failure of result.errors) {
      notify.error(`${failure.filename}: ${failure.error}`.replace(/^: /, ''))
    }
    list.pollSoon()
  }

  function errorText(error: unknown): string {
    if (error instanceof ApiError) {
      if (error.status === 429) return t('projects.files.errorRate')
      if (error.status === 409) return error.message || t('projects.files.errorLimit')
      if (error.status === 413) return t('projects.files.errorTooLarge')
      if (error.status === 422) return error.message || t('projects.files.errorInvalid')
    }
    return t('projects.files.errorUpload')
  }

  /** Sends the selection in requests of 20. A full project ends the upload; another error skips its request. */
  async function upload(selection: File[]): Promise<void> {
    if (selection.length === 0 || uploading.value) return
    const id = projectId.value
    dropWithoutFile.value = false
    uploading.value = { done: 0, total: selection.length }
    try {
      for (const part of chunk(selection, UPLOAD_BATCH)) {
        try {
          const result = await projectsApi.addFiles(id, part)
          if (list.stale(id)) return
          add(result)
        } catch (error) {
          notify.error(errorText(error))
          if (error instanceof ApiError && (error.status === 409 || error.status === 429)) break
        }
        if (uploading.value) {
          uploading.value = { done: uploading.value.done + part.length, total: selection.length }
        }
      }
    } finally {
      uploading.value = null
    }
  }

  function dismissDropNotice(): void {
    dropWithoutFile.value = false
  }

  function reset(): void {
    awaitingSort = new Set()
    dropWithoutFile.value = false
  }

  return { uploading, dropWithoutFile, add, upload, dismissDropNotice, reset }
}

/** Reading files again and removing them. */
function createUpkeep(projectId: Ref<string>, list: FileList, t: Translate, notify: Notify) {
  function readError(err: unknown): void {
    const limited = err instanceof ApiError && err.status === 429
    notify.error(t(limited ? 'projects.files.readLimited' : 'projects.files.readFailed'))
  }

  async function read(fileId: number): Promise<void> {
    list.setBusy([fileId], true)
    try {
      list.replace([await projectsApi.refreshSource(projectId.value, fileId)])
    } catch (err) {
      readError(err)
    } finally {
      list.setBusy([fileId], false)
    }
  }

  async function readAll(): Promise<void> {
    try {
      await projectsApi.readSources(projectId.value)
      list.pollSoon()
      await list.load()
    } catch (err) {
      readError(err)
    }
  }

  /** Removes the files one after another. Answers whether all of them went. */
  async function remove(ids: number[]): Promise<boolean> {
    const id = projectId.value
    list.setBusy(ids, true)
    const gone: number[] = []
    for (const fileId of ids) {
      try {
        await projectsApi.removeSource(id, fileId)
        gone.push(fileId)
      } catch {
        // The row stays; the page says so once below.
      }
    }
    list.setBusy(ids, false)
    if (list.stale(id)) return false
    list.files.value = list.files.value.filter((f) => !gone.includes(f.id))
    if (gone.length < ids.length) notify.error(t('projects.files.removeFailed'))
    return gone.length === ids.length
  }

  return { read, readAll, remove }
}

/**
 * The files of one project: the list with its polling, the upload in
 * requests of 20, moving between groups with Undo, reading and removing.
 * The page owns one instance, so a drop anywhere and the Files tab share it.
 */
export function useProjectFiles(projectId: Ref<string>) {
  const { t } = useI18n()
  const notify = useNotification()
  const list = createFileList(projectId)
  const moves = createMoves(projectId, list, t, notify)
  const intake = createIntake(projectId, list, t, notify, moves.announce)
  const upkeep = createUpkeep(projectId, list, t, notify)

  watch(
    projectId,
    () => {
      list.reset()
      intake.reset()
      if (projectId.value !== '') void list.load()
    },
    { immediate: true }
  )

  onUnmounted(list.dispose)

  return {
    files: list.files,
    loaded: list.loaded,
    loadFailed: list.loadFailed,
    busyIds: list.busyIds,
    uploading: intake.uploading,
    dropWithoutFile: intake.dropWithoutFile,
    dismissDropNotice: intake.dismissDropNotice,
    count: computed(() => list.files.value.length),
    unreadCount: computed(() => list.files.value.filter((f) => f.state === 'unread').length),
    load: list.load,
    add: intake.add,
    upload: intake.upload,
    move: moves.move,
    renameGroup: moves.renameGroup,
    read: upkeep.read,
    readAll: upkeep.readAll,
    remove: upkeep.remove,
  }
}

export type ProjectFiles = ReturnType<typeof useProjectFiles>
