import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, reactive } from 'vue'
import { useChatApprovals } from '@/composables/useChatApprovals'
import { ApiError } from '@/services/api/httpClient'
import type { StreamUpdatePayload } from '@/types/chatStream'

const toast = { error: vi.fn(), success: vi.fn() }
let continued: ((c: { chatId: number }) => void) | null = null
const stopListen = vi.fn()
const approvals = reactive({
  pending: [] as unknown[],
  approve: vi.fn(),
  reject: vi.fn(),
  waitForOutcome: vi.fn(),
  addFromStream: vi.fn(),
  load: vi.fn(),
  onChatContinued: (fn: (c: { chatId: number }) => void) => {
    continued = fn
    return stopListen
  },
})
const realtime = reactive({ state: 'connected' })
const chats = reactive({ activeChatId: 7 as number | null })
const history = reactive({ messages: [] as unknown[], loadMessages: vi.fn() })
const runOfMessage = reactive<Record<number, { id: string }>>({})
const flag = { on: true }

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => toast }))
vi.mock('@/composables/useApprovalsFeature', () => ({ isApprovalsEnabled: () => flag.on }))
vi.mock('@/stores/approvals', () => ({ useApprovalsStore: () => approvals }))
vi.mock('@/stores/realtime', () => ({ useRealtimeStore: () => realtime }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => chats }))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => history }))
vi.mock('@/stores/chatRuns', () => ({
  useChatRunsStore: () => ({
    forMessage: (_local: string, stored?: number) => runOfMessage[stored ?? 0] ?? null,
  }),
}))

function setup() {
  let api!: ReturnType<typeof useChatApprovals>
  const wrapper = mount(
    defineComponent({
      setup() {
        api = useChatApprovals()
        return () => null
      },
    })
  )
  return { api, wrapper }
}

function waitingApproval(metadata: Record<string, unknown>): StreamUpdatePayload {
  return {
    status: 'task_update',
    messageId: 42,
    metadata: { state: 'waiting_approval', ...metadata },
  } as unknown as StreamUpdatePayload
}

describe('useChatApprovals', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    history.messages = []
    approvals.pending = []
    for (const id of [11, 21]) delete runOfMessage[id]
    realtime.state = 'connected'
    chats.activeChatId = 7
    flag.on = true
  })

  it('puts the card under the answer that waits, also when its run is read after the approval', () => {
    history.messages = [
      { id: 'u1', role: 'user', backendMessageId: 10 },
      { id: 'a1', role: 'assistant', backendMessageId: 11 },
      { id: 'u2', role: 'user', backendMessageId: 20 },
      { id: 'a2', role: 'assistant', backendMessageId: 21 },
    ]
    const row = { id: 5, requestedBy: { kind: 'chat', chatId: 7, chatRunId: 'run-1' } }
    approvals.pending = [row]

    const { byMessage } = setup().api
    expect([...byMessage.value]).toEqual([['a2', [row]]])
    runOfMessage[21] = { id: 'run-2' }
    runOfMessage[11] = { id: 'run-1' }
    expect([...byMessage.value]).toEqual([['a1', [row]]])
  })

  it('approves, confirms, and leaves the reload to the live event', async () => {
    const { api } = setup()
    await api.approve(3)
    expect(approvals.approve).toHaveBeenCalledWith(3)
    expect(toast.success).toHaveBeenCalledWith('approvals.approvedToast')
    expect(approvals.waitForOutcome).not.toHaveBeenCalled()
  })

  it('reloads the thread itself when the socket is down', async () => {
    realtime.state = 'reconnecting'
    const { api } = setup()
    await api.reject(3, 'no')
    await flushPromises()
    expect(approvals.reject).toHaveBeenCalledWith(3, 'no')
    expect(approvals.waitForOutcome).toHaveBeenCalledWith(3)
    expect(history.loadMessages).toHaveBeenCalledWith(7)
  })

  it('does not reload another chat the person opened while it waited', async () => {
    realtime.state = 'reconnecting'
    approvals.waitForOutcome.mockImplementationOnce(async () => {
      chats.activeChatId = 9
      return null
    })
    const { api } = setup()
    await api.approve(3)
    await flushPromises()
    expect(approvals.waitForOutcome).toHaveBeenCalledWith(3)
    expect(history.loadMessages).not.toHaveBeenCalled()
  })

  it('says so when a decision fails', async () => {
    approvals.approve.mockRejectedValueOnce(new Error('x'))
    const { api } = setup()
    await api.alwaysAllow(3)
    expect(approvals.approve).toHaveBeenCalledWith(3, true)
    expect(toast.error).toHaveBeenCalledWith('approvals.decideFailed')
  })

  it('says that a request is no longer open, not to try again', async () => {
    approvals.approve.mockRejectedValueOnce(new ApiError(404, 'Not found'))
    const { api } = setup()
    await api.approve(3)
    expect(toast.error).toHaveBeenLastCalledWith('approvals.notOpen')
  })

  it('reloads only the open chat when its thread continued elsewhere', () => {
    setup()
    continued?.({ chatId: 8 })
    expect(history.loadMessages).not.toHaveBeenCalled()
    continued?.({ chatId: 7 })
    expect(history.loadMessages).toHaveBeenCalledWith(7)
  })

  it('stops listening when the view leaves', () => {
    const { wrapper } = setup()
    wrapper.unmount()
    expect(stopListen).toHaveBeenCalled()
    continued?.({ chatId: 7 })
    expect(history.loadMessages).not.toHaveBeenCalled()
  })

  it('adds the approval a stream waits for, read-only when the class is unknown', () => {
    const { api } = setup()
    api.ingestRequired(waitingApproval({ approval_id: 5, tool: 'mail', side_effect: 'odd' }))
    expect(approvals.addFromStream).toHaveBeenCalledWith(
      expect.objectContaining({
        id: 5,
        tool: 'mail',
        sideEffect: 'read',
        canAlwaysAllow: false,
        requestedBy: { kind: 'chat', chatId: 7, messageId: 42 },
      })
    )
    expect(approvals.load).toHaveBeenCalledWith('pending')
  })

  it('leaves it to the server whether a streamed approval offers always allow', () => {
    const { api } = setup()
    api.ingestRequired(
      waitingApproval({ approval_id: 6, tool: 'custom:crm', side_effect: 'write' })
    )
    expect(approvals.addFromStream).toHaveBeenCalledWith(
      expect.objectContaining({ id: 6, sideEffect: 'write', canAlwaysAllow: false })
    )
    expect(approvals.load).toHaveBeenCalledWith('pending')
  })

  it('ignores stream approvals when the feature is off or the id is bad', () => {
    const { api } = setup()
    api.ingestRequired(waitingApproval({ approval_id: 0 }))
    flag.on = false
    api.ingestRequired(waitingApproval({ approval_id: 5 }))
    expect(approvals.addFromStream).not.toHaveBeenCalled()
  })
})
