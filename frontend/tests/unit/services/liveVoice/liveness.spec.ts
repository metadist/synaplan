import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const keepAwake = vi.hoisted(() => vi.fn(() => Promise.resolve()))
const allowSleep = vi.hoisted(() => vi.fn(() => Promise.resolve()))

vi.mock('@capacitor-community/keep-awake', () => ({
  KeepAwake: {
    keepAwake,
    allowSleep,
  },
}))
import type { LiveVoiceSocketHandlers } from '@/services/liveVoice/audio'
import { whileCurrent } from '@/services/liveVoice/handlers'
import { carriesSignal, guardMic, LIVE_MIC_CONSTRAINTS } from '@/services/liveVoice/micGuard'
import { HEARTBEAT_MISSES, watchHeartbeat } from '@/services/liveVoice/socket'
import { MAX_REDIALS, redialDelay } from '@/services/liveVoice/redial'
import { liveShownPhase, liveStatusKeys } from '@/services/liveVoice/status'
import { keepScreenAwake } from '@/services/liveVoice/wakeLock'

/**
 * A call that looks alive while nobody hears the caller: the socket is open
 * without a peer, or the microphone stopped without an event the page
 * handled. Each case here is one way that happened.
 */

class FakeSocket extends EventTarget {
  readyState = 1
  sent: string[] = []
  send(data: string) {
    this.sent.push(data)
  }
  receive(data: unknown) {
    this.dispatchEvent(new MessageEvent('message', { data }))
  }
}

class FakeTrack extends EventTarget {
  readyState: 'live' | 'ended' = 'live'
  muted = false
  stop = vi.fn(() => {
    this.readyState = 'ended'
  })
  end() {
    this.readyState = 'ended'
    this.dispatchEvent(new Event('ended'))
  }
}

class FakeContext extends EventTarget {
  state = 'running'
  resume = vi.fn(() => {
    this.state = 'running'
    this.dispatchEvent(new Event('statechange'))
    return Promise.resolve()
  })
  become(state: string) {
    this.state = state
    this.dispatchEvent(new Event('statechange'))
  }
}

function fakeStream(track = new FakeTrack()) {
  const stream = { getAudioTracks: () => [track], getTracks: () => [track] }
  return { track, stream: stream as unknown as MediaStream }
}

function setVisibility(state: 'visible' | 'hidden') {
  Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => state })
  document.dispatchEvent(new Event('visibilitychange'))
}

const READY = JSON.stringify({ type: 'ready', heartbeat: true })

beforeEach(() => {
  vi.useFakeTimers()
  setVisibility('visible')
})

afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

describe('live voice heartbeat', () => {
  it('stays quiet towards a relay that never offered to answer', () => {
    const socket = new FakeSocket()
    const onDead = vi.fn()
    watchHeartbeat(socket as unknown as WebSocket, onDead, 1000)

    socket.receive(JSON.stringify({ type: 'ready' }))
    vi.advanceTimersByTime(60_000)

    expect(socket.sent).toEqual([])
    expect(onDead).not.toHaveBeenCalled()
  })

  it('ends a call whose relay stopped answering', () => {
    const socket = new FakeSocket()
    const onDead = vi.fn()
    watchHeartbeat(socket as unknown as WebSocket, onDead, 1000)

    socket.receive(READY)
    vi.advanceTimersByTime(HEARTBEAT_MISSES * 1000)
    expect(onDead).not.toHaveBeenCalled()
    vi.advanceTimersByTime(1000)

    expect(onDead).toHaveBeenCalledTimes(1)
    expect(socket.sent).toHaveLength(HEARTBEAT_MISSES)
    expect(socket.sent[0]).toBe('{"type":"ping"}')

    vi.advanceTimersByTime(10_000)
    expect(onDead).toHaveBeenCalledTimes(1)
  })

  it('counts any frame from the relay as an answer', () => {
    const socket = new FakeSocket()
    const onDead = vi.fn()
    watchHeartbeat(socket as unknown as WebSocket, onDead, 1000)
    socket.receive(READY)

    for (let second = 0; second < 30; second += 1) {
      vi.advanceTimersByTime(1000)
      socket.receive(second % 2 === 0 ? new ArrayBuffer(4) : '{"type":"pong"}')
    }

    expect(onDead).not.toHaveBeenCalled()
  })

  it('stops asking once the socket closed', () => {
    const socket = new FakeSocket()
    const onDead = vi.fn()
    watchHeartbeat(socket as unknown as WebSocket, onDead, 1000)
    socket.receive(READY)

    socket.dispatchEvent(new Event('close'))
    vi.advanceTimersByTime(60_000)

    expect(socket.sent).toEqual([])
    expect(onDead).not.toHaveBeenCalled()
  })
})

describe('live voice microphone guard', () => {
  function setup(frames = true) {
    const context = new FakeContext()
    const first = fakeStream()
    const next = fakeStream()
    const getUserMedia = vi.fn(() => Promise.resolve(next.stream))
    vi.stubGlobal('navigator', { mediaDevices: { getUserMedia } })
    const onInterrupted = vi.fn()
    const onMic = vi.fn()
    const guard = guardMic({
      context: context as unknown as AudioContext,
      mic: first.stream,
      frames,
      onInterrupted,
      onMic,
    })
    return { context, first, next, getUserMedia, onInterrupted, onMic, guard }
  }

  it('resumes a context the system interrupted and says so meanwhile', async () => {
    const { context, onInterrupted, guard } = setup(false)
    context.resume.mockImplementationOnce(() => Promise.resolve())

    context.become('interrupted')
    expect(onInterrupted).toHaveBeenLastCalledWith(true)
    expect(context.resume).toHaveBeenCalledTimes(1)

    context.become('running')
    expect(onInterrupted).toHaveBeenLastCalledWith(false)
    guard.stop()
  })

  it('takes the microphone again after its track ended', async () => {
    const { first, next, getUserMedia, onInterrupted, onMic, guard } = setup(false)

    first.track.end()
    expect(onInterrupted).toHaveBeenLastCalledWith(true)
    await vi.advanceTimersByTimeAsync(0)

    expect(getUserMedia).toHaveBeenCalledWith(LIVE_MIC_CONSTRAINTS)
    expect(onMic).toHaveBeenCalledWith(next.stream)
    expect(first.track.stop).toHaveBeenCalled()
    expect(onInterrupted).toHaveBeenLastCalledWith(false)

    guard.stop()
    expect(next.track.stop).toHaveBeenCalled()
  })

  it('stops a microphone that arrives after the call ended', async () => {
    const { first, next, onMic, guard } = setup(false)

    first.track.end()
    guard.stop()
    await vi.advanceTimersByTimeAsync(0)

    expect(next.track.stop).toHaveBeenCalled()
    expect(onMic).not.toHaveBeenCalled()
  })

  it('does not take the microphone while the page is hidden', async () => {
    const { first, getUserMedia, guard } = setup(false)

    setVisibility('hidden')
    first.track.end()
    await vi.advanceTimersByTimeAsync(5000)
    expect(getUserMedia).not.toHaveBeenCalled()

    setVisibility('visible')
    await vi.advanceTimersByTimeAsync(0)
    expect(getUserMedia).toHaveBeenCalledTimes(1)
    guard.stop()
  })

  it('notices capture frames that stopped and takes a silent microphone again', async () => {
    const { getUserMedia, onInterrupted, guard } = setup(true)

    guard.frame()
    await vi.advanceTimersByTimeAsync(1000)
    expect(onInterrupted).not.toHaveBeenCalled()

    await vi.advanceTimersByTimeAsync(2000)
    expect(onInterrupted).toHaveBeenLastCalledWith(true)
    expect(getUserMedia).not.toHaveBeenCalled()

    await vi.advanceTimersByTimeAsync(2000)
    expect(getUserMedia).toHaveBeenCalledTimes(1)

    guard.frame()
    await vi.advanceTimersByTimeAsync(1000)
    expect(onInterrupted).toHaveBeenLastCalledWith(false)
    guard.stop()
  })

  it('keeps trying by itself, with a pause that grows', async () => {
    const { first, getUserMedia, onInterrupted, guard } = setup(false)
    getUserMedia.mockImplementation(() => Promise.reject(new Error('busy')))

    first.track.end()
    await vi.advanceTimersByTimeAsync(0)
    expect(getUserMedia).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(2000)
    expect(getUserMedia).toHaveBeenCalledTimes(2)
    await vi.advanceTimersByTimeAsync(3000)
    expect(getUserMedia).toHaveBeenCalledTimes(2)
    await vi.advanceTimersByTimeAsync(1000)
    expect(getUserMedia).toHaveBeenCalledTimes(3)
    expect(onInterrupted).toHaveBeenLastCalledWith(true)

    await vi.advanceTimersByTimeAsync(120_000)
    expect(getUserMedia.mock.calls.length).toBeLessThan(12)
    guard.stop()
  })

  it('replaces a microphone that stays muted', async () => {
    const { first, getUserMedia, onInterrupted, guard } = setup(false)

    first.track.muted = true
    first.track.dispatchEvent(new Event('mute'))
    expect(onInterrupted).toHaveBeenLastCalledWith(true)
    await vi.advanceTimersByTimeAsync(3000)
    expect(getUserMedia).not.toHaveBeenCalled()

    await vi.advanceTimersByTimeAsync(1000)
    expect(getUserMedia).toHaveBeenCalledTimes(1)
    expect(onInterrupted).toHaveBeenLastCalledWith(false)
    guard.stop()
  })

  it('does nothing after the call ended', async () => {
    const { context, first, getUserMedia, onInterrupted, guard } = setup(true)

    guard.stop()
    context.become('suspended')
    first.track.end()
    guard.wake()
    await vi.advanceTimersByTimeAsync(10_000)

    expect(onInterrupted).not.toHaveBeenCalled()
    expect(getUserMedia).not.toHaveBeenCalled()
    expect(context.resume).not.toHaveBeenCalled()
  })
})

describe('live voice analyser samples', () => {
  it('tells a capturing microphone from a track that delivers nothing', () => {
    expect(carriesSignal(new Uint8Array(256).fill(128))).toBe(false)
    const noisy = new Uint8Array(256).fill(128)
    noisy[40] = 129
    expect(carriesSignal(noisy)).toBe(true)
  })
})

describe('live voice screen lock', () => {
  it('holds the screen awake, takes the lock again on return and lets go at the end', async () => {
    const sentinels: { released: boolean; release: ReturnType<typeof vi.fn> }[] = []
    const request = vi.fn(() => {
      const sentinel = {
        released: false,
        release: vi.fn(() => {
          sentinel.released = true
          return Promise.resolve()
        }),
      }
      sentinels.push(sentinel)
      return Promise.resolve(sentinel)
    })
    vi.stubGlobal('navigator', { wakeLock: { request } })

    const release = keepScreenAwake()
    await vi.advanceTimersByTimeAsync(0)
    expect(request).toHaveBeenCalledWith('screen')

    setVisibility('hidden')
    sentinels[0]!.released = true
    setVisibility('visible')
    await vi.advanceTimersByTimeAsync(0)
    expect(request).toHaveBeenCalledTimes(2)

    release()
    expect(sentinels[1]!.release).toHaveBeenCalled()
    setVisibility('visible')
    expect(request).toHaveBeenCalledTimes(2)
  })

  it('changes nothing in a browser without the lock', () => {
    vi.stubGlobal('navigator', {})
    expect(() => keepScreenAwake()()).not.toThrow()
  })

  it('turns the phone auto-lock off in the app and allows sleep when the call ends', async () => {
    keepAwake.mockClear()
    allowSleep.mockClear()
    vi.stubGlobal('navigator', {
      userAgent: 'Synaplan Mobile V1.0',
      wakeLock: {
        request: () => Promise.resolve({ released: false, release: () => Promise.resolve() }),
      },
    })

    const release = keepScreenAwake()
    await vi.advanceTimersByTimeAsync(0)
    expect(keepAwake).toHaveBeenCalledOnce()

    release()
    await vi.advanceTimersByTimeAsync(0)
    expect(allowSleep).toHaveBeenCalledOnce()
  })

  it('stays quiet when the installed app has no keep-awake plugin yet', async () => {
    keepAwake.mockRejectedValueOnce(new Error('not implemented'))
    vi.stubGlobal('navigator', { userAgent: 'Synaplan Mobile V1.0' })

    const release = keepScreenAwake()
    await vi.advanceTimersByTimeAsync(0)
    expect(() => release()).not.toThrow()
  })
})

describe('live voice status line', () => {
  const base = {
    wrappingUp: false,
    micInterrupted: false,
    redialing: false,
    terminalKey: 'terminal.key',
  }

  it('names an interrupted microphone before listening, thinking and speaking', () => {
    for (const phase of ['listening', 'thinking', 'speaking'] as const) {
      expect(liveStatusKeys({ ...base, phase, micInterrupted: true })).toEqual({
        status: 'chatInput.liveVoice.micInterrupted',
        hint: 'chatInput.liveVoice.micInterruptedHint',
      })
    }
  })

  it('says a typed message is worked on, whatever the call plays meanwhile', () => {
    for (const phase of ['listening', 'thinking', 'speaking'] as const) {
      expect(liveStatusKeys({ ...base, phase, working: true })).toEqual({
        status: 'chatInput.liveVoice.working',
        hint: '',
      })
      expect(liveShownPhase(phase, true)).toBe('thinking')
      expect(liveShownPhase(phase, false)).toBe(phase)
    }
    expect(
      liveStatusKeys({ ...base, phase: 'speaking', working: true, micInterrupted: true })
    ).toEqual({
      status: 'chatInput.liveVoice.micInterrupted',
      hint: 'chatInput.liveVoice.micInterruptedHint',
    })
  })

  it('does not say a message is worked on while the call connects or ends', () => {
    for (const phase of ['connecting', 'ending', 'ended', 'idle'] as const) {
      expect(liveStatusKeys({ ...base, phase, working: true }).status).not.toBe(
        'chatInput.liveVoice.working'
      )
      expect(liveShownPhase(phase, true)).toBe(phase)
    }
  })

  it('keeps the connecting, ending and ended lines', () => {
    const interrupted = { ...base, micInterrupted: true }
    expect(liveStatusKeys({ ...interrupted, phase: 'connecting' }).status).toBe(
      'chatInput.liveVoice.connecting'
    )
    expect(liveStatusKeys({ ...base, phase: 'connecting', redialing: true })).toEqual({
      status: 'chatInput.liveVoice.reconnecting',
      hint: 'chatInput.liveVoice.reconnectingHint',
    })
    expect(liveStatusKeys({ ...interrupted, phase: 'ending', wrappingUp: true }).status).toBe(
      'chatInput.liveVoice.wrappingUp'
    )
    expect(liveStatusKeys({ ...interrupted, phase: 'ended' }).status).toBe('terminal.key')
    expect(liveStatusKeys({ ...base, phase: 'thinking' }).status).toBe(
      'chatInput.liveVoice.thinking'
    )
    expect(liveStatusKeys({ ...base, phase: 'listening' })).toEqual({
      status: 'chatInput.liveVoice.listening',
      hint: '',
    })
  })
})

describe('live voice call handlers', () => {
  it('drops a frame that belongs to an earlier call', () => {
    let current = true
    const onState = vi.fn()
    const handlers = whileCurrent(() => current, { onState } as unknown as LiveVoiceSocketHandlers)

    handlers.onState('thinking')
    current = false
    handlers.onState('speaking')

    expect(onState).toHaveBeenCalledTimes(1)
    expect(onState).toHaveBeenCalledWith('thinking')
  })
})

describe('live voice redial', () => {
  it('waits a little longer before each try', () => {
    const delays = Array.from({ length: MAX_REDIALS }, (_, attempt) => redialDelay(attempt))
    expect(delays).toEqual([...delays].sort((a, b) => a - b))
    expect(delays[0]).toBeGreaterThan(0)
    expect(redialDelay(99)).toBe(delays[delays.length - 1])
  })
})
