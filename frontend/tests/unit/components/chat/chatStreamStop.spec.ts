import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import type { ZodType } from 'zod'
import {
  endTurnLocally,
  stopStreamingTurn,
  type StopContext,
} from '@/components/chat/chatStreamStop'
import { useStreamSession, type StreamSession } from '@/composables/useStreamSession'
import type { Message } from '@/stores/history'

const api = vi.hoisted(() => ({
  stopStream: vi.fn(async () => ({ success: true, message: '' })),
  stopGuestStream: vi.fn(async () => undefined),
  httpClient: vi.fn(async () => ({
    messageId: 901,
    provider: 'test',
    model: 'test-model',
    topic: 'general',
  })),
}))

vi.mock('@/services/api', () => ({
  chatApi: { stopStream: api.stopStream, stopGuestStream: api.stopGuestStream },
}))
vi.mock('@/services/api/httpClient', () => ({ httpClient: api.httpClient }))

function answer(text: string): Message {
  return {
    id: 'answer-1',
    role: 'assistant',
    isStreaming: true,
    provider: 'test',
    modelLabel: 'test-model',
    parts: [
      { type: 'text', content: text },
      { type: 'tts_loading', content: '' },
    ],
  } as unknown as Message
}

function context(message: Message, overrides: Partial<StopContext> = {}): StopContext {
  const messages = [message]
  const history = {
    messages,
    finishStreamingMessage: vi.fn((id: string) => {
      const found = messages.find((m) => m.id === id)
      if (found) found.isStreaming = false
    }),
    removeMessage: vi.fn((id: string) => {
      const at = messages.findIndex((m) => m.id === id)
      if (at >= 0) messages.splice(at, 1)
    }),
  }
  const chats = {
    activeChatId: 42,
    clearLocalTurnFinished: vi.fn(),
    bumpChatActivity: vi.fn(),
  }
  return {
    history: history as unknown as StopContext['history'],
    chats: chats as unknown as StopContext['chats'],
    isGuest: false,
    guestSessionId: null,
    incognito: false,
    ...overrides,
  }
}

function runningSession(): StreamSession {
  const session = useStreamSession()
  session.abortController = new AbortController()
  session.stopStreaming = vi.fn()
  session.trackId = 555
  session.chatId = 42
  session.indicator.set('generating')
  return session
}

beforeEach(() => {
  vi.clearAllMocks()
})

describe('stopStreamingTurn', () => {
  it('asks the server once when Stop is clicked again while the first is on its way', async () => {
    const session = runningSession()
    const ctx = context(answer('Half an answer'))

    const first = stopStreamingTurn(session, ctx)
    expect(session.stopping.value).toBe(true)
    await stopStreamingTurn(session, ctx)
    await first
    await flushPromises()

    expect(api.stopStream).toHaveBeenCalledTimes(1)
    expect(api.httpClient).toHaveBeenCalledTimes(1)
    expect(session.stopping.value).toBe(false)
  })

  it('cancels a member turn on the server and saves what was written', async () => {
    const session = runningSession()
    const closeStream = session.stopStreaming
    const message = answer('Half an answer')
    const ctx = context(message)

    await stopStreamingTurn(session, ctx)
    await flushPromises()

    expect(closeStream).toHaveBeenCalledOnce()
    expect(api.stopStream).toHaveBeenCalledWith(555, 42)
    expect(api.httpClient).toHaveBeenCalledWith(
      '/api/v1/messages/save-cancelled',
      expect.objectContaining({ method: 'POST' })
    )
    const body = JSON.parse(
      (api.httpClient.mock.calls[0] as unknown as [string, { body: string }])[1].body
    )
    expect(body).toMatchObject({ trackId: 555, chatId: 42, content: 'Half an answer' })
    expect(message.parts.map((p) => p.type)).toEqual(['text'])
    expect(message.isStreaming).toBe(false)
    expect(message.backendMessageId).toBe(901)
    expect(ctx.chats.bumpChatActivity).toHaveBeenCalledWith(42, {
      incrementMessageCount: true,
      firstMessagePreview: 'Half an answer',
    })
    expect(session.processingStatus.value).toBe('')
    expect(session.trackId).toBeUndefined()
    expect(session.chatId).toBeUndefined()
    expect(session.stopStreaming).toBeNull()
  })

  it('accepts the reply of the server to a turn that wrote nothing', async () => {
    const reply = { success: true, messageId: null, topic: 'general', provider: null, model: null }
    api.httpClient.mockImplementationOnce((async (_url: string, options: { schema: ZodType }) =>
      options.schema.parse(reply)) as never)
    const failed = vi.spyOn(console, 'error').mockImplementation(() => undefined)
    const message = answer('')
    const ctx = context(message)

    await stopStreamingTurn(runningSession(), ctx)
    await flushPromises()

    expect(failed).not.toHaveBeenCalled()
    expect(ctx.history.messages).not.toContain(message)
    expect(message.backendMessageId).toBeUndefined()
    failed.mockRestore()
  })

  it('stops a continuation on the server and keeps it in the answer it continues', async () => {
    const session = runningSession()
    session.continuesMessageId = 44
    const message = answer('Earlier text and more')
    message.truncated = false
    message.taskPlan = { trackId: 777 } as Message['taskPlan']
    const ctx = context(message)

    await stopStreamingTurn(session, ctx)
    await flushPromises()

    expect(api.stopStream).toHaveBeenCalledWith(555, 42)
    expect(api.httpClient).not.toHaveBeenCalled()
    expect(message.isStreaming).toBe(false)
    expect(message.truncated).toBe(true)
    expect(ctx.chats.clearLocalTurnFinished).toHaveBeenCalledWith(42)
    expect(ctx.history.messages).toContain(message)
    expect(ctx.chats.bumpChatActivity).not.toHaveBeenCalled()
    expect(session.continuesMessageId).toBeUndefined()
    expect(session.trackId).toBeUndefined()
  })

  it('takes the plan-scoped track id when the session lost its own', async () => {
    const session = runningSession()
    session.trackId = undefined
    const message = answer('Text')
    message.taskPlan = { trackId: 777 } as Message['taskPlan']

    await stopStreamingTurn(session, context(message))

    expect(api.stopStream).toHaveBeenCalledWith(777, 42)
  })

  it('stops a guest turn through the guest endpoint and saves nothing', async () => {
    const session = runningSession()
    const message = answer('Guest text')

    await stopStreamingTurn(
      session,
      context(message, { isGuest: true, guestSessionId: 'guest-session' })
    )
    await flushPromises()

    expect(api.stopGuestStream).toHaveBeenCalledWith('guest-session', 555)
    expect(api.stopStream).not.toHaveBeenCalled()
    expect(api.httpClient).not.toHaveBeenCalled()
  })

  it('saves nothing for an incognito turn', async () => {
    const session = runningSession()

    await stopStreamingTurn(session, context(answer('Secret'), { incognito: true }))
    await flushPromises()

    expect(api.stopStream).toHaveBeenCalledOnce()
    expect(api.httpClient).not.toHaveBeenCalled()
  })

  it('removes an answer that wrote nothing', async () => {
    const session = runningSession()
    const message = answer('   ')
    const ctx = context(message)

    await stopStreamingTurn(session, ctx)

    expect(ctx.history.removeMessage).toHaveBeenCalledWith('answer-1')
    expect(ctx.history.messages).toHaveLength(0)
  })
})

describe('endTurnLocally', () => {
  it('ends the turn here without telling the server', () => {
    const session = runningSession()
    const closeStream = session.stopStreaming
    const signal = session.abortController!.signal
    const message = answer('Text')
    message.taskPlan = { active: true } as Message['taskPlan']
    const ctx = context(message)

    endTurnLocally(session, ctx)

    expect(signal.aborted).toBe(true)
    expect(closeStream).toHaveBeenCalledOnce()
    expect(message.taskPlan?.active).toBe(false)
    expect(message.isStreaming).toBe(false)
    expect(ctx.chats.clearLocalTurnFinished).toHaveBeenCalledWith(42)
    expect(api.stopStream).not.toHaveBeenCalled()
    expect(session.abortController).toBeNull()
    expect(session.processingStatus.value).toBe('')
  })
})
