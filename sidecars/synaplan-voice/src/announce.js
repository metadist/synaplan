/** How often a running render is asked about, and for how long at most. */
export const ARTIFACT_POLL_MS = 3000
export const ARTIFACT_WATCH_MS = 15 * 60_000

/** A call watches a few renders at once, never an unbounded number. */
export const MAX_WATCHED_ARTIFACTS = 4

const NOUNS = { image: 'image', video: 'video', audio: 'audio' }

/**
 * What the voice is told once a render has finished. English, like every
 * sentence Synaplan hands to the voice model; the model says it in the
 * language being spoken. An unknown state says nothing.
 */
export function readySentence(type, state) {
  const noun = NOUNS[type]
  if (state === 'completed') {
    return noun
      ? `The ${noun} you asked for is ready now. It is on the screen.`
      : 'What you asked for is ready now. It is on the screen.'
  }
  if (state === 'failed') {
    return noun ? `The ${noun} could not be created.` : 'That could not be created.'
  }
  return ''
}

/**
 * How long a finished render waits for the client to say that it shows it.
 * A client that never says so, such as an older app, is not kept waiting.
 */
export const ARTIFACT_SHOWN_WAIT_MS = 4000

/**
 * Watches a render that was still running when its question was answered,
 * and has the voice say so once it is done. Synaplan decides when that is:
 * the client cannot make the voice say anything. The client only reports
 * that the result is on its screen (`shown`), so the voice does not speak
 * of a picture that is still loading.
 */
export function createArtifactWatch({
  check,
  announce,
  isOver,
  pollMs = ARTIFACT_POLL_MS,
  limitMs = ARTIFACT_WATCH_MS,
  shownWaitMs = ARTIFACT_SHOWN_WAIT_MS,
  now = Date.now,
}) {
  const watched = new Map()

  const watch = (artifact) => {
    const id = artifact?.messageId
    if (artifact?.state !== 'running' || !Number.isInteger(id) || id <= 0) return
    if (watched.has(id) || watched.size >= MAX_WATCHED_ARTIFACTS) return
    const entry = { shown: false, timer: null, release: null, tick: null }
    watched.set(id, entry)
    const startedAt = now()

    const later = (fn, ms) => {
      entry.timer = setTimeout(() => {
        entry.timer = null
        fn()
      }, ms)
      entry.timer.unref?.()
    }

    const say = (sentence) => {
      entry.release = null
      watched.delete(id)
      if (!isOver() && sentence !== '') announce(sentence)
    }

    entry.tick = async () => {
      if (isOver() || now() - startedAt > limitMs) {
        watched.delete(id)
        return
      }
      let found = { state: 'running' }
      try {
        found = await check(id)
      } catch {
        found = { state: 'running' }
      }
      if (found?.state === 'running') {
        later(entry.tick, pollMs)
        return
      }
      const state = String(found?.state ?? '')
      const sentence = readySentence(String(found?.type ?? artifact.type ?? ''), state)
      if (state !== 'completed' || entry.shown) {
        say(sentence)
        return
      }
      entry.release = () => {
        if (entry.timer) clearTimeout(entry.timer)
        entry.timer = null
        say(sentence)
      }
      later(entry.release, shownWaitMs)
    }
    later(entry.tick, pollMs)
  }

  /** The client shows the result of this row now. */
  watch.shown = (id) => {
    const entry = watched.get(id)
    if (!entry || entry.shown) return
    entry.shown = true
    if (entry.release) {
      entry.release()
      return
    }
    // The client hears of a finished render before the next poll: ask now.
    if (entry.timer) {
      clearTimeout(entry.timer)
      entry.timer = null
      void entry.tick()
    }
  }

  return watch
}
