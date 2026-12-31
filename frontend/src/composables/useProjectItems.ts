import { computed, onUnmounted, ref, watch, type ComputedRef, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import { useProjectShowToAll } from '@/composables/useProjectShowToAll'
import {
  useProjectItemList,
  type ItemsRest,
  type ProjectItemList,
} from '@/composables/useProjectItemList'
import {
  projectBoardApi,
  type BoardAnswer,
  type BoardItem,
  type NoteFields,
} from '@/services/api/projectBoardApi'
import { useProjectBoardStore, useProjectBoardSwitch } from '@/stores/projectBoard'
import { useProjectsStore } from '@/stores/projects'
import { isOnlyMine } from '@/utils/projectAccess'

/** How long "Removed · Undo" stays: long enough to reach it with the keyboard. */
const UNDO_TOAST_MS = 12000

export interface ProjectItems {
  items: Ref<BoardItem[]>
  /** Nothing is there yet. */
  loading: Ref<boolean>
  /** Nothing is there, and the last read failed. */
  failed: Ref<boolean>
  /**
   * Everything that is open, still to come or waits for a yes is there; of
   * the others some are still on their way, or could not be read.
   */
  rest: Ref<ItemsRest>
  /** Items that wait for an answer of the server */
  busy: Ref<Set<string>>
  openTasks: ComputedRef<number>
  load: () => Promise<void>
  /** Ends with the read that runs now; at once when none does. */
  arrived: () => Promise<void>
  /** Items this page just created: they join the list without another read. */
  add: (created: BoardItem[]) => void
  setDone: (item: BoardItem, done: boolean) => Promise<void>
  answer: (item: BoardItem, yes: boolean) => Promise<void>
  /** One yes or no to several proposals, with one Undo for all of them. */
  answerAll: (items: BoardItem[], yes: boolean) => Promise<void>
  remove: (item: BoardItem) => Promise<void>
  /** Correct what a note says; false when it was not stored. */
  edit: (item: BoardItem, fields: NoteFields) => Promise<boolean>
  /** Nobody else in the project sees the item: it came from a private chat. */
  onlyMine: (item: BoardItem) => boolean
  /** Shows such an item to everybody in the project, after a question. */
  showToAll: (item: BoardItem) => Promise<void>
  /** A date can be saved as a calendar file. */
  savesDates: ComputedRef<boolean>
  saveDate: (item: BoardItem) => Promise<void>
}

type OfferUndo = (message: string, undo: () => Promise<unknown>) => void

/**
 * "… · Undo". The message outlives the page and a change of the project:
 * what it takes back is settled when it is shown, not when it is pressed.
 */
function useUndoOffer(): OfferUndo {
  const { t } = useI18n()
  const notify = useNotification()
  const board = useProjectBoardStore()
  let left = false

  onUnmounted(() => {
    left = true
  })

  async function run(undo: () => Promise<unknown>): Promise<void> {
    await undo()
    // The page may have been opened again since, with a list of its own.
    if (left) board.revision++
  }

  return (message, undo) => {
    notify.push({
      type: 'success',
      message,
      duration: UNDO_TOAST_MS,
      action: { label: t('projects.board.undo'), onClick: () => void run(undo) },
    })
  }
}

/** What a yes to several proposals did, by the items the server changed: some may have been left alone. */
function doneByYes(asked: BoardItem[], answered: BoardItem[]): string {
  if (answered.every((item) => item.state === 'dropped')) return 'projects.items.removedAll'
  const isNew = new Set(asked.filter((item) => item.state === 'proposed').map((item) => item.id))
  return answered.every((item) => isNew.has(item.id))
    ? 'projects.items.addedAll'
    : 'projects.items.acceptedAll'
}

/** What the answer to one proposal did. */
function doneByAnswer(isNew: boolean, yes: boolean, answered: BoardItem): string {
  if (!yes) return isNew ? 'projects.items.rejected' : 'projects.items.changeRejected'
  return answered.state === 'dropped' ? 'projects.items.removed' : 'projects.items.changeAccepted'
}

/** One answer to several proposals of a project, and the Undo of a yes or no. */
function useProposalAnswers(
  projectId: Ref<string>,
  busy: Ref<Set<string>>,
  list: ProjectItemList,
  offerUndo: OfferUndo
) {
  const { t } = useI18n()
  const notify = useNotification()
  const board = useProjectBoardStore()
  const projects = useProjectsStore()

  /** The items the server changed; null when the call failed. */
  async function send(
    project: string,
    ids: string[],
    answer: BoardAnswer
  ): Promise<BoardItem[] | null> {
    busy.value = new Set([...busy.value, ...ids])
    try {
      const { items, kept } = await board.answerAll(project, ids, answer)
      if (project === projectId.value) {
        list.put(items)
        // The list is behind the board where something was left alone, and
        // what an undo brings back belongs where it stood.
        if (kept > 0 || answer === 'undo') await list.load()
      }
      if (kept > 0) notify.warning(t('projects.items.answerKept', { count: kept }, kept))
      return items
    } catch {
      if (!(await projects.stillThere(project))) return null
      notify.error(t('projects.board.failed'))
      if (project === projectId.value) await list.load()
      return null
    } finally {
      busy.value = new Set([...busy.value].filter((id) => !ids.includes(id)))
    }
  }

  function offerBack(project: string, items: BoardItem[], message: string): void {
    const ids = items.map((item) => item.id)
    offerUndo(message, () => send(project, ids, 'undo'))
  }

  async function answerAll(items: BoardItem[], yes: boolean): Promise<void> {
    const ids = items.map((item) => item.id).filter((id) => !busy.value.has(id))
    if (ids.length === 0) return
    const project = projectId.value
    const answered = await send(project, ids, yes ? 'accept' : 'reject')
    if (!answered || answered.length === 0) return
    const count = answered.length
    const key = yes ? doneByYes(items, answered) : 'projects.items.rejectedAll'
    offerBack(project, answered, t(key, { count }, count))
  }

  return { answerAll, offerBack }
}

/** Saving a date of the project as a calendar file, for whom that is on. */
function useDateFiles(projectId: Ref<string>): Pick<ProjectItems, 'savesDates' | 'saveDate'> {
  const { t } = useI18n()
  const notify = useNotification()
  const access = useProjectBoardSwitch()
  const projects = useProjectsStore()

  async function saveDate(item: BoardItem): Promise<void> {
    const project = projectId.value
    try {
      await projectBoardApi.saveDate(project, item.id)
    } catch {
      if (!(await projects.stillThere(project))) return
      notify.error(t('projects.files.downloadFailed'))
    }
  }

  const savesDates = computed(() => access.calendarFilesIn(projects.projectById(projectId.value)))

  return { savesDates, saveDate }
}

/** The items only the person sees, and showing one to the others in the project. */
function useOnlyMine(
  projectId: Ref<string>,
  busy: Ref<Set<string>>,
  list: ProjectItemList
): Pick<ProjectItems, 'onlyMine' | 'showToAll'> {
  const projects = useProjectsStore()
  const askToShow = useProjectShowToAll()

  function onlyMine(item: BoardItem): boolean {
    const project = projects.projectById(projectId.value)
    return project !== undefined && isOnlyMine(project, item)
  }

  async function showToAll(item: BoardItem): Promise<void> {
    const project = projectId.value
    const shown = await askToShow(project, 'item', item.title, async () => {
      busy.value = new Set(busy.value).add(item.id)
      try {
        return await projectBoardApi.showItem(project, item.id)
      } catch (error) {
        // The list may be behind the board: an item someone else removed.
        if (project === projectId.value) void list.load()
        throw error
      } finally {
        busy.value = new Set([...busy.value].filter((id) => id !== item.id))
      }
    })
    if (shown && project === projectId.value) list.put([shown])
  }

  return { onlyMine, showToAll }
}

/**
 * The items of one project's board for its Tasks and Calendar tabs: read
 * once, read again when an answer in the chat changed the board, and
 * changed here by adding, ticking, answering a proposal and removing.
 */
export function useProjectItems(projectId: Ref<string>): ProjectItems {
  const { t } = useI18n()
  const notify = useNotification()
  const board = useProjectBoardStore()
  const projects = useProjectsStore()

  const list = useProjectItemList(projectId)
  const { items, loading, failed, rest, load, arrived, put, add } = list
  const busy = ref(new Set<string>())
  const offerUndo = useUndoOffer()
  const { answerAll, offerBack } = useProposalAnswers(projectId, busy, list, offerUndo)

  const openTasks = computed(
    () => items.value.filter((item) => item.kind === 'task' && item.state === 'open').length
  )

  /** One change of one item of the project; null when it did not happen. */
  async function change(
    item: BoardItem,
    to: Parameters<typeof board.change>[2],
    project = projectId.value
  ): Promise<BoardItem | null> {
    if (busy.value.has(item.id)) return null
    busy.value = new Set(busy.value).add(item.id)
    try {
      const changed = await board.change(project, item.id, to)
      if (project === projectId.value) put([changed])
      return changed
    } catch {
      if (!(await projects.stillThere(project))) return null
      notify.error(t('projects.board.failed'))
      // The list may be behind the board: an item someone else changed or removed.
      if (project === projectId.value) await load()
      return null
    } finally {
      busy.value = new Set([...busy.value].filter((id) => id !== item.id))
    }
  }

  async function setDone(item: BoardItem, done: boolean): Promise<void> {
    await change(item, { state: done ? 'done' : 'open' })
  }

  /** Yes or no to an item the AI proposed, or to a change it proposed to one. */
  async function answer(item: BoardItem, yes: boolean): Promise<void> {
    const project = projectId.value
    const isNew = item.state === 'proposed'
    const answered = isNew
      ? await change(item, { state: yes ? 'open' : 'dropped' })
      : await change(item, { proposedChange: yes ? 'accept' : 'reject' })
    if (!answered) return
    // Only a yes to a new entry needs no way back: it stands on the page with its cross.
    if (isNew && yes) return
    offerBack(project, [answered], t(doneByAnswer(isNew, yes, answered), { title: answered.title }))
  }

  /** Back on the board as it was: open, and done again when it was done. */
  async function restore(project: string, item: BoardItem): Promise<void> {
    const back = await change({ ...item, state: 'dropped' }, { state: 'open' }, project)
    if (back && item.state === 'done') await change(back, { state: 'done' }, project)
  }

  async function remove(item: BoardItem): Promise<void> {
    const project = projectId.value
    if (!(await change(item, { state: 'dropped' }))) return
    offerUndo(t('projects.items.removed', { title: item.title }), () => restore(project, item))
  }

  async function edit(item: BoardItem, fields: NoteFields): Promise<boolean> {
    return (await change(item, fields)) !== null
  }

  watch([projectId, () => board.revision], ([project], [before]) => {
    if (project !== before) list.restart()
    else void load()
  })
  void load()

  return {
    items,
    loading,
    failed,
    rest,
    busy,
    openTasks,
    load,
    arrived,
    add,
    setDone,
    answer,
    answerAll,
    remove,
    edit,
    ...useOnlyMine(projectId, busy, list),
    ...useDateFiles(projectId),
  }
}
