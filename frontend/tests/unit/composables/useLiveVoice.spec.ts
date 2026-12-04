import { beforeEach, describe, expect, it, vi } from 'vitest'
import { clearLiveAnswers, liveAnswerIds } from '@/services/liveVoice/answers'
import { defineComponent } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { ApiError } from '@/services/api/httpClient'
import { useLiveVoice } from '@/composables/useLiveVoice'

/**
 * Ending a live call before the socket exists must still stop the microphone.
 * Otherwise the composer comes back and the call keeps listening.
 */

const startLiveVoiceSession = vi.hoisted(() => vi.fn())
const endLiveVoiceSession = vi.hoisted(() => vi.fn())
const fetchLiveVoiceOptions = vi.hoisted(() => vi.fn())
const openLiveVoiceAudio = vi.hoisted(() => vi.fn())
const openDirectVoice = vi.hoisted(() => vi.fn())
const addStreamingMessage = vi.hoisted(() => vi.fn(() => 'bubble'))
const claimSpokenMessage = vi.hoisted(() => vi.fn())
const adoptSpokenIds = vi.hoisted(() => vi.fn())
const insertSpokenArtifact = vi.hoisted(() => vi.fn(() => Promise.resolve()))
const loadActiveJobs = vi.hoisted(() => vi.fn(() => Promise.resolve()))
const activeChat = vi.hoisted(() => ({ id: 7 }))

vi.mock('@/services/api/liveVoiceApi', () => ({
  startLiveVoiceSession,
  endLiveVoiceSession,
  fetchLiveVoiceOptions,
  isBudgetError: () => false,
  liveCostBudget: () => null,
  setLiveVoiceConsent: vi.fn(),
}))

vi.mock('@/services/liveVoice/audio', () => ({
  openLiveVoiceAudio,
}))

vi.mock('@/services/liveVoice/webrtc', () => ({
  openDirectVoice,
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ apiBaseUrl: '' }),
}))

vi.mock('@/stores/chats', () => ({
  useChatsStore: () => ({
    get activeChatId() {
      return activeChat.id
    },
    chats: [{ id: 7 }],
    loadChats: vi.fn(),
    setActiveChat: vi.fn(),
    bumpChatActivity: vi.fn(),
  }),
}))

vi.mock('@/stores/history', () => ({
  useHistoryStore: () => ({
    messages: [],
    finishStreamingMessage: vi.fn(),
    updateStreamingMessage: vi.fn(),
    addStreamingMessage,
    claimSpokenMessage,
    adoptSpokenIds,
    insertSpokenArtifact,
    attachSpokenReply: vi.fn(),
  }),
}))

vi.mock('@/stores/incognito', () => ({
  useIncognitoStore: () => ({ active: false }),
}))

vi.mock('@/stores/mediaJobs', () => ({
  useMediaJobsStore: () => ({ loadActive: loadActiveJobs }),
}))

vi.mock('@/stores/usageTaximeter', () => ({
  useUsageTaximeterStore: () => ({ loadSummary: vi.fn() }),
}))

const Harness = defineComponent({
  setup() {
    return useLiveVoice(() => undefined)
  },
  template: '<div />',
})

function deferred<T>() {
  let resolve: (value: T) => void = () => undefined
  const promise = new Promise<T>((done) => {
    resolve = done
  })
  return { promise, resolve }
}

function fakeTrack() {
  const track = {
    readyState: 'live' as 'live' | 'ended',
    stop: vi.fn(),
  }
  track.stop.mockImplementation(() => {
    track.readyState = 'ended'
  })
  return track
}

const session = {
  sessionId: 31,
  chatId: 7,
  wsUrl: 'ws://backend/voice/ws?ticket=one',
  transport: 'websocket',
  audio: { inRate: 24000, outRate: 24000 },
  allowedSeconds: 30,
}

beforeEach(() => {
  startLiveVoiceSession.mockReset()
  endLiveVoiceSession.mockReset()
  openLiveVoiceAudio.mockReset()
  openDirectVoice.mockReset()
  addStreamingMessage.mockClear()
  addStreamingMessage.mockImplementation(() => 'bubble')
  claimSpokenMessage.mockClear()
  adoptSpokenIds.mockClear()
  insertSpokenArtifact.mockClear()
  loadActiveJobs.mockClear()
  activeChat.id = 7
  endLiveVoiceSession.mockResolvedValue({})
  fetchLiveVoiceOptions.mockResolvedValue({
    available: true,
    consentGiven: true,
    budgetExhausted: false,
    models: [{ id: 4, provider: 'OpenAI', name: 'GPT Live' }],
    defaultModelId: 4,
    estimatedSecondsLeft: 120,
  })
  vi.stubGlobal(
    'AudioContext',
    class {
      state = 'running'
      resume() {
        return Promise.resolve()
      }
      close() {
        this.state = 'closed'
        return Promise.resolve()
      }
    }
  )
})

describe('useLiveVoice hang-up', () => {
  it('stops the microphone when the call is ended before the session exists', async () => {
    const track = fakeTrack()
    const mic = deferred<{ getTracks: () => (typeof track)[] }>()
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: vi.fn(() => mic.promise) },
    })
    const started = deferred<typeof session>()
    startLiveVoiceSession.mockReturnValue(started.promise)

    const wrapper = mount(Harness)
    const pending = wrapper.vm.press()
    mic.resolve({ getTracks: () => [track] })
    await flushPromises()
    expect(wrapper.vm.phase).toBe('connecting')
    expect(startLiveVoiceSession).toHaveBeenCalledOnce()
    expect(track.stop).not.toHaveBeenCalled()

    const ending = wrapper.vm.end()
    await flushPromises()
    expect(track.stop).toHaveBeenCalled()
    expect(track.readyState).toBe('ended')

    started.resolve(session)
    await pending
    await ending
    await flushPromises()

    expect(openLiveVoiceAudio).not.toHaveBeenCalled()
    expect(endLiveVoiceSession).toHaveBeenCalledWith(31, 'user_end')
    expect(wrapper.vm.phase).toBe('idle')
    expect(wrapper.vm.active).toBe(false)
    expect(openLiveVoiceAudio).not.toHaveBeenCalled()
  })

  it('closes a socket that opens after End and ignores speech once the composer is back', async () => {
    const track = fakeTrack()
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: vi.fn().mockResolvedValue({ getTracks: () => [track] }) },
    })
    startLiveVoiceSession.mockResolvedValue(session)
    const opened = deferred<{ close: () => void; sendEnd: () => void; setMuted: () => void }>()
    const close = vi.fn()
    openLiveVoiceAudio.mockImplementation(
      (input: {
        signal?: AbortSignal
        handlers: { onTranscript: (role: string, text: string, final: boolean) => void }
      }) => {
        input.signal?.addEventListener('abort', () => close())
        return opened.promise.then((audio) => {
          input.handlers.onTranscript('user', 'still listening', true)
          return audio
        })
      }
    )

    const wrapper = mount(Harness)
    const pending = wrapper.vm.press()
    await flushPromises()
    expect(openLiveVoiceAudio).toHaveBeenCalledOnce()
    expect(wrapper.vm.phase).toBe('connecting')

    await wrapper.vm.end()
    expect(wrapper.vm.phase).toBe('idle')
    expect(wrapper.vm.active).toBe(false)
    expect(openLiveVoiceAudio.mock.calls[0]?.[0].signal.aborted).toBe(true)
    expect(close).toHaveBeenCalled()
    expect(track.readyState).toBe('ended')

    opened.resolve({ close, sendEnd: vi.fn(), setMuted: vi.fn() })
    await pending
    await flushPromises()

    expect(wrapper.vm.phase).toBe('idle')
    expect(wrapper.vm.active).toBe(false)
    expect(addStreamingMessage).not.toHaveBeenCalled()
    expect(close).toHaveBeenCalled()
  })

  it('ends a connected call by closing the microphone and the server session', async () => {
    const track = fakeTrack()
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: vi.fn().mockResolvedValue({ getTracks: () => [track] }) },
    })
    startLiveVoiceSession.mockResolvedValue(session)
    const close = vi.fn()
    const sendEnd = vi.fn()
    openLiveVoiceAudio.mockResolvedValue({ close, sendEnd, setMuted: vi.fn() })

    const wrapper = mount(Harness)
    await wrapper.vm.press()
    await flushPromises()
    expect(wrapper.vm.phase).toBe('connecting')

    await wrapper.vm.end()
    expect(sendEnd).toHaveBeenCalledOnce()
    expect(close).toHaveBeenCalledOnce()
    expect(track.readyState).toBe('ended')
    expect(endLiveVoiceSession).toHaveBeenCalledWith(31, 'user_end')
    expect(wrapper.vm.phase).toBe('idle')
    expect(wrapper.vm.active).toBe(false)
  })

  it('attaches the saved message id so the bubble actions can show', async () => {
    const track = fakeTrack()
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: vi.fn().mockResolvedValue({ getTracks: () => [track] }) },
    })
    startLiveVoiceSession.mockResolvedValue(session)
    let nextBubble = 0
    clearLiveAnswers()
    addStreamingMessage.mockImplementation(() => `bubble-${++nextBubble}`)
    let handlers: {
      onReady: () => void
      onTranscript: (
        role: 'user' | 'assistant',
        text: string,
        final: boolean,
        answer?: boolean
      ) => void
      onStored: (role: 'user' | 'assistant', messageId: number, text: string) => void
    }
    openLiveVoiceAudio.mockImplementation(
      async (input: {
        handlers: {
          onReady: () => void
          onTranscript: (
            role: 'user' | 'assistant',
            text: string,
            final: boolean,
            answer?: boolean
          ) => void
          onStored: (role: 'user' | 'assistant', messageId: number, text: string) => void
        }
      }) => {
        handlers = input.handlers
        return { close: vi.fn(), sendEnd: vi.fn(), setMuted: vi.fn() }
      }
    )

    const wrapper = mount(Harness)
    await wrapper.vm.press()
    await flushPromises()
    handlers!.onReady()
    handlers!.onTranscript('user', 'Hello', true)
    handlers!.onStored('user', 41, 'Hello')
    handlers!.onTranscript('assistant', 'Hi there', true)
    handlers!.onStored('assistant', 42, 'Hi there')
    handlers!.onTranscript('assistant', 'Berlin.', true, true)

    // Only what Synaplan answered opens the chat on the call screen.
    expect([...liveAnswerIds.value]).toEqual(['bubble-3'])
    expect(claimSpokenMessage).toHaveBeenCalledWith('user', 41, 'Hello')
    expect(claimSpokenMessage).toHaveBeenCalledWith('assistant', 42, 'Hi there')

    await wrapper.vm.end()
    expect(adoptSpokenIds).toHaveBeenCalledWith(7, ['bubble-1', 'bubble-2', 'bubble-3'])
    expect(wrapper.vm.phase).toBe('idle')
  })

  it('ends the backend session when the socket closes before the sidecar redeemed the ticket', async () => {
    const track = fakeTrack()
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: vi.fn().mockResolvedValue({ getTracks: () => [track] }) },
    })
    startLiveVoiceSession.mockResolvedValue(session)
    let handlers: { onSocketClosed: () => void }
    openLiveVoiceAudio.mockImplementation(async (input: { handlers: typeof handlers }) => {
      handlers = input.handlers
      return { close: vi.fn(), sendEnd: vi.fn(), setMuted: vi.fn() }
    })

    const wrapper = mount(Harness)
    await wrapper.vm.press()
    await flushPromises()
    expect(wrapper.vm.phase).toBe('connecting')

    handlers!.onSocketClosed()
    await flushPromises()

    expect(wrapper.vm.phase).toBe('ended')
    expect(wrapper.vm.reason).toBe('network_lost')
    expect(endLiveVoiceSession).toHaveBeenCalledWith(31, 'provider_error')
  })

  it('dials a dropped call again by itself and gives up after three tries in a row', async () => {
    const tracks: ReturnType<typeof fakeTrack>[] = []
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: {
        getUserMedia: vi.fn(async () => {
          const track = fakeTrack()
          tracks.push(track)
          return { getTracks: () => [track] }
        }),
      },
    })
    startLiveVoiceSession.mockResolvedValue(session)
    let handlers: { onReady: () => void; onSocketClosed: () => void }
    openLiveVoiceAudio.mockImplementation(async (input: { handlers: typeof handlers }) => {
      handlers = input.handlers
      return { close: vi.fn(), sendEnd: vi.fn(), setMuted: vi.fn() }
    })
    vi.useFakeTimers()
    try {
      const wrapper = mount(Harness)
      await wrapper.vm.press()
      await flushPromises()
      handlers!.onReady()
      expect(wrapper.vm.phase).toBe('listening')

      handlers!.onSocketClosed()
      expect(wrapper.vm.phase).toBe('connecting')
      expect(wrapper.vm.redialing).toBe(true)
      expect(tracks[0]!.stop).toHaveBeenCalled()
      expect(endLiveVoiceSession).toHaveBeenCalledWith(31, 'provider_error')

      await vi.advanceTimersByTimeAsync(600)
      await flushPromises()
      expect(startLiveVoiceSession).toHaveBeenCalledTimes(2)
      handlers!.onReady()
      expect(wrapper.vm.phase).toBe('listening')
      expect(wrapper.vm.redialing).toBe(false)

      for (let attempt = 0; attempt < 2; attempt += 1) {
        handlers!.onSocketClosed()
        expect(wrapper.vm.phase).toBe('connecting')
        await vi.advanceTimersByTimeAsync(6000)
        await flushPromises()
        handlers!.onReady()
      }
      expect(startLiveVoiceSession).toHaveBeenCalledTimes(4)

      handlers!.onSocketClosed()
      expect(wrapper.vm.phase).toBe('ended')
      expect(wrapper.vm.reason).toBe('network_lost')
      expect(tracks.every((track) => track.readyState === 'ended')).toBe(true)
    } finally {
      vi.useRealTimers()
    }
  })

  it('does not dial again once the person ended the call', async () => {
    const track = fakeTrack()
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: vi.fn().mockResolvedValue({ getTracks: () => [track] }) },
    })
    startLiveVoiceSession.mockResolvedValue(session)
    let handlers: { onReady: () => void; onSocketClosed: () => void }
    openLiveVoiceAudio.mockImplementation(async (input: { handlers: typeof handlers }) => {
      handlers = input.handlers
      return { close: vi.fn(), sendEnd: vi.fn(), setMuted: vi.fn() }
    })
    vi.useFakeTimers()
    try {
      const wrapper = mount(Harness)
      await wrapper.vm.press()
      await flushPromises()
      handlers!.onReady()
      handlers!.onSocketClosed()
      expect(wrapper.vm.redialing).toBe(true)

      await wrapper.vm.end()
      await vi.advanceTimersByTimeAsync(10_000)
      await flushPromises()

      expect(wrapper.vm.phase).toBe('idle')
      expect(startLiveVoiceSession).toHaveBeenCalledTimes(1)
    } finally {
      vi.useRealTimers()
    }
  })

  it('dials again when the provider ends a running call, three times per call', async () => {
    const track = fakeTrack()
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: vi.fn().mockResolvedValue({ getTracks: () => [track] }) },
    })
    startLiveVoiceSession.mockResolvedValue(session)
    let handlers: {
      onReady: () => void
      onEnded: (reason: string) => void
      onTranscript: (role: 'user' | 'assistant', text: string, final: boolean) => void
    }
    openLiveVoiceAudio.mockImplementation(async (input: { handlers: typeof handlers }) => {
      handlers = input.handlers
      return { close: vi.fn(), sendEnd: vi.fn(), setMuted: vi.fn() }
    })
    vi.useFakeTimers()
    try {
      const wrapper = mount(Harness)
      await wrapper.vm.press()
      await flushPromises()
      handlers!.onReady()

      for (let drop = 0; drop < 3; drop += 1) {
        handlers!.onEnded('provider_error')
        expect(wrapper.vm.phase).toBe('connecting')
        expect(wrapper.vm.redialing).toBe(true)
        await vi.advanceTimersByTimeAsync(600)
        await flushPromises()
        handlers!.onReady()
        // A turn refills the tries in a row, not the drops this call may take.
        handlers!.onTranscript('user', 'Still there?', true)
      }
      expect(startLiveVoiceSession).toHaveBeenCalledTimes(4)

      handlers!.onEnded('provider_error')
      expect(wrapper.vm.phase).toBe('ended')
      expect(wrapper.vm.reason).toBe('provider_error')
      expect(wrapper.vm.redialing).toBe(false)
    } finally {
      vi.useRealTimers()
    }
  })

  it('does not dial again when the call ended on its limit', async () => {
    const track = fakeTrack()
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: vi.fn().mockResolvedValue({ getTracks: () => [track] }) },
    })
    startLiveVoiceSession.mockResolvedValue(session)
    let handlers: { onReady: () => void; onEnded: (reason: string) => void }
    openLiveVoiceAudio.mockImplementation(async (input: { handlers: typeof handlers }) => {
      handlers = input.handlers
      return { close: vi.fn(), sendEnd: vi.fn(), setMuted: vi.fn() }
    })

    const wrapper = mount(Harness)
    await wrapper.vm.press()
    await flushPromises()
    handlers!.onReady()
    handlers!.onEnded('max_duration')

    expect(wrapper.vm.phase).toBe('ended')
    expect(wrapper.vm.reason).toBe('max_duration')
    expect(startLiveVoiceSession).toHaveBeenCalledTimes(1)
  })

  it('maps a 409 VOICE_BUSY response to the busy terminal state instead of provider_error', async () => {
    const track = fakeTrack()
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: vi.fn().mockResolvedValue({ getTracks: () => [track] }) },
    })
    startLiveVoiceSession.mockRejectedValue(
      new ApiError(409, 'A live conversation is already open.', 'VOICE_BUSY')
    )

    const wrapper = mount(Harness)
    await wrapper.vm.press()
    await flushPromises()

    expect(wrapper.vm.phase).toBe('ended')
    expect(wrapper.vm.reason).toBe('busy')
    expect(wrapper.vm.terminalAction).toBe('talk_again')
  })
})

describe('useLiveVoice made media', () => {
  async function connect() {
    const track = fakeTrack()
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: vi.fn().mockResolvedValue({ getTracks: () => [track] }) },
    })
    startLiveVoiceSession.mockResolvedValue(session)
    let handlers: { onReady: () => void; onArtifact: (artifact: unknown) => void }
    openLiveVoiceAudio.mockImplementation(async (input: { handlers: typeof handlers }) => {
      handlers = input.handlers
      return { close: vi.fn(), sendEnd: vi.fn(), setMuted: vi.fn() }
    })
    const wrapper = mount(Harness)
    await wrapper.vm.press()
    await flushPromises()
    handlers!.onReady()
    return { wrapper, handlers: handlers! }
  }

  it('shows a picture that is still rendering in the call chat and in the jobs tray', async () => {
    const { wrapper, handlers } = await connect()
    const artifact = { type: 'image', state: 'running', messageId: 55 }

    handlers.onArtifact(artifact)
    await flushPromises()

    expect(insertSpokenArtifact).toHaveBeenCalledWith(artifact)
    expect(loadActiveJobs).toHaveBeenCalledOnce()
    await wrapper.vm.end()
  })

  it('keeps a stored picture out of another chat the person opened during the call', async () => {
    const { wrapper, handlers } = await connect()
    activeChat.id = 8

    handlers.onArtifact({ type: 'image', state: 'completed', messageId: 55 })
    await flushPromises()

    expect(insertSpokenArtifact).not.toHaveBeenCalled()
    await wrapper.vm.end()
  })
})
