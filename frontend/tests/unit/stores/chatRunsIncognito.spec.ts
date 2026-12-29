import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { useChatRunsStore } from '@/stores/chatRuns'
import type { IncognitoRunView } from '@/services/api/incognitoApi'
import { ApiError } from '@/services/api/httpClient'

const stored = vi.hoisted(() => ({
  fetchChatRuns: vi.fn(),
  fetchChatRun: vi.fn(),
  fetchChatRunEvents: vi.fn(),
  fetchChatRunMarks: vi.fn(),
  fetchChatRunSteps: vi.fn(),
  stopChatRun: vi.fn(),
  continueChatRun: vi.fn(),
  answerChatRun: vi.fn(),
}))
vi.mock('@/services/api/chatRunApi', () => stored)

const incognitoApi = vi.hoisted(() => ({
  fetchIncognitoRun: vi.fn(),
  fetchIncognitoRunEvents: vi.fn(),
  stopIncognitoRun: vi.fn(),
  answerIncognitoRun: vi.fn(),
  continueIncognitoRun: vi.fn(),
  resumeIncognitoSession: vi.fn(),
}))
vi.mock('@/services/api/incognitoApi', () => incognitoApi)

const session = vi.hoisted(() => ({
  secret: 'S'.repeat(43) as string | null,
  registerFile: vi.fn(),
  ephemeralFileIds: [] as number[],
}))
vi.mock('@/stores/incognito', () => ({ useIncognitoStore: () => session }))

interface LocalMessage {
  id: string
  role: string
  errorReason?: string | null
  isStreaming?: boolean
  parts: { type: string; content?: string }[]
  files?: { id: number }[]
}
const history = vi.hoisted(() => ({
  loadMessages: vi.fn(async () => undefined),
  hasLiveStream: vi.fn(() => false),
  messages: [] as LocalMessage[],
}))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => history }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => ({ activeChatId: null }) }))

const RUN = '01M9CQHZ8TTZT4GDPKQEQMQR78'
const NEXT = '01M9CQHZ8TTZT4GDPKQEQMQR79'
const SECRET = 'S'.repeat(43)

function view(over: Partial<IncognitoRunView> = {}): IncognitoRunView {
  return {
    id: RUN,
    chatId: null,
    messageId: null,
    status: 'running',
    waitReason: null,
    reason: null,
    steps: 2,
    startedAt: 1_800_000_000,
    finishedAt: null,
    continuable: false,
    stopping: false,
    questions: null,
    answer: null,
    files: [],
    ...over,
  }
}

function started(): ReturnType<typeof useChatRunsStore> {
  const runs = useChatRunsStore()
  runs.ingestStream('local-1', undefined, { run_id: RUN, event: 'run.started' }, true)
  return runs
}

beforeEach(() => {
  vi.useRealTimers()
  for (const mock of [...Object.values(stored), ...Object.values(incognitoApi)]) mock.mockReset()
  session.secret = SECRET
  session.registerFile.mockReset()
  history.loadMessages.mockClear()
  history.messages = [{ id: 'local-1', role: 'assistant', parts: [{ type: 'text', content: '' }] }]
  setActivePinia(createPinia())
})

describe('incognito runs in the run store', () => {
  it('reads an incognito run only through the session and writes its answer into the page', async () => {
    vi.useFakeTimers()
    incognitoApi.fetchIncognitoRunEvents.mockResolvedValue({
      status: 'completed',
      events: [{ seq: 1, event: 'run.ended', data: { status: 'completed' } }],
    })
    incognitoApi.fetchIncognitoRun.mockResolvedValue(
      view({
        status: 'completed',
        finishedAt: 1_800_000_030,
        answer: 'Here is your picture.',
        files: [
          { id: 9, filename: 'a.png', path: 'p/a.png', size: 3, type: 'png', mime: 'image/png' },
        ],
      })
    )
    const runs = started()

    runs.follow(RUN)
    await vi.advanceTimersByTimeAsync(0)

    expect(incognitoApi.fetchIncognitoRunEvents).toHaveBeenCalledWith(SECRET, RUN, 0)
    expect(incognitoApi.fetchIncognitoRun).toHaveBeenCalledWith(SECRET, RUN)
    expect(stored.fetchChatRunEvents).not.toHaveBeenCalled()
    expect(stored.fetchChatRun).not.toHaveBeenCalled()
    expect(history.loadMessages).not.toHaveBeenCalled()
    expect(history.messages[0].parts[0].content).toBe('Here is your picture.')
    expect(history.messages[0].files).toEqual([
      {
        id: 9,
        filename: 'a.png',
        filePath: 'p/a.png',
        fileSize: 3,
        fileType: 'png',
        fileMime: 'image/png',
      },
    ])
    expect(session.registerFile).toHaveBeenCalledWith(9)
  })

  it('leaves the words of an answer a stream still writes to that stream', async () => {
    vi.useFakeTimers()
    history.messages[0].isStreaming = true
    history.messages[0].parts[0].content = 'Streaming…'
    incognitoApi.fetchIncognitoRunEvents.mockResolvedValue({ status: 'completed', events: [] })
    incognitoApi.fetchIncognitoRun.mockResolvedValue(view({ status: 'completed', answer: 'Done.' }))
    const runs = started()

    runs.follow(RUN)
    await vi.advanceTimersByTimeAsync(0)

    expect(history.messages[0].parts[0].content).toBe('Streaming…')
  })

  it('shows the picture of a run that ended in its own stream', async () => {
    history.messages[0].isStreaming = true
    incognitoApi.fetchIncognitoRun.mockResolvedValue(
      view({
        status: 'completed',
        answer: 'The picture is ready.',
        files: [
          { id: 9, filename: 'a.png', path: 'p/a.png', size: 3, type: 'image', mime: 'image/png' },
        ],
      })
    )
    const runs = started()

    runs.ingestStream(
      'local-1',
      undefined,
      { run_id: RUN, event: 'run.ended', status: 'completed' },
      true
    )
    await vi.waitFor(() => expect(history.messages[0].files).toHaveLength(1))

    expect(incognitoApi.fetchIncognitoRun).toHaveBeenCalledWith(SECRET, RUN)
    expect(session.registerFile).toHaveBeenCalledWith(9)
    expect(history.messages[0].parts[0].content).toBe('')
    expect(runs.cards[RUN].status).toBe('completed')
  })

  it('reads a run again that reports its end before it stored its last picture', async () => {
    vi.useFakeTimers()
    const picture = {
      id: 9,
      filename: 'a.png',
      path: 'p/a.png',
      size: 3,
      type: 'image',
      mime: 'image/png',
    }
    const document = {
      id: 8,
      filename: 'a.pdf',
      path: 'p/a.pdf',
      size: 3,
      type: 'pdf',
      mime: 'application/pdf',
    }
    incognitoApi.fetchIncognitoRun
      .mockResolvedValueOnce(view({ status: 'running', files: [document] }))
      .mockResolvedValue(view({ status: 'completed', answer: 'Done.', files: [document, picture] }))
    const runs = started()

    runs.ingestStream(
      'local-1',
      undefined,
      { run_id: RUN, event: 'run.ended', status: 'completed' },
      true
    )
    await vi.advanceTimersByTimeAsync(0)
    expect(history.messages[0].files?.map((file) => file.id)).toEqual([8])
    expect(runs.cards[RUN].status).toBe('completed')

    await vi.advanceTimersByTimeAsync(2000)

    expect(history.messages[0].files?.map((file) => file.id)).toEqual([8, 9])
    expect(session.registerFile).toHaveBeenCalledWith(9)
    expect(runs.cards[RUN].status).toBe('completed')
    await vi.advanceTimersByTimeAsync(20000)
    expect(incognitoApi.fetchIncognitoRun).toHaveBeenCalledTimes(2)
  })

  it('asks nothing more when a stored run ends in its stream', () => {
    const runs = useChatRunsStore()
    runs.ingestStream('stored-1', 7, { run_id: NEXT, event: 'run.ended', status: 'completed' })

    expect(incognitoApi.fetchIncognitoRun).not.toHaveBeenCalled()
    expect(stored.fetchChatRun).not.toHaveBeenCalled()
  })

  it('sends Stop, answers and Keep going through the session', async () => {
    const runs = started()
    incognitoApi.stopIncognitoRun.mockResolvedValue({ status: 'running', stopping: true })
    await runs.stop(RUN)
    expect(incognitoApi.stopIncognitoRun).toHaveBeenCalledWith(SECRET, RUN)

    incognitoApi.answerIncognitoRun.mockResolvedValue(view())
    const answers = [{ id: 'q', option: 0, text: null, skipped: false }]
    await runs.answer(RUN, answers)
    expect(incognitoApi.answerIncognitoRun).toHaveBeenCalledWith(SECRET, RUN, answers)

    runs.cards[RUN].status = 'stopped'
    incognitoApi.continueIncognitoRun.mockResolvedValue(view({ id: NEXT }))
    await runs.keepGoing(RUN)
    expect(incognitoApi.continueIncognitoRun).toHaveBeenCalledWith(SECRET, RUN)
    expect(runs.forMessage('local-1', null)?.id).toBe(NEXT)
    expect(runs.incognitoOfMessages()).toEqual({ 'local-1': NEXT })

    expect(stored.stopChatRun).not.toHaveBeenCalled()
    expect(stored.answerChatRun).not.toHaveBeenCalled()
    expect(stored.continueChatRun).not.toHaveBeenCalled()
  })

  it('treats a run of an ended session as gone, without asking by its id alone', async () => {
    const runs = started()
    session.secret = null

    await expect(runs.stop(RUN)).rejects.toMatchObject({ status: 404 })
    expect(incognitoApi.stopIncognitoRun).not.toHaveBeenCalled()
    expect(stored.stopChatRun).not.toHaveBeenCalled()
  })

  it('reads the steps of an ended incognito run from its log', async () => {
    const runs = started()
    runs.cards[RUN].status = 'completed'
    incognitoApi.fetchIncognitoRunEvents.mockResolvedValue({
      status: 'completed',
      events: [
        { seq: 1, event: 'text.delta', data: { text: 'x' } },
        { seq: 2, event: 'tool.result', data: { tool: 'web_search', result: 'ok', ms: 5 } },
      ],
    })

    await runs.loadSteps(RUN)

    expect(incognitoApi.fetchIncognitoRunEvents).toHaveBeenCalledWith(SECRET, RUN, 0)
    expect(stored.fetchChatRunSteps).not.toHaveBeenCalled()
    expect(runs.cards[RUN].trailComplete).toBe(true)
  })

  it('brings the runs of the answers back after a reload, and only incognito ones are kept', async () => {
    const runs = useChatRunsStore()
    runs.ingestStream('stored-1', 7, { run_id: NEXT, event: 'run.started' })
    incognitoApi.fetchIncognitoRun.mockResolvedValue(view({ status: 'stopped', continuable: true }))

    await runs.restoreIncognito({ 'local-1': RUN })

    expect(runs.forMessage('local-1', null)?.status).toBe('stopped')
    expect(runs.forMessage('local-1', null)?.continuable).toBe(true)
    expect(runs.incognitoOfMessages()).toEqual({ 'local-1': RUN })
  })

  it('a restored run the session lost shows no card', async () => {
    const runs = useChatRunsStore()
    incognitoApi.fetchIncognitoRun.mockRejectedValue(new ApiError(404, 'Run not found'))

    await runs.restoreIncognito({ 'local-1': RUN })

    expect(runs.cards[RUN]).toBeUndefined()
  })

  it('forgets the incognito cards when the chat ends, and keeps the others', () => {
    const runs = started()
    runs.ingestStream('stored-1', 7, { run_id: NEXT, event: 'run.started' })

    runs.dropIncognito()

    expect(runs.cards[RUN]).toBeUndefined()
    expect(runs.forMessage('local-1', null)).toBeNull()
    expect(runs.forMessage('stored-1', null)?.id).toBe(NEXT)
    expect(runs.incognitoOfMessages()).toEqual({})
  })

  it('a message in the incognito chat takes the questions of its waiting run away', () => {
    vi.useFakeTimers()
    const runs = started()
    runs.cards[RUN].status = 'waiting_for_you'
    runs.cards[RUN].questions = [
      { id: 'q', text: 'Which?', options: ['a'], recommended: null, allowText: false },
    ]

    runs.messageSent(null)
    expect(runs.cards[RUN].questions).not.toBeNull()

    runs.messageSent(null, true)
    expect(runs.cards[RUN].questions).toBeNull()
  })

  it('names the working run of the open incognito chat, which has no ID', () => {
    const runs = started()
    runs.ingestStream('stored-1', 7, { run_id: NEXT, event: 'run.started', chat_id: 7 })
    runs.cards[RUN].status = 'running'
    runs.cards[NEXT].status = 'running'

    expect(runs.workingIn(null, true)?.id).toBe(RUN)
    expect(runs.workingIn(7)?.id).toBe(NEXT)
    expect(runs.workingIn(null)).toBeNull()

    runs.cards[RUN].status = 'completed'
    expect(runs.workingIn(null, true)).toBeNull()
  })

  it('finds the run of an answer whose stream was cut before it named the run: the newest of the session', async () => {
    incognitoApi.resumeIncognitoSession.mockResolvedValue([RUN, NEXT])
    incognitoApi.fetchIncognitoRun.mockImplementation(async (_secret: string, id: string) =>
      view({ id, startedAt: id === NEXT ? 1_800_000_100 : 1_800_000_000 })
    )
    const runs = useChatRunsStore()

    expect(await runs.findLostIncognitoRun('local-1')).toBe(true)

    expect(incognitoApi.resumeIncognitoSession).toHaveBeenCalledWith(SECRET, [])
    expect(runs.forMessage('local-1', null)?.id).toBe(NEXT)
    expect(runs.incognitoOfMessages()).toEqual({ 'local-1': NEXT })
  })

  it('does not give an answer a run another answer shows, nor one of an ended session', async () => {
    incognitoApi.fetchIncognitoRun.mockResolvedValue(view())
    const runs = started()

    expect(await runs.findLostIncognitoRun('local-2', [RUN])).toBe(false)
    expect(runs.forMessage('local-2', null)).toBeNull()

    incognitoApi.resumeIncognitoSession.mockRejectedValue(new ApiError(404, 'Session not found'))
    expect(await runs.findLostIncognitoRun('local-3')).toBe(false)
  })

  it('a run that answered clears the failure its page noted when the stream was cut', async () => {
    vi.useFakeTimers()
    history.messages = [
      {
        id: 'local-1',
        role: 'assistant',
        errorReason: 'unknown',
        parts: [{ type: 'text', content: 'Something went wrong.' }],
      },
    ]
    incognitoApi.fetchIncognitoRunEvents.mockResolvedValue({
      status: 'completed',
      events: [{ seq: 1, event: 'run.ended', data: { status: 'completed' } }],
    })
    incognitoApi.fetchIncognitoRun.mockResolvedValue(
      view({ status: 'completed', finishedAt: 1_800_000_030, answer: 'Sunny.' })
    )
    const runs = started()

    runs.follow(RUN)
    await vi.advanceTimersByTimeAsync(0)

    expect(history.messages[0].parts[0].content).toBe('Sunny.')
    expect(history.messages[0].errorReason).toBeNull()
  })

  it('a run that only made a picture clears that failure too, and shows the picture alone', async () => {
    vi.useFakeTimers()
    history.messages = [
      {
        id: 'local-1',
        role: 'assistant',
        errorReason: 'unknown',
        parts: [{ type: 'text', content: 'Something went wrong.' }],
      },
    ]
    incognitoApi.fetchIncognitoRunEvents.mockResolvedValue({
      status: 'completed',
      events: [{ seq: 1, event: 'run.ended', data: { status: 'completed' } }],
    })
    incognitoApi.fetchIncognitoRun.mockResolvedValue(
      view({
        status: 'completed',
        finishedAt: 1_800_000_030,
        answer: '',
        files: [
          { id: 9, filename: 'a.png', path: 'p/a.png', size: 3, type: 'png', mime: 'image/png' },
        ],
      })
    )
    const runs = started()

    runs.follow(RUN)
    await vi.advanceTimersByTimeAsync(0)

    expect(history.messages[0].parts[0].content).toBe('')
    expect(history.messages[0].errorReason).toBeNull()
    expect(history.messages[0].files?.map((file) => file.id)).toEqual([9])
  })
})
