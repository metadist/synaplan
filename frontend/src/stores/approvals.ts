import { defineStore } from 'pinia'
import { computed, ref, watch } from 'vue'
import { approvalsApi, type Approval } from '@/services/api/approvalsApi'
import { isApprovalsEnabled } from '@/composables/useApprovalsFeature'
import { useAuthStore } from '@/stores/auth'
import { useRealtimeStore } from '@/stores/realtime'
import { getConfigSync } from '@/services/api/httpClient'
import type { RealtimeRuntimeConfig } from '@/services/realtime/types'

function isRealtimeEnabled(): boolean {
  const cfg = (getConfigSync() as { realtime?: Partial<RealtimeRuntimeConfig> }).realtime
  return cfg?.enabled ?? false
}

/** Published by the backend after a chat approval appends its thread follow-up (Q1). */
export const APPROVAL_CHAT_CONTINUED_EVENT = 'approval.chat_continued'

export interface ChatContinuation {
  approvalId: number
  chatId: number
  outcome: string
}

/** Non-realtime fallback cadence + bound for waitForOutcome. */
export const APPROVAL_OUTCOME_POLL_INTERVAL_MS = 1500
export const APPROVAL_OUTCOME_TIMEOUT_MS = 30_000

const TERMINAL_APPROVAL_STATUSES = new Set(['executed', 'failed', 'rejected'])

export function parseChatContinuation(data: unknown): ChatContinuation | null {
  if (typeof data !== 'object' || data === null) {
    return null
  }
  const { approvalId, chatId, outcome } = data as Record<string, unknown>
  if (typeof approvalId !== 'number' || typeof chatId !== 'number' || typeof outcome !== 'string') {
    return null
  }
  return { approvalId, chatId, outcome }
}

/**
 * Bumps when a list reload fails and when the lists are cleared for another
 * account. A mounted inbox then drops the card it still holds: nobody can say
 * that it is still current.
 */
export const approvalListEpoch = ref(0)

/**
 * Bumps only when the lists are cleared for another account. A mounted inbox
 * then also ignores every read that is still on its way: it belongs to the
 * account before. A failed reload does not bump it. The approval an address
 * names is read on its own, and it is shown also when its list did not load.
 */
export const approvalListsCleared = ref(0)

type ApprovalListStatus = 'pending' | 'decided'

interface ApprovalListState {
  pending: { value: Approval[] }
  decided: { value: Approval[] }
  pendingCount: { value: number }
  loading: { value: boolean }
  /** True per list while its last load failed: an empty list then says nothing. */
  loadFailed: { value: Record<ApprovalListStatus, boolean> }
  loads: Record<ApprovalListStatus, number>
  /**
   * The waiting approvals the count already includes. Kept apart from the
   * rows: a failed load drops the rows and keeps the count, and the same
   * approval must not be counted again when a chat stream names it once more.
   */
  counted: Set<number>
  /**
   * False while the count includes approvals `counted` cannot name: the
   * waiting list is longer than the page that was loaded, or a load of the
   * other list brought a different count without the rows it counts.
   */
  countedAll: boolean
  /**
   * Streamed approvals that arrived while `countedAll` was false: the count
   * may include them already, or not. The next load of the waiting list says.
   */
  unsure: Set<number>
  /** How often the lists were cleared: an answer from before belongs to the account before. */
  clears: number
}

/** Nothing is known any more, and an answer still on its way is ignored. */
function clearApprovalLists(state: ApprovalListState): void {
  state.loads.pending += 1
  state.loads.decided += 1
  state.pending.value = []
  state.decided.value = []
  state.pendingCount.value = 0
  state.counted.clear()
  state.countedAll = true
  state.unsure.clear()
  state.loading.value = false
  state.loadFailed.value = { pending: false, decided: false }
  state.clears += 1
  approvalListEpoch.value += 1
  approvalListsCleared.value += 1
}

/** What a load of the waiting list says: its rows, and which approvals the count includes. */
function applyPendingList(
  state: ApprovalListState,
  data: { pendingCount: number; approvals: Approval[] }
): void {
  state.pendingCount.value = data.pendingCount
  state.pending.value = data.approvals
  state.counted.clear()
  data.approvals.forEach((row) => state.counted.add(row.id))
  state.countedAll = data.approvals.length >= data.pendingCount
  state.unsure.clear()
}

/**
 * A waiting approval from a chat stream: shown once and counted once.
 *
 * While the count includes approvals nobody can name here, this one may be
 * among them. It is then neither added nor asked for: whoever adds it reloads
 * the waiting list right after (`useChatApprovals.ingestRequired`), and that
 * one load says. Should it fail, `countUnsure` adds the approval.
 */
function addStreamedApproval(state: ApprovalListState, approval: Approval): void {
  if (!state.pending.value.some((row) => row.id === approval.id)) {
    state.pending.value = [approval, ...state.pending.value]
  }
  if (state.counted.has(approval.id)) return
  state.counted.add(approval.id)
  if (state.countedAll) state.pendingCount.value += 1
  else state.unsure.add(approval.id)
}

/**
 * The load that would have said failed. One too many on the badge is the
 * smaller mistake: a waiting approval that is not counted is not looked for.
 */
function countUnsure(state: ApprovalListState): void {
  state.pendingCount.value += state.unsure.size
  state.unsure.clear()
}

/**
 * An answered approval leaves the waiting list and the count. One the count
 * was never known to include leaves the count as it is.
 */
function dropAnsweredApproval(state: ApprovalListState, id: number): void {
  state.pending.value = state.pending.value.filter((row) => row.id !== id)
  state.counted.delete(id)
  if (state.unsure.delete(id)) return
  state.pendingCount.value = Math.max(0, state.pendingCount.value - 1)
}

/**
 * Approve or reject, then take the approval off the list and the count. An
 * answer that comes back after the lists were cleared finds another account's
 * lists: the approval is not on them, and their count never included it.
 */
async function answerAndDrop(
  state: ApprovalListState,
  id: number,
  send: () => Promise<unknown>
): Promise<void> {
  const clears = state.clears
  await send()
  if (clears === state.clears) dropAnsweredApproval(state, id)
}

function markLoad(state: ApprovalListState, status: ApprovalListStatus, failed: boolean): void {
  if (state.loadFailed.value[status] !== failed) {
    state.loadFailed.value = { ...state.loadFailed.value, [status]: failed }
  }
}

async function loadApprovalList(
  status: ApprovalListStatus,
  state: ApprovalListState
): Promise<void> {
  const { pending, decided, pendingCount, loading, loads } = state
  if (!isApprovalsEnabled()) {
    clearApprovalLists(state)
    return
  }
  loading.value = true
  const request = ++loads[status]
  const unsureBefore = [...state.unsure]
  try {
    const data = await approvalsApi.list(status)
    if (loads[status] !== request) return
    if (status === 'pending') {
      applyPendingList(state, data)
    } else {
      decided.value = data.approvals
      // The count came without the rows it counts.
      if (data.pendingCount !== pendingCount.value) state.countedAll = false
      pendingCount.value = data.pendingCount
      // It includes what a stream named before the request. Only an approval
      // that came while the request was on its way is still open.
      unsureBefore.forEach((id) => state.unsure.delete(id))
    }
    markLoad(state, status, false)
  } catch {
    if (loads[status] !== request) return
    approvalListEpoch.value += 1
    // The rows are dropped, because nobody can say they are still current.
    // The count stays: a failed load does not say that nothing is waiting.
    if (status === 'pending') {
      pending.value = []
      countUnsure(state)
    } else {
      decided.value = []
    }
    markLoad(state, status, true)
  } finally {
    if (loads[status] === request) loading.value = false
  }
}

/**
 * Non-realtime fallback: poll the decided list until the approval reaches
 * a terminal state. Resolves null on timeout — callers reload anyway
 * (cheap, idempotent, covers slow-worker races).
 */
function waitForOutcome(
  id: number,
  opts?: { timeoutMs?: number; intervalMs?: number }
): Promise<Approval | null> {
  const timeoutMs = opts?.timeoutMs ?? APPROVAL_OUTCOME_TIMEOUT_MS
  const intervalMs = opts?.intervalMs ?? APPROVAL_OUTCOME_POLL_INTERVAL_MS
  return new Promise<Approval | null>((resolve) => {
    let settled = false
    const done = (value: Approval | null): void => {
      if (settled) {
        return
      }
      settled = true
      clearInterval(timer)
      clearTimeout(killer)
      resolve(value)
    }
    const check = async (): Promise<void> => {
      try {
        const data = await approvalsApi.list('decided')
        const found = data.approvals.find((row) => row.id === id)
        if (found && TERMINAL_APPROVAL_STATUSES.has(found.status)) {
          done(found)
        }
      } catch {
        // Transient — the next tick retries; the timeout still bounds the wait.
      }
    }
    const timer = setInterval(() => void check(), intervalMs)
    const killer = setTimeout(() => done(null), timeoutMs)
    void check()
  })
}

/** Who wants to hear that a chat went on after an approval, and the event that tells them. */
function createContinuationListeners() {
  const listeners = new Set<(continuation: ChatContinuation) => void>()

  function onChatContinued(listener: (continuation: ChatContinuation) => void): () => void {
    listeners.add(listener)
    return () => {
      listeners.delete(listener)
    }
  }

  function ingestContinuationEvent(data: unknown): void {
    const continuation = parseChatContinuation(data)
    if (!continuation) {
      return
    }
    listeners.forEach((listener) => listener(continuation))
  }

  return { onChatContinued, ingestContinuationEvent }
}

export const useApprovalsStore = defineStore('approvals', () => {
  const pending = ref<Approval[]>([])
  const decided = ref<Approval[]>([])
  const pendingCount = ref(0)
  const loading = ref(false)
  const loadFailed = ref<Record<ApprovalListStatus, boolean>>({ pending: false, decided: false })
  let handle: { unsubscribe: () => void } | null = null
  const subscribedUserId = ref<number | null>(null)
  const { onChatContinued, ingestContinuationEvent } = createContinuationListeners()
  const lists: ApprovalListState = {
    pending,
    decided,
    pendingCount,
    loading,
    loadFailed,
    loads: { pending: 0, decided: 0 },
    counted: new Set<number>(),
    countedAll: true,
    unsure: new Set<number>(),
    clears: 0,
  }

  const hasPending = computed(() => pendingCount.value > 0)

  async function load(status: ApprovalListStatus = 'pending'): Promise<void> {
    await loadApprovalList(status, lists)
  }

  const reset = (): void => clearApprovalLists(lists)

  // Another account must not start from the lists, the count or the errors of
  // the one before it: the badge keeps its last count when a load fails. At
  // once, so that the first load of the new account is not taken for an old one.
  watch(() => useAuthStore().user?.id, reset, { flush: 'sync' })

  const addFromStream = (approval: Approval): void => addStreamedApproval(lists, approval)

  async function approve(id: number, alwaysAllow = false, assistantKey?: string): Promise<void> {
    await answerAndDrop(lists, id, () => approvalsApi.approve(id, alwaysAllow, assistantKey))
  }

  async function reject(id: number, reason?: string): Promise<void> {
    await answerAndDrop(lists, id, () => approvalsApi.reject(id, reason))
  }

  async function subscribe(userId: number | null | undefined): Promise<void> {
    if (!isApprovalsEnabled() || !isRealtimeEnabled() || userId == null || userId <= 0) {
      return
    }
    if (subscribedUserId.value === userId) {
      return
    }
    unsubscribe()
    subscribedUserId.value = userId
    try {
      handle = await useRealtimeStore()
        .getOrCreateClient()
        .subscribe(`user:${userId}`, {
          onPublication: (envelope) => {
            if (envelope.type === 'approval.pending' || envelope.type === 'approval.decided') {
              void load('pending')
            } else if (envelope.type === 'approval.executed' && decided.value.length > 0) {
              void load('decided')
            } else if (envelope.type === APPROVAL_CHAT_CONTINUED_EVENT) {
              ingestContinuationEvent(envelope.data)
            }
          },
        })
    } catch {
      subscribedUserId.value = null
    }
  }

  function unsubscribe(): void {
    handle?.unsubscribe()
    handle = null
    subscribedUserId.value = null
  }

  return {
    pending,
    decided,
    pendingCount,
    loading,
    loadFailed,
    hasPending,
    load,
    reset,
    addFromStream,
    approve,
    reject,
    onChatContinued,
    ingestContinuationEvent,
    waitForOutcome,
    subscribe,
    unsubscribe,
  }
})
