import { computed, ref, watch, type Ref } from 'vue'
import { useRoute } from 'vue-router'
import { approvalsApi, type Approval } from '@/services/api/approvalsApi'
import { ApiError } from '@/services/api/httpClient'
import { approvalListEpoch, approvalListsCleared, useApprovalsStore } from '@/stores/approvals'
import { useAuthStore } from '@/stores/auth'

/**
 * The approval named in the address, kept in step with the inbox lists.
 *
 * A decision in this inbox or in another session replaces the pending card,
 * so approve and reject do not stay on a row that already finished.
 */
export function useFocusedApproval(tab: Ref<'pending' | 'decided'>) {
  const route = useRoute()
  const store = useApprovalsStore()
  const auth = useAuthStore()
  const focusedApprovalId = computed(() => positiveQueryId(route.query.approval))
  const taskFilter = computed(() => numericQueryId(route.query.task))
  const focus = createFocus(tab, store, () => focusedApprovalId.value)

  watch(focusedApprovalId, () => {
    void focus.open()
  })
  watch(
    () => store.pending,
    () => {
      focus.adoptFresher()
      void rereadIfDecidedElsewhere(focus.book())
    }
  )
  watch(
    () => store.decided,
    () => {
      focus.adoptFresher()
      void rereadIfStillUnsettled(focus.book())
    }
  )
  // A list that failed to load takes the card it may have listed. An arrival
  // that is on its way goes on: it read the approval of the address on its own
  // and shows it next to the load error.
  watch(approvalListEpoch, () => focus.forget())
  watch(approvalListsCleared, () => focus.drop())
  // Another account under a mounted inbox: its lists were cleared just now, and
  // nothing says yet what waits for it. Declared after the watchers above, which
  // run first and would otherwise take this arrival for one to drop.
  watch(
    () => auth.user?.id,
    (id) => {
      if (id != null) void focus.open()
    }
  )

  const rows = computed(() =>
    inboxRows(tab.value, store.pending, store.decided, focus.focused.value, taskFilter.value)
  )

  return {
    focusedApproval: focus.focused,
    linkedReadFailed: focus.linkedReadFailed,
    opening: focus.opening,
    openFocusedApproval: focus.open,
    reloadAfterFailure: focus.retry,
    rows,
  }
}

/**
 * The card of the approval the address names, and the reads that keep it
 * current. Every arrival and every retry takes a number: an answer that
 * belongs to an older one is dropped.
 */
function createFocus(
  tab: Ref<'pending' | 'decided'>,
  store: ReturnType<typeof useApprovalsStore>,
  linkedId: () => number | null
) {
  const focused = ref<Approval | null>(null)
  /** True while an arrival is on its way: an empty list says nothing yet. */
  const opening = ref(false)
  /**
   * True while the approval the address names could not be read and may still
   * be there. The lists alone may not hold it, so the inbox offers to try again.
   */
  const linkedReadFailed = ref(false)
  let focusRequest = 0
  let statusRequest = 0
  let arrivedAt: number | null = null

  function book(): FocusState {
    return {
      tab,
      focused,
      pending: store.pending,
      decided: store.decided,
      load: (status) => store.load(status),
      openedAt: focusRequest,
      beginRead: () => ++statusRequest,
      isCurrent: (request, openedAt) => request === statusRequest && openedAt === focusRequest,
    }
  }

  async function open(): Promise<void> {
    const request = ++focusRequest
    statusRequest += 1
    focused.value = null
    linkedReadFailed.value = false
    // An arrival before this one says nothing about it, also for the same approval.
    arrivedAt = null
    opening.value = true
    try {
      await arrive({
        id: linkedId(),
        book,
        isCurrent: () => request === focusRequest,
        openedItsTab: (id) => {
          arrivedAt = id
        },
        readFailed: (error) => {
          linkedReadFailed.value = !isGone(error)
        },
      })
    } finally {
      if (request === focusRequest) opening.value = false
    }
  }

  async function retry(): Promise<void> {
    const id = linkedId()
    if (id === null) {
      await store.load(tab.value)
    } else if (arrivedAt !== id) {
      await open()
    } else {
      const request = ++focusRequest
      statusRequest += 1
      opening.value = false
      linkedReadFailed.value = false
      const failed = await reloadOnTheOpenTab(id, book, () => request === focusRequest)
      if (request === focusRequest) linkedReadFailed.value = failed
    }
  }

  /**
   * A list failed to load: the card goes, and so does a reread of its status.
   * An arrival or a retry that is on its way keeps its number and puts the
   * approval it read back, so a link stays readable while the list is down.
   */
  function forget(): void {
    statusRequest += 1
    focused.value = null
  }

  /** The lists were cleared for another account: the card and every read on its way go. */
  function drop(): void {
    focusRequest += 1
    forget()
    opening.value = false
  }

  function adoptFresher(): void {
    focused.value = adoptListed(focused.value, store.pending, store.decided)
  }

  return { focused, opening, linkedReadFailed, open, retry, forget, drop, book, adoptFresher }
}

interface Arrival {
  /** The approval the address names, if it names one. */
  id: number | null
  book: () => FocusState
  isCurrent: () => boolean
  /** The tab the approval belongs to is open: a retry from here keeps the tab. */
  openedItsTab: (id: number) => void
  readFailed: (error: unknown) => void
}

/** Open the inbox on the approval of the address, or on the waiting list without one. */
async function arrive(arrival: Arrival): Promise<void> {
  const { tab, focused, load } = arrival.book()
  if (arrival.id === null) {
    tab.value = 'pending'
    await load('pending')
    return
  }
  try {
    const approval = await approvalsApi.get(arrival.id)
    if (!arrival.isCurrent()) return
    tab.value = approval.status === 'pending' ? 'pending' : 'decided'
    arrival.openedItsTab(arrival.id)
    await load(tab.value)
    if (!arrival.isCurrent()) return
    const state = arrival.book()
    const source = tab.value === 'pending' ? state.pending : state.decided
    focused.value = preferFresh(
      source.find((row) => row.id === approval.id),
      approval
    )
    await rereadIfDecidedElsewhere(state)
  } catch (error) {
    if (!arrival.isCurrent()) return
    focused.value = null
    arrival.readFailed(error)
    await load(tab.value)
  }
}

/** The approval is not there for this account: asking again would not bring it. */
function isGone(error: unknown): boolean {
  return error instanceof ApiError && (error.status === 403 || error.status === 404)
}

/**
 * Try again after a failed load: the list of the open tab is loaded again.
 *
 * A failed load also dropped the card of the approval the address names, and
 * the list alone may not hold it, so that approval is read again. Its card
 * shows on the tab it belongs to, also when the list fails once more. The tab
 * stays where the person put it: only
 * an arrival that never got as far as opening the approval's own tab
 * (`arrivedAt`) is done again as a whole.
 *
 * The approval and the list are read side by side, so another session can
 * decide it between the two answers. The card is put back after the list
 * watchers ran, so it is checked against the lists here, as an arrival does.
 *
 * Returns true when the approval could not be read and may still be there:
 * the list that loaded may not hold it, so the retry must stay on offer.
 */
async function reloadOnTheOpenTab(
  id: number,
  book: () => FocusState,
  isCurrent: () => boolean
): Promise<boolean> {
  const before = book()
  let readFailed = false
  const [approval] = await Promise.all([
    approvalsApi.get(id).catch((error: unknown) => {
      readFailed = !isGone(error)
      return null
    }),
    before.load(before.tab.value),
  ])
  if (!isCurrent()) return false
  if (approval === null) return readFailed
  const state: FocusState = { ...book(), keepTab: true }
  const source = approval.status === 'pending' ? state.pending : state.decided
  state.focused.value = preferFresh(
    source.find((row) => row.id === approval.id),
    approval
  )
  await rereadIfDecidedElsewhere(state)
  return false
}

interface FocusState {
  tab: Ref<'pending' | 'decided'>
  focused: Ref<Approval | null>
  pending: Approval[]
  decided: Approval[]
  load: (status: 'pending' | 'decided') => Promise<void>
  openedAt: number
  beginRead: () => number
  isCurrent: (request: number, openedAt: number) => boolean
  /** A retry: the card follows the approval, the tab stays where the person put it. */
  keepTab?: boolean
}

async function rereadIfStillUnsettled(state: FocusState): Promise<void> {
  const focused = state.focused.value
  const listed = newerDecidedCopy(focused, state.decided)
  if (listed) {
    state.focused.value = listed
    return
  }
  if (focused === null || !approvedAndMissing(focused, state.decided)) return
  const request = state.beginRead()
  const again = await readChangedStatus(focused)
  if (again === undefined || !state.isCurrent(request, state.openedAt)) return
  if (state.focused.value?.id !== again.id) return
  state.focused.value = keepTerminal(state.focused.value, again)
}

async function rereadIfDecidedElsewhere(state: FocusState): Promise<void> {
  const known = decidedCopyOfPending(state.focused.value, state.pending, state.decided)
  if (known === 'skip') return
  if (known !== 'fetch') {
    state.focused.value = known
    await followToDecided(state, known)
    return
  }
  const focused = state.focused.value
  if (focused === null) return
  const request = state.beginRead()
  let again: Approval
  try {
    again = await approvalsApi.get(focused.id)
  } catch {
    return
  }
  if (!state.isCurrent(request, state.openedAt)) return
  if (state.focused.value?.id !== again.id || state.focused.value.status !== 'pending') return
  state.focused.value = keepTerminal(state.focused.value, again)
  await followToDecided(state, again)
}

/** A card that turned out decided takes the person to the decided tab, unless they chose the tab. */
async function followToDecided(state: FocusState, approval: Approval): Promise<void> {
  if (approval.status === 'pending' || state.tab.value !== 'pending' || state.keepTab) return
  state.tab.value = 'decided'
  await state.load('decided')
}

const TERMINAL_STATUS = new Set(['executed', 'failed', 'rejected', 'expired'])

function keepTerminal(current: Approval | null, incoming: Approval): Approval {
  if (
    current !== null &&
    current.id === incoming.id &&
    TERMINAL_STATUS.has(current.status) &&
    !TERMINAL_STATUS.has(incoming.status)
  ) {
    return current
  }
  return incoming
}

function positiveQueryId(raw: unknown): number | null {
  if (typeof raw !== 'string' || raw === '') return null
  const id = Number(raw)
  return Number.isInteger(id) && id > 0 ? id : null
}

function numericQueryId(raw: unknown): number | null {
  if (typeof raw !== 'string' || raw === '') return null
  const id = Number(raw)
  return Number.isFinite(id) ? id : null
}

function adoptListed(
  focused: Approval | null,
  pending: Approval[],
  decided: Approval[]
): Approval | null {
  if (focused === null) return null
  const decidedRow = decided.find((row) => row.id === focused.id)
  if (decidedRow && statusRank(decidedRow.status) > statusRank(focused.status)) {
    return decidedRow
  }
  const source = focused.status === 'pending' ? pending : decided
  const here = source.find((row) => row.id === focused.id)
  if (here && statusRank(here.status) >= statusRank(focused.status)) return here
  return focused
}

function preferFresh(listed: Approval | undefined, fetched: Approval): Approval {
  if (!listed || statusRank(listed.status) < statusRank(fetched.status)) return fetched
  return listed
}

function statusRank(status: string): number {
  if (status === 'pending') return 0
  if (TERMINAL_STATUS.has(status)) return 2
  return 1
}

function newerDecidedCopy(focused: Approval | null, decided: Approval[]): Approval | undefined {
  if (focused === null || focused.status !== 'approved') return undefined
  const listed = decided.find((row) => row.id === focused.id)
  if (listed && listed.status !== focused.status) return listed
  return undefined
}

function approvedAndMissing(focused: Approval | null, decided: Approval[]): boolean {
  return (
    focused !== null &&
    focused.status === 'approved' &&
    !decided.some((row) => row.id === focused.id)
  )
}

async function readChangedStatus(focused: Approval): Promise<Approval | undefined> {
  try {
    const again = await approvalsApi.get(focused.id)
    return again.status === focused.status ? undefined : again
  } catch {
    return undefined
  }
}

function decidedCopyOfPending(
  focused: Approval | null,
  pending: Approval[],
  decided: Approval[]
): Approval | 'fetch' | 'skip' {
  if (focused === null || focused.status !== 'pending') return 'skip'
  if (pending.some((row) => row.id === focused.id)) return 'skip'
  const decidedRow = decided.find((row) => row.id === focused.id)
  if (decidedRow && decidedRow.status !== 'pending') return decidedRow
  return 'fetch'
}

export function inboxRows(
  tab: 'pending' | 'decided',
  pending: Approval[],
  decided: Approval[],
  focused: Approval | null,
  taskId: number | null
): Approval[] {
  const source = tab === 'pending' ? pending : decided
  const stored = focused ? source.find((row) => row.id === focused.id) : undefined
  const focusedWins =
    focused !== null &&
    stored !== undefined &&
    statusRank(focused.status) > statusRank(stored.status)
  const stalePending =
    tab === 'pending' &&
    focused !== null &&
    focused.status !== 'pending' &&
    stored?.status === 'pending'
  const withoutStale =
    focused !== null && (focusedWins || stalePending)
      ? source.filter((row) => row.id !== focused.id)
      : source
  const head = focusedWins || stalePending ? focused : (stored ?? focused)
  const visible = withoutStale
  const onThisTab =
    head !== null && head !== undefined && (tab === 'pending') === (head.status === 'pending')
  const list = onThisTab ? [head, ...visible.filter((row) => row.id !== head.id)] : visible
  if (taskId === null) return list
  return list.filter((row) => row.requestedBy.taskId === taskId)
}
