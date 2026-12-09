import { watch } from 'vue'
import { authenticatedMediaSrc, ensureMediaCredential } from '@/services/api/mediaAuth'
import type { Message } from '@/stores/history'
import { noteLiveAnswer } from './answers'

type MediaPart = Message['parts'][number]

function madeMedia(message: Message | undefined): MediaPart | undefined {
  return message?.parts.find(
    (part) =>
      (part.type === 'image' || part.type === 'video' || part.type === 'audio') && Boolean(part.url)
  )
}

/** Resolves once the picture's bytes are here, so the visible copy paints at once. */
async function preloadImage(url: string): Promise<void> {
  await ensureMediaCredential().catch(() => undefined)
  await new Promise<void>((resolve) => {
    const image = new Image()
    image.onload = () => resolve()
    image.onerror = () => resolve()
    image.src = authenticatedMediaSrc(url)
  })
}

/**
 * Calls `report` once, when what a running render made is on the screen: a
 * picture after it has loaded, a video or audio as soon as its player is
 * there. The voice waits for this before it says the result is ready.
 * Returns a function that stops waiting.
 */
export function watchArtifactShown(
  find: () => Message | undefined,
  report: () => void
): () => void {
  let stopped = false
  let seen = false
  const stop = watch(
    () => madeMedia(find()),
    async (part) => {
      if (!part?.url || seen || stopped) return
      seen = true
      if (part.type === 'image') await preloadImage(part.url)
      if (!stopped) report()
    },
    { immediate: true }
  )
  return () => {
    stopped = true
    stop()
  }
}

/**
 * Follows every running render of one call and reports each result to the
 * call's session once it is on the screen. `stop` ends all of them when the call ends.
 * `rowId` is the chat row of what was made: the call screen shows it like an
 * answer, so a document or an audio file is there to open while the call runs.
 */
export function createArtifactShownTracker(
  history: { readonly messages: readonly Message[] },
  session: () => { sendArtifactShown: (messageId: number) => void } | null
): {
  track: (artifact: { state: string; messageId?: number }, rowId?: string | null) => void
  stop: () => void
} {
  const stops: Array<() => void> = []
  return {
    track(artifact, rowId) {
      if (rowId) noteLiveAnswer(rowId)
      const messageId = artifact.messageId
      if (artifact.state !== 'running' || messageId === undefined) return
      stops.push(
        watchArtifactShown(
          () => history.messages.find((item) => item.backendMessageId === messageId),
          () => session()?.sendArtifactShown(messageId)
        )
      )
    },
    stop() {
      stops.splice(0).forEach((stop) => stop())
    },
  }
}
