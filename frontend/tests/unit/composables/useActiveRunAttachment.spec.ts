import { beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'

type Row = { id: string; backendMessageId?: number }
type ActiveRun = {
  runId: string
  trackId: string
  partialText?: string
  replyMessageId?: number | null
  continuesMessageId?: number | null
}

const chats = reactive({
  activeChatId: 7 as number | null,
  markChatGenerating: vi.fn(),
  watchDetachedRun: vi.fn(),
  stopDetachedRunWatch: vi.fn(),
})
const history = reactive({
  activeRun: null as ActiveRun | null,
  messages: [] as Row[],
  removeMessage: vi.fn((id: string) => {
    history.messages = history.messages.filter((row) => row.id !== id)
  }),
})
const guest = reactive({ activeRun: null as ActiveRun | null })
const incognito = reactive({ active: false })
const chatRuns = { unfinishedAnswers: vi.fn(async () => [] as number[]) }

vi.mock('@/stores/chats', () => ({ useChatsStore: () => chats }))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => history }))
vi.mock('@/stores/guest', () => ({ useGuestStore: () => guest }))
vi.mock('@/stores/incognito', () => ({ useIncognitoStore: () => incognito }))
vi.mock('@/stores/chatRuns', () => ({ useChatRunsStore: () => chatRuns }))
vi.mock('@/utils/messageMapper', () => ({ IN_PROGRESS_TURN_ID: 'in-progress-turn' }))
vi.mock('@/utils/streamError', () => ({
  isRecoverableStreamError: (data: { recoverable?: boolean }) => data.recoverable === true,
}))

const { useActiveRunAttachment } = await import('@/composables/useActiveRunAttachment')

function setup(over: { guest?: boolean; streaming?: boolean; streamChatId?: number | null } = {}) {
  const options = {
    isGuest: () => over.guest ?? false,
    isStreaming: () => over.streaming ?? false,
    streamChatId: () => over.streamChatId ?? null,
    runChatId: () => chats.activeChatId,
    finishLocally: vi.fn(),
    attach: vi.fn(async () => {}),
  }
  return { run: useActiveRunAttachment(options), options }
}

beforeEach(() => {
  vi.clearAllMocks()
  chats.activeChatId = 7
  history.activeRun = null
  history.messages = []
  guest.activeRun = null
  incognito.active = false
  chatRuns.unfinishedAnswers.mockReset()
  chatRuns.unfinishedAnswers.mockResolvedValue([])
})

describe('useActiveRunAttachment', () => {
  it('marks the stream chat as answering when a run starts and clears it at the end', () => {
    const { run } = setup({ streamChatId: 9 })
    run.noteStarted('run-1')
    expect(chats.markChatGenerating).toHaveBeenCalledWith(9, true)
    run.noteTerminal({ status: 'complete' } as never)
    expect(chats.markChatGenerating).toHaveBeenLastCalledWith(9, false)
  })

  it('ignores a missing run id and marks nothing for a guest', () => {
    setup().run.noteStarted('')
    setup({ guest: true }).run.noteStarted('run-1')
    expect(chats.markChatGenerating).not.toHaveBeenCalled()
  })

  it('keeps the mark after a recoverable drop', () => {
    const { run } = setup()
    run.noteStarted('run-1')
    run.noteTerminal({ recoverable: true } as never)
    expect(chats.markChatGenerating).toHaveBeenCalledTimes(1)
  })

  it('clears the mark on an explicit stop', () => {
    const { run } = setup()
    run.noteStarted('run-1')
    run.noteStopped()
    expect(chats.markChatGenerating).toHaveBeenLastCalledWith(7, false)
  })

  it('detaches into a quiet watch of the run', () => {
    const { run, options } = setup()
    run.noteStarted('run-1')
    run.detach()
    expect(options.finishLocally).toHaveBeenCalled()
    expect(chats.watchDetachedRun).toHaveBeenCalledWith(7, 'run-1')
  })

  it('does not watch a detached run in incognito or without a run', () => {
    const { run, options } = setup()
    run.detach()
    incognito.active = true
    run.noteStarted('run-1')
    run.detach()
    expect(options.finishLocally).toHaveBeenCalledTimes(2)
    expect(chats.watchDetachedRun).not.toHaveBeenCalled()
  })

  it('re-attaches to the reported run with its real track id and drops stored copies', async () => {
    history.messages = [
      { id: 'a', backendMessageId: 11 },
      { id: 'b', backendMessageId: 12 },
      { id: 'c', backendMessageId: 13 },
      { id: 'in-progress-turn' },
    ]
    history.activeRun = { runId: 'run-2', trackId: '42', partialText: 'Hi', replyMessageId: 13 }
    chatRuns.unfinishedAnswers.mockResolvedValue([12])
    const { run, options } = setup()
    await run.resumeIfAny()
    expect(chats.stopDetachedRunWatch).toHaveBeenCalledWith(7)
    expect(history.messages.map((row) => row.id)).toEqual(['a'])
    expect(options.attach).toHaveBeenCalledWith({ runId: 'run-2', partialText: 'Hi', trackId: 42 })
  })

  it('says which answer a reported continuation writes into', async () => {
    history.messages = [{ id: 'a', backendMessageId: 11 }]
    history.activeRun = {
      runId: 'run-3',
      trackId: '42',
      partialText: 'rest',
      continuesMessageId: 11,
    }
    const { run, options } = setup()
    await run.resumeIfAny()
    expect(history.messages.map((row) => row.id)).toEqual(['a'])
    expect(options.attach).toHaveBeenCalledWith({
      runId: 'run-3',
      partialText: 'rest',
      trackId: 42,
      continuesMessageId: 11,
    })
  })

  it('does not attach twice to the same run, nor while streaming', async () => {
    history.activeRun = { runId: 'run-3', trackId: 'x', partialText: '' }
    const { run, options } = setup()
    await run.resumeIfAny()
    expect(options.attach).toHaveBeenCalledWith({
      runId: 'run-3',
      partialText: '',
      trackId: undefined,
    })
    await run.resumeIfAny()
    expect(options.attach).toHaveBeenCalledTimes(1)
    run.forget()
    await setup({ streaming: true }).run.resumeIfAny()
    expect(options.attach).toHaveBeenCalledTimes(1)
  })

  it('does not bring back a turn the person stopped while the server still ends it', async () => {
    history.messages = [{ id: 'a', backendMessageId: 11 }, { id: 'in-progress-turn' }]
    history.activeRun = { runId: 'run-2', trackId: '42', replyMessageId: 11 }
    const { run, options } = setup()
    // Stopped before the server named the run.
    run.noteStopped(42)
    await run.resumeIfAny()
    expect(options.attach).not.toHaveBeenCalled()
    expect(history.messages.map((row) => row.id)).toEqual(['a'])

    history.activeRun = { runId: 'run-3', trackId: '43' }
    await run.resumeIfAny()
    expect(options.attach).toHaveBeenCalledTimes(1)
  })

  it('attaches again after forget, and reads the guest run for a guest', async () => {
    guest.activeRun = { runId: 'g-1', trackId: '5' }
    const { run, options } = setup({ guest: true })
    await run.resumeIfAny()
    run.forget()
    await run.resumeIfAny()
    expect(options.attach).toHaveBeenCalledTimes(2)
  })

  it('leaves the mark to the quiet watch after detaching', () => {
    const { run } = setup()
    run.noteStarted('run-1')
    run.detach()
    chats.markChatGenerating.mockClear()
    run.noteStopped()
    run.noteTerminal({ status: 'error' } as never)
    expect(chats.markChatGenerating).not.toHaveBeenCalled()
  })

  it('clears the mark when a re-attached run ends, and watches it on leaving', async () => {
    history.activeRun = { runId: 'run-4', trackId: '1', partialText: '' }
    const { run } = setup()
    await run.resumeIfAny()
    run.detach()
    expect(chats.watchDetachedRun).toHaveBeenCalledWith(7, 'run-4')

    const again = setup().run
    await again.resumeIfAny()
    again.noteTerminal({ status: 'complete' } as never)
    expect(chats.markChatGenerating).toHaveBeenLastCalledWith(7, false)
  })

  it('does not attach a run to another chat opened during the lookup', async () => {
    history.messages = [{ id: 'a', backendMessageId: 13 }]
    history.activeRun = { runId: 'run-5', trackId: '1', partialText: '', replyMessageId: 13 }
    chatRuns.unfinishedAnswers.mockImplementation(async () => {
      chats.activeChatId = 8
      history.activeRun = null
      return [13]
    })
    const { run, options } = setup()
    await run.resumeIfAny()
    expect(options.attach).not.toHaveBeenCalled()
    expect(history.removeMessage).not.toHaveBeenCalled()
  })

  it('does not attach a run that ended during the lookup', async () => {
    history.activeRun = { runId: 'run-6', trackId: '1', partialText: '' }
    chatRuns.unfinishedAnswers.mockImplementation(async () => {
      history.activeRun = null
      return []
    })
    const { run, options } = setup()
    await run.resumeIfAny()
    expect(options.attach).not.toHaveBeenCalled()
  })

  it('does nothing without a reported run', async () => {
    const { run, options } = setup()
    await run.resumeIfAny()
    expect(options.attach).not.toHaveBeenCalled()
    expect(chatRuns.unfinishedAnswers).not.toHaveBeenCalled()
  })
})
