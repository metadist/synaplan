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
 * Watches a render that was still running when its question was answered,
 * and has the voice say so once it is done. Synaplan decides when that is:
 * the client cannot make the voice say anything.
 */
export function createArtifactWatch({
  check,
  announce,
  isOver,
  pollMs = ARTIFACT_POLL_MS,
  limitMs = ARTIFACT_WATCH_MS,
  now = Date.now,
}) {
  const watched = new Set()

  return (artifact) => {
    const id = artifact?.messageId
    if (artifact?.state !== 'running' || !Number.isInteger(id) || id <= 0) return
    if (watched.has(id) || watched.size >= MAX_WATCHED_ARTIFACTS) return
    watched.add(id)
    const startedAt = now()

    const tick = async () => {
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
        setTimeout(tick, pollMs).unref?.()
        return
      }
      watched.delete(id)
      if (isOver()) return
      const sentence = readySentence(String(found?.type ?? artifact.type ?? ''), String(found?.state ?? ''))
      if (sentence !== '') announce(sentence)
    }
    setTimeout(tick, pollMs).unref?.()
  }
}
