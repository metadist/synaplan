import { computed, onUnmounted, ref, watch, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  projectsApi,
  type AddSourcesResult,
  type ProjectSourceItem,
  type ProjectSourcesPart,
} from '@/services/api/projectsApi'
import { ApiError } from '@/services/api/httpClient'
import { useNotification } from '@/composables/useNotification'
import { isAboutLimit, useSourceRefusal, type SourceRefusal } from '@/composables/useSourceRefusal'
import { UPLOAD_BATCH, chunk, commonGroup } from '@/utils/projectFiles'

const POLL_FAST_MS = 2000
const POLL_SLOW_MS = 6000
const POLL_FAST_ROUNDS = 15
const UNDO_TOAST_MS = 8000
/** A sentence about the limit names a date or a step, so it stays longer than a short one. */
const LIMIT_TOAST_MS = 10000
/** An upload names this many refused files; the rest are counted in one sentence. */
const FAILURES_NAMED = 3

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
type Failure = AddSourcesResult['errors'][number]

/** Says why something was refused. `reason` is the refusal the sentence was made from. */
function sayWhy(notify: Notify, sentence: string, reason: unknown): void {
  if (isAboutLimit(reason)) notify.error(sentence, LIMIT_TOAST_MS)
  else notify.error(sentence)
}

/** The files an action is working on right now. */
function createBusy() {
  const busyIds = ref(new Set<number>())

  function setBusy(ids: number[], on: boolean): void {
    const next = new Set(busyIds.value)
    for (const id of ids) {
      if (on) next.add(id)
      else next.delete(id)
    }
    busyIds.value = next
  }

  return { busyIds, setBusy }
}

/** The newest file first, as the server sorts a part. */
function newestFirst(a: ProjectSourceItem, b: ProjectSourceItem): number {
  return b.createdAt - a.createdAt || b.id - a.id
}

/** Every file of a project, part by part. Null once the answer is no longer wanted. */
async function readFiles(
  projectId: string,
  wanted: () => boolean
): Promise<{ files: ProjectSourceItem[]; parts: number } | null> {
  const found = new Map<number, ProjectSourceItem>()
  let parts = 0
  let after: string | null = null
  do {
    const part: ProjectSourcesPart = await projectsApi.listSources(projectId, after)
    if (!wanted()) return null
    for (const file of part.sources) found.set(file.id, file)
    after = part.next
    parts++
  } while (after !== null)
  const files = [...found.values()]
  return { files: parts > 1 ? files.sort(newestFirst) : files, parts }
}

/**
 * Asks again after a while, quickly at first, as long as something is still
 * open. `parts` is how many requests one round takes: a long list is asked
 * for less often, so it costs the server no more than a short one.
 */
function createPoller(open: () => boolean, run: () => void, parts: () => number) {
  let timer: ReturnType<typeof setTimeout> | null = null
  let rounds = 0

  function stop(): void {
    if (timer) clearTimeout(timer)
    timer = null
  }

  function schedule(): void {
    stop()
    if (!open()) {
      rounds = 0
      return
    }
    const delay = rounds < POLL_FAST_ROUNDS ? POLL_FAST_MS : POLL_SLOW_MS
    rounds++
    timer = setTimeout(run, delay * parts())
  }

  function soon(): void {
    rounds = 0
    schedule()
  }

  return { stop, schedule, soon }
}

/** The list of one project's files and the polling that keeps it current. */
function createFileList(projectId: Ref<string>) {
  const files = ref<ProjectSourceItem[]>([])
  const loaded = ref(false)
  const loadFailed = ref(false)
  const { busyIds, setBusy } = createBusy()
  /** Run after every load that brought a list. */
  const afterLoad: (() => void)[] = []
  let disposed = false
  /** Counts the loads, so only the newest answer is used. */
  let loads = 0
  /** The newest load: an older one ends with it, so whoever waited finds the newest list. */
  let newest: Promise<void> = Promise.resolve()
  /** How many parts the list came in last. */
  let parts = 1
  /** Counts what the page changed itself, so a list asked for before a change is not used. */
  let changes = 0

  /** A file that is still read or waits for its group is asked for again until it settles. */
  const poller = createPoller(
    () => !disposed && files.value.some((f) => f.state === 'reading' || f.sorting),
    () => void load(),
    () => parts
  )

  /** An answer for a project the page has left is dropped. */
  const stale = (id: string): boolean => disposed || id !== projectId.value

  /** The page changed the list itself: an upload, a move, a delete. */
  function set(next: ProjectSourceItem[]): void {
    changes++
    files.value = next
  }

  function replace(changed: ProjectSourceItem[]): void {
    const byId = new Map(changed.map((f) => [f.id, f]))
    set(files.value.map((f) => byId.get(f.id) ?? f))
    poller.schedule()
  }

  function load(): Promise<void> {
    newest = read()
    return newest
  }

  async function read(): Promise<void> {
    const id = projectId.value
    const mine = ++loads
    const seen = changes
    // No list ever came: this read starts over, and the page says that it loads.
    if (loadFailed.value) reset()
    const current = (): boolean => !stale(id) && mine === loads
    try {
      const list = await readFiles(id, current)
      if (!list) return mine === loads ? undefined : newest
      // The list was asked for before the page changed it: it would take a
      // file away that was just added, so it is asked for again.
      if (seen !== changes) return load()
      parts = list.parts
      files.value = list.files
      for (const run of afterLoad) run()
    } catch {
      if (!current()) return
      loadFailed.value = !loaded.value
    } finally {
      if (current()) {
        loaded.value = true
        poller.schedule()
      }
    }
  }

  function reset(): void {
    poller.stop()
    files.value = []
    loaded.value = false
    loadFailed.value = false
  }

  function dispose(): void {
    disposed = true
    poller.stop()
  }

  return {
    files,
    loaded,
    loadFailed,
    busyIds,
    afterLoad,
    stale,
    pollSoon: poller.soon,
    setBusy,
    set,
    replace,
    load,
    reset,
    dispose,
  }
}

type FileList = ReturnType<typeof createFileList>

/** A move taken back after its page was left: the page opened since has a list of its own. */
const undoneLater = ref<{ projectId: string } | null>(null)

/** Moving files between groups, with Undo, and renaming a group. */
function createMoves(projectId: Ref<string>, list: FileList, t: Translate, notify: Notify) {
  /** Counts the moves taken back: the rows go back at once, wherever the pointer is. */
  const undone = ref(0)

  watch(undoneLater, async (move) => {
    if (move?.projectId !== projectId.value) return
    await list.load()
    undone.value++
  })

  /** The message outlives a change of the project: its Undo is for the one it was made in. */
  function announce(group: string, undo: Move[]): void {
    const id = projectId.value
    notify.push({
      type: 'success',
      message: t('projects.files.sortedInto', { group }),
      duration: UNDO_TOAST_MS,
      action: { label: t('projects.files.undo'), onClick: () => void apply(id, undo, false) },
    })
  }

  /** Moves each file. A file that cannot be moved stays where it was and the page says so. */
  async function apply(id: string, moves: Move[], withUndo: boolean): Promise<void> {
    if (moves.length === 0) return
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
    if (failed > 0) notify.error(t('projects.files.moveFailed'))
    if (list.stale(id)) {
      if (!withUndo) undoneLater.value = { projectId: id }
      return
    }
    list.replace(moved)
    if (!withUndo) undone.value++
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
    return apply(projectId.value, moves, true)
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

  return { undone, announce, move, renameGroup }
}

/** Adding files: the upload in requests of 20 and the one sentence on where they went. */
function createIntake(
  list: FileList,
  notify: Notify,
  refusal: SourceRefusal,
  announce: (group: string, undo: Move[]) => void
) {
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

  /** Takes the new files into the list. Answers the files the server refused. */
  function take(result: AddSourcesResult): AddSourcesResult['errors'] {
    const known = new Set(list.files.value.map((f) => f.id))
    list.set([...result.sources.filter((f) => !known.has(f.id)), ...list.files.value])
    for (const f of result.sources) awaitingSort.add(f.id)
    list.pollSoon()
    return result.errors
  }

  function sayRefused(failures: Failure[]): void {
    for (const failure of failures) {
      sayWhy(notify, refusal.ofFile(failure), failure)
    }
  }

  function add(result: AddSourcesResult): void {
    sayRefused(take(result))
  }

  function dismissDropNotice(): void {
    dropWithoutFile.value = false
  }

  function reset(): void {
    awaitingSort = new Set()
    dropWithoutFile.value = false
  }

  return { dropWithoutFile, add, take, sayRefused, dismissDropNotice, reset }
}

type Intake = ReturnType<typeof createIntake>

/** Hears the files one request of an upload added to the project that is open. */
type Added = (files: ProjectSourceItem[]) => void

/**
 * The files one upload was refused: the first are named, the rest counted.
 * A used-up limit is the same sentence for every file, so it is said with
 * the first of them only.
 */
function createRefused(intake: Intake) {
  let refused = 0
  let named = 0
  let limitSaid = false

  function add(failures: Failure[]): void {
    refused += failures.length
    for (const failure of failures) {
      const aboutLimit = isAboutLimit(failure)
      if (named >= FAILURES_NAMED || (aboutLimit && limitSaid)) continue
      intake.sayRefused([failure])
      named++
      limitSaid ||= aboutLimit
    }
  }

  return { add, unnamed: () => refused - named }
}

/** The upload: requests of 20, one after another. */
function createUpload(
  projectId: Ref<string>,
  list: FileList,
  intake: Intake,
  refusal: SourceRefusal,
  t: Translate,
  notify: Notify
) {
  const uploading = ref<UploadProgress | null>(null)
  /** Requests that wait their turn; a drop during an upload joins the line. */
  let waiting: { projectId: string; files: File[]; added?: Added }[] = []

  /** On another project's page the reason would be taken for that project's. */
  function sayRefusedRequest(error: unknown, to: string): void {
    const generic = 'projects.files.errorUpload'
    if (list.stale(to)) notify.error(t(generic))
    else sayWhy(notify, refusal.ofRequest(error, generic), error)
  }

  /**
   * Sends the selection in requests of 20. A full project ends its upload;
   * another error skips its request. A selection that comes while an upload
   * runs is sent after it. The first refused files are named, the rest counted.
   * `added` hears which files of this selection the project took, request by
   * request: a selection that joins the line is sent after this call returns.
   */
  async function upload(selection: File[], added?: Added): Promise<void> {
    if (selection.length === 0) return
    intake.dismissDropNotice()
    const id = projectId.value
    waiting.push(
      ...chunk(selection, UPLOAD_BATCH).map((files) => ({ projectId: id, files, added }))
    )
    if (uploading.value) {
      uploading.value = { ...uploading.value, total: uploading.value.total + selection.length }
      return
    }
    let done = 0
    const refused = createRefused(intake)
    uploading.value = { done, total: selection.length }
    try {
      for (let part = waiting.shift(); part; part = waiting.shift()) {
        const { projectId: to, files } = part
        try {
          const result = await projectsApi.addFiles(to, files)
          refused.add(list.stale(to) ? result.errors : intake.take(result))
          if (!list.stale(to)) part.added?.(result.sources)
        } catch (error) {
          sayRefusedRequest(error, to)
          if (error instanceof ApiError && (error.status === 409 || error.status === 429)) {
            waiting = waiting.filter((other) => other.projectId !== to)
          }
        }
        done += files.length
        uploading.value = { done, total: uploading.value?.total ?? done }
      }
    } finally {
      waiting = []
      uploading.value = null
      const unnamed = refused.unnamed()
      if (unnamed > 0) notify.error(t('projects.files.moreRefused', unnamed))
    }
  }

  return { uploading, upload }
}

/** Reading files again and removing them. */
function createUpkeep(
  projectId: Ref<string>,
  list: FileList,
  refusal: SourceRefusal,
  t: Translate,
  notify: Notify
) {
  function readError(err: unknown): void {
    const generic = 'projects.files.readFailed'
    const named = err instanceof ApiError && (err.status === 409 || err.status === 429)
    if (named) sayWhy(notify, refusal.ofRequest(err, generic), err)
    else notify.error(t(generic))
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
    if (gone.length < ids.length) notify.error(t('projects.files.removeFailed'))
    if (list.stale(id)) return false
    list.set(list.files.value.filter((f) => !gone.includes(f.id)))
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
  const refusal = useSourceRefusal()
  const list = createFileList(projectId)
  const moves = createMoves(projectId, list, t, notify)
  const intake = createIntake(list, notify, refusal, moves.announce)
  const sending = createUpload(projectId, list, intake, refusal, t, notify)
  const upkeep = createUpkeep(projectId, list, refusal, t, notify)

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
    uploading: sending.uploading,
    dropWithoutFile: intake.dropWithoutFile,
    dismissDropNotice: intake.dismissDropNotice,
    count: computed(() => list.files.value.length),
    unreadCount: computed(() => list.files.value.filter((f) => f.state === 'unread').length),
    load: list.load,
    add: intake.add,
    upload: sending.upload,
    move: moves.move,
    undone: moves.undone,
    renameGroup: moves.renameGroup,
    read: upkeep.read,
    readAll: upkeep.readAll,
    remove: upkeep.remove,
  }
}

export type ProjectFiles = ReturnType<typeof useProjectFiles>
