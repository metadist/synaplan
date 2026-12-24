import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'

const enabled = { value: true }
vi.mock('@/composables/useApprovalsFeature', () => ({
  isApprovalsEnabled: () => enabled.value,
}))

const { mockList, mockApprove, mockReject } = vi.hoisted(() => ({
  mockList: vi.fn(),
  mockApprove: vi.fn(),
  mockReject: vi.fn(),
}))

vi.mock('@/services/api/approvalsApi', () => ({
  approvalsApi: {
    list: mockList,
    approve: mockApprove,
    reject: mockReject,
    getNotifyMode: vi.fn(),
    setNotifyMode: vi.fn(),
  },
}))

vi.mock('@/services/api/httpClient', () => ({
  getConfigSync: () => ({ realtime: { enabled: false } }),
}))

const auth = vi.hoisted(() => ({ store: { user: null as { id: number } | null } }))
vi.mock('@/stores/auth', async () => {
  const { reactive } = await import('vue')
  auth.store = reactive(auth.store)
  return { useAuthStore: () => auth.store }
})

import { approvalListEpoch, useApprovalsStore, parseChatContinuation } from '@/stores/approvals'

const row = {
  id: 8,
  tool: 'mcp:1:create',
  preview: 'Create ticket in Helpdesk',
  status: 'pending',
  expiresAt: 1,
  created: 1,
  requestedBy: { kind: 'chat' as const },
  sideEffect: 'write' as const,
  canAlwaysAllow: true,
  canDecide: true,
}

describe('approvals store', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    enabled.value = true
    auth.store.user = { id: 1 }
    mockList.mockResolvedValue({ pendingCount: 1, approvals: [row] })
    mockApprove.mockResolvedValue(row)
    mockReject.mockResolvedValue(row)
  })

  it('stays empty when the flag is off', async () => {
    enabled.value = false
    const store = useApprovalsStore()
    await store.load('pending')
    expect(mockList).not.toHaveBeenCalled()
    expect(store.pending).toEqual([])
    expect(store.pendingCount).toBe(0)
  })

  it('loads pending cards and drops them after approve', async () => {
    const store = useApprovalsStore()
    await store.load('pending')
    expect(store.pending).toHaveLength(1)
    expect(store.pendingCount).toBe(1)
    await store.approve(8)
    expect(mockApprove).toHaveBeenCalledWith(8, false, undefined)
    expect(store.pending).toEqual([])
    expect(store.pendingCount).toBe(0)
  })

  it('ignores an older decided list that arrives after a newer one', async () => {
    const approved = { ...row, status: 'approved', preview: 'Approved and waiting' }
    const executed = { ...row, status: 'executed', preview: 'Now executed' }
    let releaseOlder: (value: { pendingCount: number; approvals: (typeof row)[] }) => void = () =>
      undefined
    let calls = 0
    mockList.mockImplementation(() => {
      calls += 1
      if (calls === 1) {
        return new Promise((resolve) => {
          releaseOlder = resolve
        })
      }
      return Promise.resolve({ pendingCount: 0, approvals: [executed] })
    })
    const store = useApprovalsStore()
    const older = store.load('decided')
    const newer = store.load('decided')
    await newer
    expect(store.decided[0]?.status).toBe('executed')
    releaseOlder({ pendingCount: 0, approvals: [approved] })
    await older
    expect(store.decided[0]?.status).toBe('executed')
    expect(store.decided[0]?.preview).toBe('Now executed')
  })

  it('clears decided rows when the reload fails', async () => {
    mockList.mockResolvedValueOnce({ pendingCount: 0, approvals: [row] })
    const store = useApprovalsStore()
    await store.load('decided')
    expect(store.decided).toHaveLength(1)
    mockList.mockRejectedValueOnce(new Error('down'))
    await store.load('decided')
    expect(store.decided).toEqual([])
  })

  it('keeps an error after a rejected load and clears it after a successful one', async () => {
    const store = useApprovalsStore()
    mockList.mockRejectedValueOnce(new Error('down'))
    await store.load('pending')
    expect(store.loadFailed).toEqual({ pending: true, decided: false })
    expect(store.pending).toEqual([])
    expect(store.loading).toBe(false)

    await store.load('pending')
    expect(store.loadFailed).toEqual({ pending: false, decided: false })
    expect(store.pending).toHaveLength(1)
  })

  it('keeps the error of one list when the other one loads', async () => {
    const store = useApprovalsStore()
    mockList.mockRejectedValueOnce(new Error('down'))
    await store.load('decided')
    await store.load('pending')
    expect(store.loadFailed).toEqual({ pending: false, decided: true })
  })

  it('keeps the last known count when a reload fails', async () => {
    const store = useApprovalsStore()
    await store.load('pending')
    expect(store.pendingCount).toBe(1)
    mockList.mockRejectedValueOnce(new Error('down'))
    await store.load('pending')
    expect(store.pending).toEqual([])
    expect(store.pendingCount).toBe(1)
    expect(store.hasPending).toBe(true)
  })

  it('ignores the failure of an older load that a newer one overtook', async () => {
    let failOlder: (reason: Error) => void = () => undefined
    mockList.mockImplementationOnce(
      () =>
        new Promise((_resolve, reject) => {
          failOlder = reject
        })
    )
    const store = useApprovalsStore()
    const older = store.load('pending')
    await store.load('pending')
    failOlder(new Error('down'))
    await older
    expect(store.loadFailed.pending).toBe(false)
    expect(store.pending).toHaveLength(1)
  })

  it('forgets the errors when the flag is off', async () => {
    const store = useApprovalsStore()
    mockList.mockRejectedValueOnce(new Error('down'))
    await store.load('pending')
    enabled.value = false
    await store.load('pending')
    expect(store.loadFailed).toEqual({ pending: false, decided: false })
    expect(store.pendingCount).toBe(0)
  })

  it('counts a stream card once when it comes again after a failed reload', async () => {
    const store = useApprovalsStore()
    await store.load('pending')
    mockList.mockRejectedValueOnce(new Error('down'))
    await store.load('pending')
    expect(store.pending).toEqual([])

    store.addFromStream(row)
    expect(store.pending).toHaveLength(1)
    expect(store.pendingCount).toBe(1)

    await store.approve(row.id)
    expect(store.pendingCount).toBe(0)
    expect(store.hasPending).toBe(false)
  })

  it('counts an approval the failed reload did not know', async () => {
    const store = useApprovalsStore()
    await store.load('pending')
    mockList.mockRejectedValueOnce(new Error('down'))
    await store.load('pending')

    store.addFromStream({ ...row, id: 9 })
    expect(store.pendingCount).toBe(2)
  })

  it('counts a stream card again once a successful load no longer lists it', async () => {
    const store = useApprovalsStore()
    await store.load('pending')
    mockList.mockResolvedValueOnce({ pendingCount: 0, approvals: [] })
    await store.load('pending')

    store.addFromStream(row)
    expect(store.pendingCount).toBe(1)
  })

  it('forgets the lists, the count and the errors on reset', async () => {
    const store = useApprovalsStore()
    await store.load('pending')
    await store.load('decided')
    mockList.mockRejectedValueOnce(new Error('down'))
    await store.load('pending')
    expect(store.pendingCount).toBe(1)

    store.reset()

    expect(store.pending).toEqual([])
    expect(store.decided).toEqual([])
    expect(store.pendingCount).toBe(0)
    expect(store.loadFailed).toEqual({ pending: false, decided: false })
    // The count of the previous account is not what a stream card adds to.
    store.addFromStream(row)
    expect(store.pendingCount).toBe(1)
  })

  it("does not show the previous account's count to the next one", async () => {
    const store = useApprovalsStore()
    await store.load('pending')
    expect(store.pendingCount).toBe(1)

    auth.store.user = { id: 2 }
    expect(store.pending).toEqual([])
    expect(store.pendingCount).toBe(0)

    // The first load of the new account fails: nothing of the old one is kept.
    mockList.mockRejectedValueOnce(new Error('down'))
    await store.load('pending')
    expect(store.pendingCount).toBe(0)
    expect(store.loadFailed.pending).toBe(true)
  })

  it('forgets the lists when the account signs out', async () => {
    const store = useApprovalsStore()
    await store.load('pending')

    auth.store.user = null
    expect(store.pending).toEqual([])
    expect(store.pendingCount).toBe(0)
  })

  it('keeps the lists while the same account stays signed in', async () => {
    const store = useApprovalsStore()
    await store.load('pending')

    auth.store.user = { id: 1 }
    expect(store.pendingCount).toBe(1)
  })

  it('ignores a load that was on its way when the store was reset', async () => {
    let answer: (data: { pendingCount: number; approvals: (typeof row)[] }) => void = () =>
      undefined
    mockList.mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          answer = resolve
        })
    )
    const store = useApprovalsStore()
    const previousAccount = store.load('pending')
    expect(store.loading).toBe(true)

    store.reset()
    expect(store.loading).toBe(false)
    answer({ pendingCount: 4, approvals: [row] })
    await previousAccount

    expect(store.pending).toEqual([])
    expect(store.pendingCount).toBe(0)
  })

  it('leaves an uncertain count to the reload when the waiting list is longer than its page', async () => {
    // 101 wait, the page holds one of them: the streamed approval may be one of the other hundred.
    mockList.mockResolvedValue({ pendingCount: 101, approvals: [row] })
    const store = useApprovalsStore()
    await store.load('pending')

    store.addFromStream({ ...row, id: 500 })

    // Neither added nor asked for: the reload of whoever added it says.
    expect(store.pendingCount).toBe(101)
    expect(mockList).toHaveBeenCalledTimes(1)

    mockList.mockResolvedValueOnce({ pendingCount: 102, approvals: [{ ...row, id: 500 }, row] })
    await store.load('pending')
    expect(store.pendingCount).toBe(102)
  })

  it('does not count a streamed approval again after a load of the other list brought its count', async () => {
    const store = useApprovalsStore()
    await store.load('pending')
    // Approval 9 was asked for elsewhere: the decided list brings its count, not its row.
    mockList.mockResolvedValueOnce({ pendingCount: 2, approvals: [] })
    await store.load('decided')
    expect(store.pendingCount).toBe(2)

    store.addFromStream({ ...row, id: 9 })
    expect(store.pendingCount).toBe(2)

    mockList.mockResolvedValueOnce({ pendingCount: 2, approvals: [{ ...row, id: 9 }, row] })
    await store.load('pending')

    expect(store.pendingCount).toBe(2)
    expect(store.pending.map((item) => item.id)).toEqual([9, 8])
  })

  it('adds a streamed approval to an uncertain count when the reload fails, once', async () => {
    mockList.mockResolvedValueOnce({ pendingCount: 101, approvals: [row] })
    const store = useApprovalsStore()
    await store.load('pending')

    store.addFromStream({ ...row, id: 500 })
    mockList.mockRejectedValueOnce(new Error('down'))
    await store.load('pending')

    // Nobody could say. One too many is the smaller mistake.
    expect(store.pendingCount).toBe(102)
    expect(store.loadFailed.pending).toBe(true)
    expect(store.loading).toBe(false)

    // A second failure and the stream naming it again add nothing.
    mockList.mockRejectedValueOnce(new Error('down'))
    await store.load('pending')
    store.addFromStream({ ...row, id: 500 })
    expect(store.pendingCount).toBe(102)

    mockList.mockResolvedValueOnce({ pendingCount: 101, approvals: [row] })
    await store.load('pending')
    expect(store.pendingCount).toBe(101)
  })

  it('adds it when the reload that overtook an older one fails', async () => {
    mockList.mockResolvedValueOnce({ pendingCount: 101, approvals: [row] })
    const store = useApprovalsStore()
    await store.load('pending')

    let failOlder: (reason: Error) => void = () => {}
    mockList.mockImplementationOnce(
      () =>
        new Promise((_, reject) => {
          failOlder = reject
        })
    )
    const older = store.load('pending')
    store.addFromStream({ ...row, id: 500 })
    mockList.mockRejectedValueOnce(new Error('down'))
    await store.load('pending')
    failOlder(new Error('down'))
    await older

    expect(store.pendingCount).toBe(102)
    expect(store.loading).toBe(false)
  })

  it('leaves an uncertain count alone when the unconfirmed approval is answered', async () => {
    mockList.mockResolvedValueOnce({ pendingCount: 101, approvals: [row] })
    const store = useApprovalsStore()
    await store.load('pending')
    store.addFromStream({ ...row, id: 500 })

    await store.approve(500)

    // The count may never have included it. The failed reload has nothing left to add.
    expect(store.pendingCount).toBe(101)
    mockList.mockRejectedValueOnce(new Error('down'))
    await store.load('pending')
    expect(store.pendingCount).toBe(101)
  })

  it('does not add a streamed approval again once a load of the other list counted it', async () => {
    mockList.mockResolvedValueOnce({ pendingCount: 101, approvals: [row] })
    const store = useApprovalsStore()
    await store.load('pending')
    store.addFromStream({ ...row, id: 500 })

    // Asked for after the stream named it: this count includes approval 500.
    mockList.mockResolvedValueOnce({ pendingCount: 102, approvals: [] })
    await store.load('decided')
    expect(store.pendingCount).toBe(102)

    mockList.mockRejectedValueOnce(new Error('down'))
    await store.load('pending')
    expect(store.pendingCount).toBe(102)

    // Counted now, so its answer takes it off the count.
    await store.approve(500)
    expect(store.pendingCount).toBe(101)
  })

  it('still adds an approval that was streamed while the other list was loading', async () => {
    mockList.mockResolvedValueOnce({ pendingCount: 101, approvals: [row] })
    const store = useApprovalsStore()
    await store.load('pending')

    let answer: (data: { pendingCount: number; approvals: never[] }) => void = () => undefined
    mockList.mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          answer = resolve
        })
    )
    const decided = store.load('decided')
    // The request left before the stream named it: its count may not include it.
    store.addFromStream({ ...row, id: 500 })
    answer({ pendingCount: 101, approvals: [] })
    await decided

    mockList.mockRejectedValueOnce(new Error('down'))
    await store.load('pending')
    expect(store.pendingCount).toBe(102)
  })

  it.each(['approve', 'reject'] as const)(
    'leaves the next account its count when the %s of the account before comes back',
    async (answer) => {
      const store = useApprovalsStore()
      await store.load('pending')
      let finish: () => void = () => undefined
      const send = answer === 'approve' ? mockApprove : mockReject
      send.mockImplementationOnce(
        () =>
          new Promise((resolve) => {
            finish = () => resolve(row)
          })
      )
      const sent = store[answer](8)

      auth.store.user = { id: 2 }
      const theirs = [
        { ...row, id: 20 },
        { ...row, id: 21 },
      ]
      mockList.mockResolvedValueOnce({ pendingCount: 2, approvals: theirs })
      await store.load('pending')
      finish()
      await sent

      expect(store.pendingCount).toBe(2)
      expect(store.pending.map((item) => item.id)).toEqual([20, 21])
    }
  )

  it('tells a mounted inbox when the lists are cleared', () => {
    const store = useApprovalsStore()
    const before = approvalListEpoch.value

    store.reset()

    expect(approvalListEpoch.value).toBe(before + 1)
  })

  it('ignores a duplicate stream card', () => {
    const store = useApprovalsStore()
    store.addFromStream(row)
    store.addFromStream(row)
    expect(store.pending).toHaveLength(1)
    expect(store.pendingCount).toBe(1)
  })

  it('parses chat continuation events and drops malformed ones', () => {
    expect(parseChatContinuation({ approvalId: 42, chatId: 5, outcome: 'executed' })).toEqual({
      approvalId: 42,
      chatId: 5,
      outcome: 'executed',
    })
    expect(parseChatContinuation(null)).toBeNull()
    expect(parseChatContinuation({ approvalId: '42', chatId: 5, outcome: 'executed' })).toBeNull()
    expect(parseChatContinuation({ approvalId: 42, chatId: 5 })).toBeNull()
  })

  it('notifies continuation listeners and honors unsubscribe', () => {
    const store = useApprovalsStore()
    const seen: Array<{ approvalId: number; chatId: number }> = []
    const stop = store.onChatContinued((continuation) => {
      seen.push(continuation)
    })
    store.ingestContinuationEvent({ approvalId: 42, chatId: 5, outcome: 'executed' })
    store.ingestContinuationEvent({ bogus: true })
    expect(seen).toEqual([{ approvalId: 42, chatId: 5, outcome: 'executed' }])
    stop()
    store.ingestContinuationEvent({ approvalId: 43, chatId: 5, outcome: 'executed' })
    expect(seen).toHaveLength(1)
  })

  it('waitForOutcome resolves once the worker reaches a terminal state', async () => {
    const store = useApprovalsStore()
    const approved = { ...row, id: 8, status: 'approved' }
    const executed = { ...row, id: 8, status: 'executed' }
    mockList
      .mockResolvedValueOnce({ pendingCount: 0, approvals: [approved] })
      .mockResolvedValue({ pendingCount: 0, approvals: [executed] })
    const outcome = await store.waitForOutcome(8, { timeoutMs: 1000, intervalMs: 5 })
    expect(mockList).toHaveBeenCalledWith('decided')
    expect(outcome).toEqual(executed)
  })

  it('waitForOutcome resolves null when the outcome never lands', async () => {
    const store = useApprovalsStore()
    mockList.mockResolvedValue({ pendingCount: 0, approvals: [] })
    const outcome = await store.waitForOutcome(8, { timeoutMs: 30, intervalMs: 5 })
    expect(outcome).toBeNull()
  })
})
