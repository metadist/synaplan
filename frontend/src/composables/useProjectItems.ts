import { computed, ref, watch, type ComputedRef, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import {
  projectBoardApi,
  type BoardAnswer,
  type BoardItem,
  type NoteFields,
} from '@/services/api/projectBoardApi'
import { useProjectBoardStore } from '@/stores/projectBoard'

/** How long "Removed · Undo" stays: long enough to reach it with the keyboard. */
const UNDO_TOAST_MS = 12000

export interface ProjectItems {
  items: Ref<BoardItem[]>
  loading: Ref<boolean>
  failed: Ref<boolean>
  /** Items that wait for an answer of the server */
  busy: Ref<Set<string>>
  openTasks: ComputedRef<number>
  load: () => Promise<void>
  /** Items this page just created: they join the list without another read. */
  add: (created: BoardItem[]) => void
  setDone: (item: BoardItem, done: boolean) => Promise<void>
  answer: (item: BoardItem, yes: boolean) => Promise<void>
  /** One yes or no to several proposals, with one Undo for all of them. */
  answerAll: (items: BoardItem[], yes: boolean) => Promise<void>
  remove: (item: BoardItem) => Promise<void>
  /** Correct what a note says; false when it was not stored. */
  edit: (item: BoardItem, fields: NoteFields) => Promise<boolean>
}

/** The list of one project's items and its state; the last read asked for wins. */
function useItemList(projectId: Ref<string>) {
  const items = ref<BoardItem[]>([])
  const loading = ref(false)
  const failed = ref(false)
  let reads = 0
  let reading = false

  async function load(): Promise<void> {
    const read = ++reads
    const project = projectId.value
    reading = true
    loading.value = items.value.length === 0
    try {
      const list = await projectBoardApi.items(project)
      // A later read, or another project, answered first.
      if (read !== reads) return
      items.value = list
      failed.value = false
    } catch {
      if (read !== reads) return
      failed.value = items.value.length === 0
    } finally {
      if (read === reads) {
        loading.value = false
        reading = false
      }
    }
  }

  function put(item: BoardItem): void {
    const kept = items.value.filter((other) => other.id !== item.id)
    items.value = item.state === 'dropped' ? kept : [...kept, item]
  }

  function add(created: BoardItem[]): void {
    // A read on its way may not hold them yet, and a failed one left the list short.
    const again = reading || failed.value
    for (const item of created) put(item)
    if (again) void load()
  }

  return { items, loading, failed, load, put, add }
}

type ItemList = ReturnType<typeof useItemList>

/** One answer to several proposals of a project, and the Undo of a yes or no. */
function useProposalAnswers(projectId: Ref<string>, busy: Ref<Set<string>>, list: ItemList) {
  const { t } = useI18n()
  const notify = useNotification()
  const board = useProjectBoardStore()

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
        for (const item of items) list.put(item)
        // The list is behind the board where something was left alone, and
        // what an undo brings back belongs where it stood.
        if (kept > 0 || answer === 'undo') await list.load()
      }
      if (kept > 0) notify.warning(t('projects.items.answerKept', { count: kept }, kept))
      return items
    } catch {
      notify.error(t('projects.board.failed'))
      if (project === projectId.value) await list.load()
      return null
    } finally {
      busy.value = new Set([...busy.value].filter((id) => !ids.includes(id)))
    }
  }

  function offerUndo(project: string, items: BoardItem[], message: string): void {
    const ids = items.map((item) => item.id)
    notify.push({
      type: 'success',
      message,
      duration: UNDO_TOAST_MS,
      action: { label: t('projects.board.undo'), onClick: () => void send(project, ids, 'undo') },
    })
  }

  async function answerAll(items: BoardItem[], yes: boolean): Promise<void> {
    const ids = items.map((item) => item.id).filter((id) => !busy.value.has(id))
    if (ids.length === 0) return
    const project = projectId.value
    const answered = await send(project, ids, yes ? 'accept' : 'reject')
    if (!answered || answered.length === 0) return
    const count = answered.length
    const key = yes ? 'projects.items.addedAll' : 'projects.items.rejectedAll'
    offerUndo(project, answered, t(key, { count }, count))
  }

  return { answerAll, offerUndo }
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

  const list = useItemList(projectId)
  const { items, loading, failed, load, put, add } = list
  const busy = ref(new Set<string>())
  const { answerAll, offerUndo } = useProposalAnswers(projectId, busy, list)

  const openTasks = computed(
    () => items.value.filter((item) => item.kind === 'task' && item.state === 'open').length
  )

  /** One change of one item; null when it did not happen. */
  async function change(
    item: BoardItem,
    to: Parameters<typeof board.change>[2]
  ): Promise<BoardItem | null> {
    if (busy.value.has(item.id)) return null
    const project = projectId.value
    busy.value = new Set(busy.value).add(item.id)
    try {
      const changed = await board.change(project, item.id, to)
      if (project === projectId.value) put(changed)
      return changed
    } catch {
      notify.error(t('projects.board.failed'))
      // The list may be behind the board: an item someone else changed or removed.
      if (project === projectId.value) await load()
      return null
    } finally {
      const rest = new Set(busy.value)
      rest.delete(item.id)
      busy.value = rest
    }
  }

  async function setDone(item: BoardItem, done: boolean): Promise<void> {
    await change(item, { state: done ? 'done' : 'open' })
  }

  /** Yes or no to an item the AI proposed, or to a change it proposed to one. */
  async function answer(item: BoardItem, yes: boolean): Promise<void> {
    const project = projectId.value
    const answered =
      item.state === 'proposed'
        ? await change(item, { state: yes ? 'open' : 'dropped' })
        : await change(item, { proposedChange: yes ? 'accept' : 'reject' })
    // A no leaves nothing on the page to correct it with.
    if (answered && !yes) {
      offerUndo(project, [answered], t('projects.items.rejected', { title: item.title }))
    }
  }

  /** Back on the board as it was: open, and done again when it was done. */
  async function restore(item: BoardItem): Promise<void> {
    const back = await change({ ...item, state: 'dropped' }, { state: 'open' })
    if (back && item.state === 'done') await change(back, { state: 'done' })
  }

  async function remove(item: BoardItem): Promise<void> {
    if (!(await change(item, { state: 'dropped' }))) return
    notify.push({
      type: 'success',
      message: t('projects.items.removed', { title: item.title }),
      duration: UNDO_TOAST_MS,
      action: { label: t('projects.board.undo'), onClick: () => void restore(item) },
    })
  }

  async function edit(item: BoardItem, fields: NoteFields): Promise<boolean> {
    return (await change(item, fields)) !== null
  }

  watch([projectId, () => board.revision], ([project], [before]) => {
    if (project !== before) items.value = []
    void load()
  })
  void load()

  return {
    items,
    loading,
    failed,
    busy,
    openTasks,
    load,
    add,
    setDone,
    answer,
    answerAll,
    remove,
    edit,
  }
}
