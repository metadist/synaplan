/** A remote level at or below this is silence. */
const AUDIBLE_LEVEL = 0.02

/** Silence this long ends the turn. A pause inside a sentence is shorter. */
export const QUIET_MS = 800

/**
 * A direct call has one audio track for the whole call and no "voice
 * finished" event, so the level on that track says when the voice speaks
 * and when it has stopped.
 */
export function followVoice(
  handlers: {
    onOutLevel: (level: number) => void
    onAudioOut: () => void
    onPlaybackIdle: () => void
  },
  quietMs: number = QUIET_MS
): (level: number, now: number) => void {
  let sounding = false
  let lastHeard = 0
  return (level, now) => {
    handlers.onOutLevel(level)
    if (level > AUDIBLE_LEVEL) {
      sounding = true
      lastHeard = now
      handlers.onAudioOut()
      return
    }
    if (sounding && now - lastHeard > quietMs) {
      sounding = false
      handlers.onPlaybackIdle()
    }
  }
}
