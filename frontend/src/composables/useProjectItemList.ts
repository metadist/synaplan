import { computed, ref, type Ref } from 'vue'
import { useProjectsStore } from '@/stores/projects'
import {
  projectBoardApi,
  type BoardItem,
  type BoardItemsPart,
} from '@/services/api/projectBoardApi'

/** A part that takes longer is given up: a request that hangs would hold up every later read. */
const PART_LIMIT_MS = 60000

/**
 * What may still be missing from the list: done tasks, past dates, costs,
 * decisions and kept notes. Null when all of it is there.
 */
export type ItemsRest = 'loading' | 'failed' | null

/** One part of the list, given up after a while. */
async function readPart(projectId: string, after: string | null): Promise<BoardItemsPart> {
  const limit = new AbortController()
  const timer = setTimeout(() => limit.abort(), PART_LIMIT_MS)
  try {
    return await projectBoardApi.items(projectId, after, limit.signal)
  } finally {
    clearTimeout(timer)
  }
}

/**
 * One read at a time. A read asked for meanwhile comes after it, once for
 * everyone who asked: a board the AI is filling changes faster than a long
 * list loads, and a read that always began anew would never end.
 */
function inTurn(read: () => Promise<void>) {
  let running: Promise<void> | null = null
  let waiting: Promise<void> | null = null

  /** Begins at once, whatever runs or waits. */
  function start(): Promise<void> {
    waiting = null
    const mine = read().finally(() => {
      if (running === mine) running = null
    })
    running = mine
    return mine
  }

  /** Ends with a read that began after this call. */
  function run(): Promise<void> {
    // The one that waits has not begun: it answers this call too.
    if (waiting) return waiting
    if (!running) return start()
    const mine: Promise<void> = running.then(() => (waiting === mine ? start() : undefined))
    waiting = mine
    return mine
  }

  return { start, run, ended: (): Promise<void> => running ?? Promise.resolve() }
}

/**
 * The items of one project. A long list comes in parts, first what is open,
 * still to come or waits for a yes: once all of that is there it is shown,
 * and `rest` says what became of the others. A later read replaces the list
 * when it is complete; what is on the page stays when it fails.
 */
export function useProjectItemList(projectId: Ref<string>) {
  const projects = useProjectsStore()
  const items = ref<BoardItem[]>([])
  const held = ref<'nothing' | 'open' | 'all'>('nothing')
  const reading = ref(false)
  const loading = computed(() => held.value === 'nothing' && reading.value)
  const failed = computed(() => held.value === 'nothing' && !reading.value)
  const rest = computed<ItemsRest>(() => {
    if (held.value !== 'open') return null
    return reading.value ? 'loading' : 'failed'
  })
  /** Counts the projects shown: a read for one the page has left is not used. */
  let visit = 0
  /** What the page changed since the read that runs began: newer than what it brings. */
  const changed = new Map<string, BoardItem>()

  function show(found: Map<string, BoardItem>, now: 'open' | 'all'): void {
    const all = new Map([...found, ...changed]).values()
    // The items first: whoever watches them still sees that they come from a read.
    items.value = [...all].filter((item) => item.state !== 'dropped')
    held.value = now
  }

  async function read(): Promise<void> {
    const mine = visit
    const project = projectId.value
    const found = new Map<string, BoardItem>()
    changed.clear()
    reading.value = true
    try {
      let after: string | null = null
      do {
        const part: BoardItemsPart = await readPart(project, after)
        if (mine !== visit) return
        // An item that was finished meanwhile comes twice: the later one counts.
        for (const item of part.items) found.set(item.id, item)
        after = part.next
        if (after !== null && !part.openLeft && held.value === 'nothing') show(found, 'open')
      } while (after !== null)
      show(found, 'all')
    } catch {
      // Somebody who was taken out of the project meanwhile gets no "could not be loaded".
      if (!(await projects.stillThere(project))) return
      if (mine === visit && items.value.length === 0) held.value = 'nothing'
    } finally {
      if (mine === visit) reading.value = false
    }
  }

  const reads = inTurn(read)

  /** Another project is on the page: nothing of the one before counts. */
  function restart(): void {
    visit++
    void reads.start()
    held.value = 'nothing'
    // Emptied last: whoever watches the items sees that a list is on its way.
    items.value = []
  }

  /** Items as the server just gave them; a dropped one leaves the list. */
  function put(given: BoardItem[]): void {
    const byId = new Map(items.value.map((item) => [item.id, item]))
    for (const item of given) {
      changed.set(item.id, item)
      byId.delete(item.id)
      if (item.state !== 'dropped') byId.set(item.id, item)
    }
    items.value = [...byId.values()]
  }

  /** Items this page just created. */
  function add(created: BoardItem[]): void {
    // A read that failed left the list short.
    const short = failed.value || rest.value === 'failed'
    put(created)
    if (short) void reads.run()
  }

  return { items, loading, failed, rest, load: reads.run, arrived: reads.ended, restart, put, add }
}

export type ProjectItemList = ReturnType<typeof useProjectItemList>
