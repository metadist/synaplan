import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { useAuthStore } from '@/stores/auth'
import { useChatRunsStore } from '@/stores/chatRuns'
import type { ChatRunView } from '@/services/api/chatRunApi'
import { ApiError } from '@/services/api/httpClient'

const api = vi.hoisted(() => ({
  fetchChatRuns: vi.fn(),
  fetchChatRun: vi.fn(),
  fetchChatRunEvents: vi.fn(),
  fetchChatRunMarks: vi.fn(),
  fetchChatRunSteps: vi.fn(),
  stopChatRun: vi.fn(),
  continueChatRun: vi.fn(),
  answerChatRun: vi.fn(),
}))
vi.mock('@/services/api/chatRunApi', () => api)

const history = vi.hoisted(() => ({
  loadMessages: vi.fn(async () => undefined),
  hasLiveStream: vi.fn(() => false),
  messages: [] as unknown[],
}))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => history }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => ({ activeChatId: 7 }) }))

const titleRead = vi.hoisted(() => vi.fn(async () => undefined))
vi.mock('@/services/chat/titleAfterRun', () => ({ readTitleAfterRun: titleRead }))

const taximeter = vi.hoisted(() => ({
  active: false,
  seedFromHistory: vi.fn(),
  loadSummary: vi.fn(async () => undefined),
}))
vi.mock('@/stores/usageTaximeter', () => ({ useUsageTaximeterStore: () => taximeter }))

const RUN = '01M9CQHZ8TTZT4GDPKQEQMQR78'

function view(over: Partial<ChatRunView> = {}): ChatRunView {
  return {
    id: RUN,
    chatId: 7,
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

function signIn(): void {
  useAuthStore().user = { id: 1 } as never
}

beforeEach(() => {
  vi.useRealTimers()
  for (const mock of Object.values(api)) mock.mockReset()
  history.loadMessages.mockClear()
  taximeter.active = false
  taximeter.seedFromHistory.mockClear()
  taximeter.loadSummary.mockClear()
  setActivePinia(createPinia())
})

describe('chat runs store', () => {
  it('builds the card of a streaming answer from the stream frames', () => {
    const runs = useChatRunsStore()

    runs.ingestStream('local-1', 7, { run_id: RUN, event: 'run.started', chat_id: 7 })
    runs.ingestStream('local-1', 7, {
      run_id: RUN,
      event: 'plan.updated',
      items: [{ text: 'Search', state: 'in_progress' }],
    })
    runs.ingestStream('local-1', 7, {
      run_id: RUN,
      event: 'tool.result',
      seq: 4,
      tool: 'web_search',
      args: '{"query": "weather"}',
      result: 'Sunny',
      ms: 1200,
    })
    runs.ingestStream('local-1', 7, { run_id: RUN, event: 'thought', seq: 2, ms: 4000, text: '' })

    const card = runs.forMessage('local-1', null)
    expect(card?.plan).toEqual([{ text: 'Search', state: 'in_progress' }])
    expect(card?.trail.map((step) => [step.seq, step.kind])).toEqual([
      [2, 'thought'],
      [4, 'tool'],
    ])
    expect(runs.working.has(7)).toBe(true)
    expect(runs.forMessage('local-2', null)).toBeNull()
  })

  it('ignores a frame without a run id', () => {
    const runs = useChatRunsStore()
    runs.ingestStream('local-1', 7, { event: 'step', step: 1 })
    expect(runs.forMessage('local-1', null)).toBeNull()
  })

  it('gives a stored answer its card back from the runs of the chat', async () => {
    signIn()
    api.fetchChatRuns.mockResolvedValue([view({ status: 'waiting_for_you' })])
    const runs = useChatRunsStore()

    await runs.openChat(7)
    await runs.openChat(7)

    expect(api.fetchChatRuns).toHaveBeenCalledTimes(1)
    expect(runs.forMessage('some-local-id', 42)?.status).toBe('waiting_for_you')
    expect(runs.needsYou.has(7)).toBe(true)
    expect(runs.working.has(7)).toBe(false)
  })

  it('counts a run that makes media as working, not as waiting for its person', async () => {
    signIn()
    api.fetchChatRuns.mockResolvedValue([view({ status: 'waiting_for_you', waitReason: 'media' })])
    const runs = useChatRunsStore()

    await runs.openChat(7)

    expect(runs.forMessage('some-local-id', 42)?.waitReason).toBe('media')
    expect(runs.working.has(7)).toBe(true)
    expect(runs.needsYou.has(7)).toBe(false)
    // Stop stays in reach while the run waits for its film.
    expect(runs.workingIn(7)?.waitReason).toBe('media')
  })

  it('asks nothing for a visitor who is not signed in', async () => {
    const runs = useChatRunsStore()
    await runs.openChat(7)
    runs.watchMarks()
    expect(api.fetchChatRuns).not.toHaveBeenCalled()
    expect(api.fetchChatRunMarks).not.toHaveBeenCalled()
  })

  it('follows a run from its event log until it ends, then reloads the open chat', async () => {
    vi.useFakeTimers()
    signIn()
    api.fetchChatRuns.mockResolvedValue([view()])
    api.fetchChatRunEvents
      .mockResolvedValueOnce({
        status: 'running',
        events: [
          { seq: 1, event: 'run.started', data: { chat_id: 7 } },
          { seq: 2, event: 'plan.updated', data: { items: [{ text: 'Search', state: 'done' }] } },
          { seq: 3, event: 'text.delta', data: { text: 'Looking…' } },
        ],
      })
      .mockResolvedValueOnce({
        status: 'stopped',
        events: [{ seq: 4, event: 'run.ended', data: { status: 'stopped' } }],
      })
    api.fetchChatRun.mockResolvedValue(
      view({ status: 'stopped', steps: 3, finishedAt: 1_800_000_090 })
    )
    const runs = useChatRunsStore()
    await runs.openChat(7)

    runs.follow(RUN)
    runs.follow(RUN)
    await vi.advanceTimersByTimeAsync(0)
    expect(api.fetchChatRunEvents).toHaveBeenLastCalledWith(RUN, 0)
    expect(runs.cards[RUN].plan).toEqual([{ text: 'Search', state: 'done' }])
    expect(runs.cards[RUN].trail).toEqual([
      { kind: 'plan', seq: 2, items: [{ text: 'Search', state: 'done' }] },
    ])
    expect(runs.cards[RUN].trailComplete).toBe(false)

    await vi.advanceTimersByTimeAsync(2000)
    expect(api.fetchChatRunEvents).toHaveBeenLastCalledWith(RUN, 3)
    expect(runs.cards[RUN].status).toBe('stopped')
    expect(runs.cards[RUN].steps).toBe(3)
    expect(runs.cards[RUN].finishedAt).toBe(1_800_000_090_000)
    expect(runs.cards[RUN].trailComplete).toBe(true)
    expect(runs.working.has(7)).toBe(false)
    expect(history.loadMessages).toHaveBeenCalledWith(7, 0, 50, true)
    await vi.dynamicImportSettled()
    expect(titleRead).toHaveBeenCalledWith(7)

    await vi.advanceTimersByTimeAsync(10_000)
    expect(api.fetchChatRunEvents).toHaveBeenCalledTimes(2)
  })

  it.each([true, false])(
    'brings the cost of a run that ended after its stream (display on: %s)',
    async (active) => {
      vi.useFakeTimers()
      signIn()
      taximeter.active = active
      api.fetchChatRuns.mockResolvedValue([view()])
      api.fetchChatRunEvents.mockResolvedValue({
        id: RUN,
        status: 'completed',
        after: 0,
        events: [],
      })
      api.fetchChatRun.mockResolvedValue(view({ status: 'completed', finishedAt: 1_800_000_090 }))
      const runs = useChatRunsStore()
      await runs.openChat(7)

      runs.follow(RUN)
      await vi.advanceTimersByTimeAsync(0)

      expect(history.loadMessages).toHaveBeenCalledWith(7, 0, 50, true)
      expect(taximeter.seedFromHistory).toHaveBeenCalledTimes(active ? 1 : 0)
      expect(taximeter.loadSummary).toHaveBeenCalledTimes(active ? 1 : 0)
      if (active) expect(taximeter.seedFromHistory).toHaveBeenCalledWith(history.messages)
    }
  )

  it('stops reading a run nobody shows any more', async () => {
    vi.useFakeTimers()
    signIn()
    api.fetchChatRuns.mockResolvedValue([view()])
    api.fetchChatRunEvents.mockResolvedValue({ status: 'running', events: [] })
    const runs = useChatRunsStore()
    await runs.openChat(7)

    runs.follow(RUN)
    await vi.advanceTimersByTimeAsync(0)
    runs.unfollow(RUN)
    await vi.advanceTimersByTimeAsync(10_000)

    expect(api.fetchChatRunEvents).toHaveBeenCalledTimes(1)
  })

  it('keeps reading while another view of the same run still shows it', async () => {
    vi.useFakeTimers()
    signIn()
    api.fetchChatRuns.mockResolvedValue([view()])
    api.fetchChatRunEvents.mockResolvedValue({ status: 'waiting_for_you', events: [] })
    const runs = useChatRunsStore()
    await runs.openChat(7)

    // An approval card gives way to the steps row: the new view mounts first.
    runs.follow(RUN)
    await vi.advanceTimersByTimeAsync(0)
    runs.follow(RUN)
    runs.unfollow(RUN)
    await vi.advanceTimersByTimeAsync(5000)
    expect(api.fetchChatRunEvents).toHaveBeenCalledTimes(2)

    runs.unfollow(RUN)
    await vi.advanceTimersByTimeAsync(20_000)
    expect(api.fetchChatRunEvents).toHaveBeenCalledTimes(2)
  })

  it('keeps following after a read that failed', async () => {
    vi.useFakeTimers()
    signIn()
    api.fetchChatRuns.mockResolvedValue([view()])
    api.fetchChatRunEvents
      .mockRejectedValueOnce(new Error('offline'))
      .mockResolvedValue({ status: 'running', events: [] })
    const runs = useChatRunsStore()
    await runs.openChat(7)

    runs.follow(RUN)
    await vi.advanceTimersByTimeAsync(0)
    await vi.advanceTimersByTimeAsync(4000)

    expect(api.fetchChatRunEvents).toHaveBeenCalledTimes(2)
    runs.unfollow(RUN)
  })

  it('asks the run to stop and takes the mark back when that fails', async () => {
    signIn()
    api.fetchChatRuns.mockResolvedValue([view()])
    const runs = useChatRunsStore()
    await runs.openChat(7)

    api.stopChatRun.mockResolvedValueOnce({ status: 'running', stopping: true })
    await runs.stop(RUN)
    expect(api.stopChatRun).toHaveBeenCalledWith(RUN)
    expect(runs.cards[RUN].stopping).toBe(true)

    runs.cards[RUN].stopping = false
    api.stopChatRun.mockRejectedValueOnce(new Error('offline'))
    await expect(runs.stop(RUN)).rejects.toThrow('offline')
    expect(runs.cards[RUN].stopping).toBe(false)
  })

  it('asks once while the stop is on its way, and keeps a stop the page did not ask for', async () => {
    signIn()
    api.fetchChatRuns.mockResolvedValue([view({ stopping: true })])
    const runs = useChatRunsStore()
    await runs.openChat(7)
    // A page loaded while the run stops shows it stopping.
    expect(runs.cards[RUN].stopping).toBe(true)

    await runs.stop(RUN)
    expect(api.stopChatRun).not.toHaveBeenCalled()

    api.fetchChatRun.mockResolvedValue(view({ status: 'stopped', finishedAt: 1_800_000_014 }))
    await runs.settle(RUN)
    expect(runs.cards[RUN].stopping).toBe(false)
  })

  it('does not ask a finished run to stop', async () => {
    signIn()
    api.fetchChatRuns.mockResolvedValue([view({ status: 'completed', finishedAt: 1_800_000_050 })])
    const runs = useChatRunsStore()
    await runs.openChat(7)

    await runs.stop(RUN)
    expect(api.stopChatRun).not.toHaveBeenCalled()
  })

  it('reads the kept steps of a finished run once', async () => {
    signIn()
    api.fetchChatRuns.mockResolvedValue([view({ status: 'completed', finishedAt: 1_800_000_066 })])
    api.fetchChatRunSteps.mockResolvedValue({
      status: 'completed',
      steps: [
        { seq: 3, event: 'said', data: { step: 1, text: 'I will look that up.' }, at: 1 },
        {
          seq: 5,
          event: 'tool.result',
          data: { tool: 'web_fetch', args: '{}', result: 'ok' },
          at: 2,
        },
        { seq: 9, event: 'run.ended', data: { status: 'completed' }, at: 3 },
      ],
    })
    const runs = useChatRunsStore()
    await runs.openChat(7)

    await Promise.all([runs.loadSteps(RUN), runs.loadSteps(RUN)])
    await runs.loadSteps(RUN)

    expect(api.fetchChatRunSteps).toHaveBeenCalledTimes(1)
    expect(runs.cards[RUN].trail.map((step) => step.kind)).toEqual(['said', 'tool'])
    expect(runs.cards[RUN].trailComplete).toBe(true)
  })

  it('does not read kept steps while the run still works', async () => {
    signIn()
    api.fetchChatRuns.mockResolvedValue([view()])
    const runs = useChatRunsStore()
    await runs.openChat(7)

    await runs.loadSteps(RUN)

    expect(api.fetchChatRunSteps).not.toHaveBeenCalled()
    expect(runs.workingIn(7)?.id).toBe(RUN)
    expect(runs.workingIn(8)).toBeNull()
    expect(runs.workingIn(null)).toBeNull()
  })

  it('reads the first steps of a run a stream joined late, and only once', async () => {
    signIn()
    api.fetchChatRunEvents.mockResolvedValue({
      status: 'running',
      events: [
        { seq: 1, event: 'run.started', data: { chat_id: 7 } },
        { seq: 2, event: 'said', data: { step: 1, text: 'I will look.' } },
      ],
    })
    const runs = useChatRunsStore()
    runs.ingestStream('local-1', 7, {
      run_id: RUN,
      event: 'tool.result',
      seq: 5,
      tool: 'web_search',
    })

    await runs.catchUp(RUN)
    await runs.catchUp(RUN)

    expect(api.fetchChatRunEvents).toHaveBeenCalledTimes(1)
    expect(runs.cards[RUN].trail.map((step) => step.seq)).toEqual([2, 5])
  })

  it('reads nothing again for a run this page saw start', async () => {
    const runs = useChatRunsStore()
    runs.ingestStream('local-1', 7, { run_id: RUN, event: 'run.started', seq: 1, chat_id: 7 })

    await runs.catchUp(RUN)

    expect(api.fetchChatRunEvents).not.toHaveBeenCalled()
  })

  it('reads the marks of the sidebar', async () => {
    api.fetchChatRunMarks.mockResolvedValue({ working: [3], needsYou: [9] })
    const runs = useChatRunsStore()

    await runs.loadMarks()

    expect([...runs.working]).toEqual([3])
    expect([...runs.needsYou]).toEqual([9])
  })

  it('forgets every card and mark when the account changes', async () => {
    signIn()
    api.fetchChatRuns.mockResolvedValue([view()])
    const runs = useChatRunsStore()
    await runs.openChat(7)
    expect(runs.working.has(7)).toBe(true)

    useAuthStore().user = { id: 2 } as never
    await Promise.resolve()

    expect(runs.cards).toEqual({})
    expect(runs.working.size).toBe(0)
  })

  it('names the stored answers of runs that still write, not of one that waits', async () => {
    signIn()
    api.fetchChatRuns.mockResolvedValueOnce([
      view(),
      view({ id: '01M9CQHZ8TTZT4GDPKQEQMQR79', messageId: 40, status: 'completed' }),
      view({ id: '01M9CQHZ8TTZT4GDPKQEQMQR7A', messageId: null, status: 'queued' }),
      view({ id: '01M9CQHZ8TTZT4GDPKQEQMQR7B', messageId: 38, status: 'waiting_for_you' }),
    ])

    expect(await useChatRunsStore().unfinishedAnswers(7)).toEqual([42])
  })

  it('hands the answer of a run over to the run that keeps going', async () => {
    signIn()
    const NEXT = '01M9CQHZ8TTZT4GDPKQEQMQR79'
    api.fetchChatRuns.mockResolvedValue([view({ status: 'stopped', continuable: true })])
    api.continueChatRun.mockResolvedValue(view({ id: NEXT, status: 'queued' }))
    const runs = useChatRunsStore()
    runs.ingestStream('local-1', 7, { run_id: RUN, event: 'run.started', chat_id: 7 })
    await runs.openChat(7)
    expect(runs.forMessage('local-9', 42)?.continuable).toBe(true)

    await runs.keepGoing(RUN)

    expect(api.continueChatRun).toHaveBeenCalledWith(RUN)
    expect(runs.forMessage('local-9', 42)).toMatchObject({ id: NEXT, tookOver: true })
    expect(runs.forMessage('local-1', null)?.id).toBe(NEXT)
    expect(runs.cards[RUN].continuable).toBe(false)
    expect(runs.working.has(7)).toBe(true)
  })

  it('takes the offer away when the server says the run cannot go on', async () => {
    signIn()
    api.fetchChatRuns.mockResolvedValue([view({ status: 'stopped', continuable: true })])
    api.continueChatRun.mockRejectedValue(new ApiError(409, 'gone'))
    const runs = useChatRunsStore()
    await runs.openChat(7)

    await expect(runs.keepGoing(RUN)).rejects.toBeInstanceOf(ApiError)

    expect(runs.cards[RUN].continuable).toBe(false)
    expect(runs.forMessage('local-9', 42)?.id).toBe(RUN)
  })

  it('does not ask a run that still works to keep going', async () => {
    signIn()
    api.fetchChatRuns.mockResolvedValue([view()])
    const runs = useChatRunsStore()
    await runs.openChat(7)

    await runs.keepGoing(RUN)

    expect(api.continueChatRun).not.toHaveBeenCalled()
  })

  it('learns from the server whether a run it saw end can go on', async () => {
    signIn()
    api.fetchChatRun.mockResolvedValue(view({ status: 'stopped', continuable: true }))
    const runs = useChatRunsStore()
    runs.ingestStream('local-1', 7, { run_id: RUN, event: 'run.ended', status: 'stopped' })
    expect(runs.forMessage('local-1', null)?.continuable).toBeNull()

    await runs.settle(RUN)

    expect(runs.forMessage('local-1', null)?.continuable).toBe(true)
  })

  it('asks again when it had read the run while that still worked', async () => {
    signIn()
    api.fetchChatRuns.mockResolvedValue([view({ status: 'running', continuable: false })])
    api.fetchChatRun.mockResolvedValue(view({ status: 'stopped', continuable: true }))
    const runs = useChatRunsStore()
    await runs.openChat(7)

    runs.ingestStream('local-1', 7, { run_id: RUN, event: 'run.ended', status: 'stopped' })
    expect(runs.cards[RUN].continuable).toBeNull()

    await runs.settle(RUN)

    expect(runs.cards[RUN].continuable).toBe(true)
  })

  it('shows what a waiting run asks and lets the question leave once it resumed', async () => {
    signIn()
    const questions = [
      {
        id: 'budget',
        text: 'What is your budget?',
        options: ['low', 'high'],
        recommended: 0,
        allowText: true,
      },
    ]
    api.fetchChatRuns.mockResolvedValue([
      view({ status: 'waiting_for_you', waitReason: 'question', questions }),
    ])
    api.fetchChatRunSteps.mockResolvedValue({ status: 'waiting_for_you', steps: [] })
    api.fetchChatRunEvents.mockResolvedValue({ status: 'waiting_for_you', events: [] })
    const runs = useChatRunsStore()

    await runs.openChat(7)
    expect(runs.cards[RUN].questions).toEqual(questions)

    api.answerChatRun.mockResolvedValue(view({ status: 'running' }))
    await runs.answer(RUN, [{ id: 'budget', option: 1, text: null, skipped: false }])

    expect(api.answerChatRun).toHaveBeenCalledWith(RUN, [
      { id: 'budget', option: 1, text: null, skipped: false },
    ])
    expect(runs.cards[RUN].questions).toBeNull()
    expect(runs.cards[RUN].status).toBe('running')
  })

  it('drops the questions of a run that asks nothing any more', async () => {
    signIn()
    api.fetchChatRuns.mockResolvedValue([
      view({
        status: 'waiting_for_you',
        waitReason: 'question',
        questions: [{ id: 'a', text: 'A?', options: [], recommended: null, allowText: true }],
      }),
    ])
    api.fetchChatRunSteps.mockResolvedValue({ status: 'waiting_for_you', steps: [] })
    api.fetchChatRunEvents.mockResolvedValue({ status: 'waiting_for_you', events: [] })
    const runs = useChatRunsStore()
    await runs.openChat(7)
    api.answerChatRun.mockRejectedValue(new ApiError(409, 'gone'))

    await expect(runs.answer(RUN, [])).rejects.toBeInstanceOf(ApiError)

    expect(runs.cards[RUN].questions).toBeNull()
  })

  it('reads the questions from the stream and keeps the answers as a step', () => {
    const runs = useChatRunsStore()
    runs.ingestStream('local-1', 7, { run_id: RUN, event: 'run.started', chat_id: 7 })

    runs.ingestStream('local-1', 7, {
      run_id: RUN,
      seq: 4,
      event: 'run.waiting',
      reason: 'question',
      questions: [{ id: 'a', text: 'A?', options: ['x'], recommended: 0, allowText: false }],
    })
    expect(runs.forMessage('local-1', null)?.questions?.[0].text).toBe('A?')

    runs.ingestStream('local-1', 7, {
      run_id: RUN,
      seq: 5,
      event: 'run.resumed',
      reason: 'question',
      answers: [{ id: 'a', question: 'A?', answer: null }],
    })
    const card = runs.forMessage('local-1', null)
    expect(card?.questions).toBeNull()
    expect(card?.trail[card.trail.length - 1]).toEqual({
      kind: 'asked',
      seq: 5,
      byMessage: false,
      answers: [{ question: 'A?', answer: null }],
    })
  })

  it('takes the card away when a message is sent and reads how the questions were answered', async () => {
    vi.useFakeTimers()
    const runs = useChatRunsStore()
    runs.ingestStream('local-1', 7, { run_id: RUN, event: 'run.started', chat_id: 7 })
    runs.ingestStream('local-1', 7, {
      run_id: RUN,
      seq: 4,
      event: 'run.waiting',
      reason: 'question',
      questions: [{ id: 'a', text: 'A?', options: ['x'], recommended: null, allowText: true }],
    })
    api.fetchChatRunEvents.mockResolvedValue({
      status: 'completed',
      events: [
        {
          seq: 5,
          event: 'run.resumed',
          data: { reason: 'question', by: 'message', answers: [{ question: 'A?', answer: null }] },
        },
        { seq: 6, event: 'run.ended', data: { status: 'completed', reason: 'answered_in_chat' } },
      ],
    })
    api.fetchChatRun.mockResolvedValue(view({ status: 'completed', reason: 'answered_in_chat' }))

    runs.messageSent(8)
    expect(runs.forMessage('local-1', null)?.questions).not.toBeNull()

    runs.messageSent(7)
    expect(runs.forMessage('local-1', null)?.questions).toBeNull()
    expect(api.fetchChatRunEvents).not.toHaveBeenCalled()

    await vi.advanceTimersByTimeAsync(1600)
    const card = runs.forMessage('local-1', null)
    expect(card?.status).toBe('completed')
    expect(card?.trail[card.trail.length - 1]).toMatchObject({ kind: 'asked', byMessage: true })
    vi.useRealTimers()
  })
})
