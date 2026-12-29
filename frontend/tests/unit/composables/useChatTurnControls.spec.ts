import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import type { Message } from '@/stores/history'
import type { StreamSession } from '@/composables/useStreamSession'

const cancelTask = vi.fn(async () => {})
const streamMessage = vi.fn(() => vi.fn())
const attachStream = vi.fn(() => vi.fn())
const endTurnLocally = vi.fn()
const stopStreamingTurn = vi.fn(async () => {})

vi.mock('@/services/api', () => ({ chatApi: { cancelTask, streamMessage, attachStream } }))
vi.mock('@/components/chat/chatStreamStop', () => ({ endTurnLocally, stopStreamingTurn }))
vi.mock('@/services/chat/stream/streamUpdateHandler', () => ({
  createContinueStreamHandler: () => vi.fn(),
}))

const { useChatTurnControls, continuationText } = await import('@/composables/useChatTurnControls')
const { useHistoryStore } = await import('@/stores/history')
const { useChatsStore } = await import('@/stores/chats')
const { useAuthStore } = await import('@/stores/auth')

type Card = { nodeId: string; state: string }

function plan(id: string, cards: Card[], extra: Partial<Message> = {}): Message {
  return {
    id,
    role: 'assistant',
    parts: [],
    timestamp: new Date(),
    taskPlan: { active: true, trackId: 77, cards },
    ...extra,
  } as unknown as Message
}

let canRewrite = true
let session: StreamSession
const followContinuedAnswer = vi.fn()
const noteRunStarted = vi.fn()
const noteRunEnded = vi.fn()
const noteStopped = vi.fn()

function setup() {
  return useChatTurnControls({
    session,
    canRewrite: () => canRewrite,
    isGuest: () => false,
    noteStopped,
    noteRunStarted,
    noteRunEnded,
    followContinuedAnswer,
    render: vi.fn(),
    showError: vi.fn(),
    showLimit: vi.fn(),
    translate: (key) => key,
    language: () => 'en',
    agentId: () => 5,
  })
}

beforeEach(() => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  canRewrite = true
  session = {
    trackId: 12,
    chatId: 3,
    abortController: new AbortController(),
  } as unknown as StreamSession
})

describe('cancelTask', () => {
  it('cancels the card of the streaming turn, not an older one with the same node id', async () => {
    const old = plan('a', [{ nodeId: 'n1', state: 'running' }])
    const current = plan(
      'b',
      [
        { nodeId: 'n1', state: 'running' },
        { nodeId: 'n2', state: 'running' },
      ],
      { isStreaming: true }
    )
    useHistoryStore().messages = [old, current]
    await setup().cancelTask('n1')
    expect(current.taskPlan?.cards[0].state).toBe('cancelled')
    expect(old.taskPlan?.cards[0].state).toBe('running')
    expect(cancelTask).toHaveBeenCalledWith(77, 'n1', 3)
    expect(endTurnLocally).not.toHaveBeenCalled()
  })

  it('ends the turn locally when the last running step is cancelled', async () => {
    const current = plan(
      'b',
      [
        { nodeId: 'n1', state: 'done' },
        { nodeId: 'n2', state: 'running' },
      ],
      { isStreaming: true }
    )
    useHistoryStore().messages = [current]
    await setup().cancelTask('n2')
    expect(endTurnLocally).toHaveBeenCalledTimes(1)
  })

  it('still ends the turn when the backend call fails', async () => {
    cancelTask.mockRejectedValueOnce(new Error('down'))
    useHistoryStore().messages = [
      plan('b', [{ nodeId: 'n1', state: 'running' }], { isStreaming: true }),
    ]
    await setup().cancelTask('n1')
    expect(endTurnLocally).toHaveBeenCalledTimes(1)
  })

  it('does nothing in a chat the person may only read', async () => {
    canRewrite = false
    const current = plan('b', [{ nodeId: 'n1', state: 'running' }], { isStreaming: true })
    useHistoryStore().messages = [current]
    await setup().cancelTask('n1')
    expect(current.taskPlan?.cards[0].state).toBe('running')
    expect(cancelTask).not.toHaveBeenCalled()
  })
})

describe('stop', () => {
  it('aborts first, then stops the turn', async () => {
    const abort = vi.spyOn(session.abortController as AbortController, 'abort')
    await setup().stop()
    // Its own number, so a page that looks for running answers leaves it alone.
    expect(noteStopped).toHaveBeenCalledWith(12)
    expect(abort).toHaveBeenCalled()
    expect(stopStreamingTurn).toHaveBeenCalledTimes(1)
  })

  it('does nothing in a chat the person may only read', async () => {
    canRewrite = false
    await setup().stop()
    expect(stopStreamingTurn).not.toHaveBeenCalled()
  })
})

describe('continueResponse', () => {
  it('streams the rest into the same message with its thinking kept', () => {
    useChatsStore().activeChatId = 3
    useAuthStore().user = { id: 9 } as never
    const message = {
      id: 'm',
      role: 'assistant',
      backendMessageId: 44,
      truncated: true,
      parts: [
        { type: 'thinking', content: 'hmm' },
        { type: 'text', content: 'Hello' },
      ],
    } as unknown as Message
    setup().continueResponse(message)
    expect(followContinuedAnswer).toHaveBeenCalledTimes(1)
    expect(message.truncated).toBe(false)
    expect(message.isStreaming).toBe(true)
    expect(streamMessage).toHaveBeenCalledWith(
      expect.objectContaining({
        chatId: 3,
        userId: 9,
        continueMessageId: 44,
        agentId: 5,
        message: '',
      })
    )
    expect(typeof session.stopStreaming).toBe('function')
    expect(continuationText(message)).toBe('<think>hmm</think>\nHello')
  })

  it('keeps a code block in the answer the rest is painted after', () => {
    const message = {
      id: 'm',
      role: 'assistant',
      parts: [
        { type: 'text', content: 'Here it is:' },
        { type: 'code', content: 'echo 1', language: 'bash' },
        { type: 'text', content: 'Then run' },
      ],
    }

    expect(continuationText(message as unknown as Message)).toBe(
      'Here it is:\n\n```bash\necho 1\n```\n\nThen run'
    )
  })

  it('gives Stop the continuation until it ends', () => {
    useChatsStore().activeChatId = 3
    useAuthStore().user = { id: 9 } as never
    session = { abortController: null, stopStreaming: null } as unknown as StreamSession
    const message = { id: 'm', role: 'assistant', backendMessageId: 44, parts: [] }
    setup().continueResponse(message as unknown as Message)

    const { trackId, onUpdate } = (streamMessage.mock.calls[0] as unknown[])[0] as {
      trackId: number
      onUpdate: (data: { status?: string }) => void
    }
    expect(session.trackId).toBe(trackId)
    expect(session.chatId).toBe(3)
    expect(session.continuesMessageId).toBe(44)

    onUpdate({ status: 'complete' })
    expect(session.trackId).toBeUndefined()
    expect(session.continuesMessageId).toBeUndefined()
  })

  it('counts as the own turn of this tab, so its realtime event does not reload the chat', () => {
    const chats = useChatsStore()
    chats.activeChatId = 3
    useAuthStore().user = { id: 9 } as never
    const loadMessages = vi.spyOn(useHistoryStore(), 'loadMessages').mockResolvedValue(undefined)
    vi.spyOn(chats, 'loadChats').mockResolvedValue(undefined)
    const message = { id: 'm', role: 'assistant', backendMessageId: 44, parts: [] }
    const start = () => {
      setup().continueResponse(message as unknown as Message)
      return (streamMessage.mock.lastCall as unknown[])[0] as {
        onUpdate: (data: { status?: string }) => void
      }
    }

    start().onUpdate({ status: 'complete' })
    void chats.noteExternalActivity(3)
    expect(loadMessages).not.toHaveBeenCalled()

    start().onUpdate({ status: 'error' })
    void chats.noteExternalActivity(3)
    return vi.waitFor(() => expect(loadMessages).toHaveBeenCalledWith(3, 0, 50, true))
  })

  it('does nothing in a chat the person may only read', () => {
    canRewrite = false
    useChatsStore().activeChatId = 3
    useAuthStore().user = { id: 9 } as never
    const message = { id: 'm', backendMessageId: 44, truncated: true, parts: [] }
    setup().continueResponse(message as unknown as Message)
    expect(streamMessage).not.toHaveBeenCalled()
    expect(message.truncated).toBe(true)
  })

  it('leaves a running turn and its Stop alone', () => {
    useChatsStore().activeChatId = 3
    useAuthStore().user = { id: 9 } as never
    const running = { id: 'r', role: 'assistant', parts: [], isStreaming: true }
    const cut = { id: 'm', role: 'assistant', backendMessageId: 44, truncated: true, parts: [] }
    useHistoryStore().messages = [cut, running] as unknown as Message[]
    const stopRunning = vi.fn()
    session.stopStreaming = stopRunning
    setup().continueResponse(cut as unknown as Message)
    expect(streamMessage).not.toHaveBeenCalled()
    expect(cut.truncated).toBe(true)
    expect(session.stopStreaming).toBe(stopRunning)
  })

  it('does nothing for a message that is not saved yet', () => {
    useChatsStore().activeChatId = 3
    useAuthStore().user = { id: 9 } as never
    setup().continueResponse({ id: 'm', parts: [] } as unknown as Message)
    expect(streamMessage).not.toHaveBeenCalled()
  })
})

describe('resumeContinuation', () => {
  type Update = (data: { status?: string; error?: string; runId?: string }) => void
  const cutOff = (text = 'Hello wor') =>
    ({
      id: 'm',
      role: 'assistant',
      backendMessageId: 44,
      truncated: true,
      parts: [{ type: 'text', content: text }],
    }) as unknown as Message
  const reported = { runId: 'run-9', partialText: 'world', trackId: 42, continuesMessageId: 44 }
  const attached = () => (attachStream.mock.lastCall as unknown[])[0] as { onUpdate: Update }

  beforeEach(() => {
    useChatsStore().activeChatId = 3
    session = { abortController: null, stopStreaming: null } as unknown as StreamSession
  })

  it('replays a running continuation into the answer it continues', () => {
    const message = cutOff()
    useHistoryStore().messages = [message]

    expect(setup().resumeContinuation(reported)).toBe(true)

    expect(attachStream).toHaveBeenCalledWith(expect.objectContaining({ runId: 'run-9' }))
    expect(streamMessage).not.toHaveBeenCalled()
    expect(message.isStreaming).toBe(true)
    expect(message.truncated).toBe(false)
    expect(useHistoryStore().messages).toHaveLength(1)
    // Stop reaches the running turn: its real track id and the answer it writes into.
    expect(session.trackId).toBe(42)
    expect(session.continuesMessageId).toBe(44)
    // The reader did not ask for it here, so the list does not jump to it.
    expect(followContinuedAnswer).not.toHaveBeenCalled()
  })

  it('leaves a run to the ordinary stream when its answer is not on the page', () => {
    useHistoryStore().messages = [cutOff()]

    expect(setup().resumeContinuation({ ...reported, continuesMessageId: 45 })).toBe(false)
    expect(setup().resumeContinuation({ ...reported, continuesMessageId: undefined })).toBe(false)
    expect(attachStream).not.toHaveBeenCalled()
  })

  it('does not write the rest a second time onto an answer that already holds it', () => {
    const message = cutOff('Hello world')
    useHistoryStore().messages = [message]

    expect(setup().resumeContinuation(reported)).toBe(true)

    expect(attachStream).not.toHaveBeenCalled()
    expect(message.isStreaming).toBeUndefined()
    expect(noteRunEnded).toHaveBeenCalledWith({ status: 'complete' })
  })

  it('tells the run tracker when the run starts and ends, and frees Stop', () => {
    useHistoryStore().messages = [cutOff()]
    setup().resumeContinuation(reported)

    attached().onUpdate({ status: 'run_started', runId: 'run-9' })
    expect(noteRunStarted).toHaveBeenCalledWith('run-9')
    expect(noteRunEnded).not.toHaveBeenCalled()

    attached().onUpdate({ status: 'complete' })
    expect(noteRunEnded).toHaveBeenCalledWith({ status: 'complete' })
    expect(session.trackId).toBeUndefined()
  })

  it('reads the stored chat again after a dropped connection: the turn goes on', () => {
    const recover = vi.spyOn(useHistoryStore(), 'recoverInterruptedTurn').mockResolvedValue()
    useHistoryStore().messages = [cutOff()]
    setup().resumeContinuation(reported)

    attached().onUpdate({ status: 'error', error: 'Connection interrupted' })
    expect(recover).toHaveBeenCalledWith(3)

    recover.mockClear()
    setup().resumeContinuation(reported)
    attached().onUpdate({ status: 'error', error: 'provider failed' })
    expect(recover).not.toHaveBeenCalled()
  })
})
