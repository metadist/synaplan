import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { useAuthStore } from '@/stores/auth'
import { useChatRunsStore } from '@/stores/chatRuns'
import type { ChatRunView } from '@/services/api/chatRunApi'
import { ApiError } from '@/services/api/httpClient'

const member = vi.hoisted(() => ({
  fetchChatRuns: vi.fn(),
  fetchChatRun: vi.fn(),
  fetchChatRunEvents: vi.fn(),
  fetchChatRunMarks: vi.fn(),
  fetchChatRunSteps: vi.fn(),
  stopChatRun: vi.fn(),
  continueChatRun: vi.fn(),
  answerChatRun: vi.fn(),
}))
vi.mock('@/services/api/chatRunApi', () => member)

const guestApi = vi.hoisted(() => ({
  fetchGuestRuns: vi.fn(),
  fetchGuestRun: vi.fn(),
  fetchGuestRunEvents: vi.fn(),
  fetchGuestRunSteps: vi.fn(),
  stopGuestRun: vi.fn(),
  answerGuestRun: vi.fn(),
  continueGuestRun: vi.fn(),
}))
vi.mock('@/services/api/guestRunApi', () => guestApi)

const guest = vi.hoisted(() => ({
  sessionId: null as string | null,
  chatId: null as number | null,
  remainingMessages: 3,
  maxMessages: 5,
  limitReached: false,
  loadMessages: vi.fn(async () => [{ id: 42 }]),
  updateCount: vi.fn(),
}))
vi.mock('@/stores/guest', () => ({ useGuestStore: () => guest }))

const history = vi.hoisted(() => ({
  loadMessages: vi.fn(async () => undefined),
  hasLiveStream: vi.fn(() => false),
  messages: [] as unknown[],
}))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => history }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => ({ activeChatId: null }) }))
vi.mock('@/utils/messageMapper', () => ({
  mapApiMessageRow: (row: { id: number }) => ({ id: `stored-${row.id}` }),
}))

const RUN = '01M9CQHZ8TTZT4GDPKQEQMQR78'
const SESSION = 'a1b2c3d4-e5f6-4890-abcd-ef1234567890'

function view(over: Partial<ChatRunView> = {}): ChatRunView {
  return {
    id: RUN,
    chatId: 9,
    messageId: 42,
    status: 'running',
    waitReason: null,
    reason: null,
    steps: 2,
    startedAt: 1_800_000_000,
    finishedAt: null,
    continuable: false,
    stopping: false,
    questions: null,
    ...over,
  }
}

beforeEach(() => {
  vi.useRealTimers()
  for (const mock of [...Object.values(member), ...Object.values(guestApi)]) mock.mockReset()
  guest.sessionId = SESSION
  guest.chatId = 9
  guest.remainingMessages = 3
  guest.limitReached = false
  guest.updateCount.mockReset()
  guest.loadMessages.mockClear()
  history.loadMessages.mockClear()
  history.messages = []
  setActivePinia(createPinia())
})

describe('chat runs of a guest', () => {
  it('reads the runs of the guest chat through the guest session', async () => {
    guestApi.fetchGuestRuns.mockResolvedValue([view()])
    const runs = useChatRunsStore()

    await runs.openChat(9)

    expect(guestApi.fetchGuestRuns).toHaveBeenCalledWith(SESSION)
    expect(member.fetchChatRuns).not.toHaveBeenCalled()
    expect(runs.forMessage('local', 42)?.id).toBe(RUN)
    expect(runs.workingIn(9)?.id).toBe(RUN)
  })

  it('follows a run to its end and reads the guest chat again, never the member chat', async () => {
    vi.useFakeTimers()
    guestApi.fetchGuestRuns.mockResolvedValue([view()])
    guestApi.fetchGuestRunEvents.mockResolvedValue({
      status: 'completed',
      events: [{ seq: 1, event: 'run.ended', data: { status: 'completed' } }],
    })
    guestApi.fetchGuestRun.mockResolvedValue(view({ status: 'completed' }))
    const runs = useChatRunsStore()
    await runs.openChat(9)

    runs.follow(RUN)
    await vi.advanceTimersByTimeAsync(0)

    expect(guestApi.fetchGuestRunEvents).toHaveBeenCalledWith(SESSION, RUN, 0)
    expect(guest.loadMessages).toHaveBeenCalled()
    expect(history.messages).toEqual([{ id: 'stored-42' }])
    expect(history.loadMessages).not.toHaveBeenCalled()
    expect(member.fetchChatRunEvents).not.toHaveBeenCalled()
  })

  it('stops and answers through the guest session', async () => {
    guestApi.fetchGuestRuns.mockResolvedValue([view()])
    guestApi.stopGuestRun.mockResolvedValue({ status: 'running', stopping: true })
    const runs = useChatRunsStore()
    await runs.openChat(9)

    await runs.stop(RUN)

    expect(guestApi.stopGuestRun).toHaveBeenCalledWith(SESSION, RUN)
    expect(member.stopChatRun).not.toHaveBeenCalled()
  })

  it('counts Keep going as one free message', async () => {
    guestApi.fetchGuestRuns.mockResolvedValue([view({ status: 'stopped', continuable: true })])
    guestApi.continueGuestRun.mockResolvedValue(
      view({ id: '01M9CQHZ8TTZT4GDPKQEQMQR79', status: 'running' })
    )
    const runs = useChatRunsStore()
    await runs.openChat(9)

    await runs.keepGoing(RUN)

    expect(guestApi.continueGuestRun).toHaveBeenCalledWith(SESSION, RUN)
    expect(guest.updateCount).toHaveBeenCalledWith(2, 5, false)
  })

  it('marks the free messages used up when the server says so', async () => {
    guestApi.fetchGuestRuns.mockResolvedValue([view({ status: 'stopped', continuable: true })])
    guestApi.continueGuestRun.mockRejectedValue(new ApiError(429, 'used up', 'GUEST_TRIAL_USED_UP'))
    const runs = useChatRunsStore()
    await runs.openChat(9)

    await expect(runs.keepGoing(RUN)).rejects.toBeInstanceOf(ApiError)

    expect(guest.updateCount).toHaveBeenCalledWith(0, 5, true)
  })

  it('keeps the free messages when a rate limit in front of the app answers 429', async () => {
    guestApi.fetchGuestRuns.mockResolvedValue([view({ status: 'stopped', continuable: true })])
    guestApi.continueGuestRun.mockRejectedValue(new ApiError(429, 'Too Many Requests'))
    const runs = useChatRunsStore()
    await runs.openChat(9)

    await expect(runs.keepGoing(RUN)).rejects.toBeInstanceOf(ApiError)

    expect(guest.updateCount).not.toHaveBeenCalled()
  })

  it('a member with a guest session left in the browser reads only the member routes', async () => {
    useAuthStore().user = { id: 1 } as never
    member.fetchChatRuns.mockResolvedValue([])
    const runs = useChatRunsStore()

    await runs.openChat(9)

    expect(member.fetchChatRuns).toHaveBeenCalledWith(9)
    expect(guestApi.fetchGuestRuns).not.toHaveBeenCalled()
  })

  it('asks nothing for a visitor without a guest session', async () => {
    guest.sessionId = null
    const runs = useChatRunsStore()

    await runs.openChat(9)

    expect(guestApi.fetchGuestRuns).not.toHaveBeenCalled()
    expect(member.fetchChatRuns).not.toHaveBeenCalled()
  })
})
