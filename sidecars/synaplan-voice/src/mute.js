export const MUTE_TAIL_MS = 2000
const FRAME_MS = 100

/**
 * Mute must never swallow what the person just said. A provider closes a
 * spoken turn on the silence after it, and a relay client stops sending
 * audio the moment it mutes. So the provider gets quiet audio for a short
 * tail first, and is told about the mute only after that.
 *
 * `sendSilence` is null on a direct connection: the disabled microphone
 * track is the silence there.
 */
export function createMuteTail({ rate, sendSilence, mute, unmute, tailMs = MUTE_TAIL_MS, frameMs = FRAME_MS }) {
  const frame = Buffer.alloc(Math.max(2, Math.round((rate * frameMs) / 1000) * 2))
  let feeder = null
  let timer = null
  let told = false

  const stop = () => {
    clearInterval(feeder)
    clearTimeout(timer)
    feeder = null
    timer = null
  }

  return {
    mute() {
      if (told || timer) return
      if (sendSilence) {
        sendSilence(frame)
        feeder = setInterval(() => sendSilence(frame), frameMs)
      }
      timer = setTimeout(() => {
        stop()
        told = true
        mute()
      }, tailMs)
    },
    unmute() {
      stop()
      if (!told) return
      told = false
      unmute()
    },
    stop,
  }
}
