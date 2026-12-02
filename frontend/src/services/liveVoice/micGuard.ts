export const LIVE_MIC_CONSTRAINTS: MediaStreamConstraints = {
  audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true },
}

const TICK_MS = 1_000

/** Seconds without a capture frame before the microphone counts as interrupted. */
const STALLED_TICKS = 2

/** Seconds a microphone that looks fine may stay silent before it is taken again. */
const ZOMBIE_TICKS = 4

/** The longest pause between two tries to take the microphone again, in seconds. */
const MAX_WAIT_TICKS = 30

const TRACK_EVENTS = ['mute', 'unmute', 'ended'] as const
const WINDOW_EVENTS = ['pageshow', 'focus', 'online'] as const

export interface MicGuard {
  /** One capture frame arrived. */
  frame: () => void
  /** Something hints at a stopped context; check and recover. */
  wake: () => void
  stop: () => void
}

function stopStream(stream: MediaStream | null): void {
  stream?.getTracks().forEach((track) => track.stop())
}

/** Swaps the microphone under a node that reads from it. */
export function swapMicSource(
  context: AudioContext,
  old: MediaStreamAudioSourceNode,
  stream: MediaStream,
  target: AudioNode
): MediaStreamAudioSourceNode {
  old.disconnect()
  const source = context.createMediaStreamSource(stream)
  source.connect(target)
  return source
}

interface MicGuardInput {
  context: AudioContext
  mic: MediaStream
  /** The capture path reports frames; without them only context and track are watched. */
  frames: boolean
  onInterrupted: (interrupted: boolean) => void
  onMic: (stream: MediaStream) => void
}

class Guard implements MicGuard {
  private stream: MediaStream
  private taken: MediaStream | null = null
  private stopped = false
  private interrupted = false
  private taking = false
  private frames = 0
  private silent = 0
  private retakes = 0
  private wait = 0
  private readonly timer: ReturnType<typeof setInterval>

  constructor(private readonly input: MicGuardInput) {
    this.stream = input.mic
    this.timer = setInterval(this.tick, TICK_MS)
    this.watch()
    input.context.addEventListener('statechange', this.wake)
    document.addEventListener('visibilitychange', this.wake)
    WINDOW_EVENTS.forEach((name) => window.addEventListener(name, this.wake))
  }

  frame = (): void => {
    this.frames += 1
  }

  wake = (): void => {
    this.report()
    if (this.interrupted) this.recover()
  }

  stop = (): void => {
    if (this.stopped) return
    this.stopped = true
    clearInterval(this.timer)
    this.unwatch()
    this.input.context.removeEventListener('statechange', this.wake)
    document.removeEventListener('visibilitychange', this.wake)
    WINDOW_EVENTS.forEach((name) => window.removeEventListener(name, this.wake))
    stopStream(this.taken)
    this.taken = null
  }

  private tick = (): void => {
    if (!visible()) return
    const quiet = this.track()?.muted === true || (this.input.frames && this.frames === 0)
    this.silent = quiet ? this.silent + 1 : 0
    this.frames = 0
    this.wait = Math.max(0, this.wait - 1)
    this.wake()
  }

  private track(): MediaStreamTrack | undefined {
    return this.stream.getAudioTracks()[0]
  }

  private healthy(): boolean {
    const current = this.track()
    return (
      this.input.context.state === 'running' &&
      current?.readyState === 'live' &&
      !current.muted &&
      this.silent < STALLED_TICKS
    )
  }

  private report = (): void => {
    if (this.stopped) return
    const next = !this.healthy()
    if (!next) {
      this.retakes = 0
      this.wait = 0
    }
    if (next === this.interrupted) return
    this.interrupted = next
    this.input.onInterrupted(next)
  }

  private watch(): void {
    TRACK_EVENTS.forEach((name) => this.track()?.addEventListener(name, this.wake))
  }

  private unwatch(): void {
    TRACK_EVENTS.forEach((name) => this.track()?.removeEventListener(name, this.wake))
  }

  /**
   * Nobody has to press anything: the context is resumed, and a track that
   * ended or stayed silent is replaced. A refused try is repeated after a
   * pause that doubles up to MAX_WAIT_TICKS.
   */
  private recover(): void {
    if (this.stopped || !visible()) return
    const state = this.input.context.state
    if (state !== 'running' && state !== 'closed') {
      void this.input.context.resume().then(this.report, () => undefined)
    }
    const gone = this.track()?.readyState !== 'live'
    const zombie = state === 'running' && this.silent >= ZOMBIE_TICKS
    if ((!gone && !zombie) || this.wait > 0) return
    this.retakes += 1
    this.wait = Math.min(2 ** this.retakes, MAX_WAIT_TICKS)
    void this.retake()
  }

  private async retake(): Promise<void> {
    if (this.taking || this.stopped) return
    this.taking = true
    try {
      const next = await navigator.mediaDevices.getUserMedia(LIVE_MIC_CONSTRAINTS)
      if (this.stopped) {
        stopStream(next)
        return
      }
      this.unwatch()
      stopStream(this.stream)
      this.stream = next
      this.taken = next
      this.silent = 0
      this.watch()
      this.input.onMic(next)
    } catch {
      // The microphone stays lost for now. The next try follows after the pause.
    } finally {
      this.taking = false
      this.report()
    }
  }
}

function visible(): boolean {
  return document.visibilityState !== 'hidden'
}

/**
 * A phone call, Siri, a headset that disconnects or a trip to another app
 * stops the microphone without ending the call. The page then shows a
 * listening call that hears nothing. The guard watches the audio context,
 * the microphone track and the capture frames, says when the microphone is
 * interrupted, and brings it back by itself: it resumes the context and,
 * when the track is gone or stays silent, takes the microphone again.
 *
 * It takes the microphone only while the page is visible, and every stream
 * it took is stopped with the call.
 */
export function guardMic(input: MicGuardInput): MicGuard {
  return new Guard(input)
}

/**
 * A microphone that still captures always carries some noise. Samples that
 * all sit exactly on the centre line come from a track that delivers
 * nothing while it still reports itself live.
 */
export function carriesSignal(samples: Uint8Array): boolean {
  return samples.some((value) => value !== 128)
}
