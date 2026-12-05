import type { Message } from '@/stores/history'

export interface LiveStageMediaItem {
  id: string
  type: 'image' | 'video'
  /** Empty while the picture or video is still being made. */
  url: string
  /** The render is running: the stage shows a placeholder in its place. */
  pending?: true
  alt?: string
  poster?: string
}

type StageType = LiveStageMediaItem['type']

function isStageType(type: string | undefined): type is StageType {
  return type === 'image' || type === 'video'
}

/** A render that is still running and has not been lost by the server. */
function pendingType(message: Message): StageType | null {
  const job = message.mediaJob
  if (!job || job.state !== 'running' || job.lost === true) return null
  return isStageType(job.type) ? job.type : null
}

/**
 * The pictures and videos a live conversation shows on the phone: those of
 * the latest question that has any ready or in the making. A render that is
 * still running shows as a placeholder, which the result replaces. Older
 * media stays while the user asks the next question and gives way once
 * that question is answered: to the new media, or to the chat when the
 * answer is spoken only. Messages that were in the chat before the
 * conversation started are left out.
 */
export function liveStageMedia(
  messages: readonly Message[],
  before: ReadonlySet<string>
): LiveStageMediaItem[] {
  let latest: LiveStageMediaItem[] = []
  let turn: LiveStageMediaItem[] = []
  let answered = false
  const close = () => {
    if (turn.length > 0) latest = turn
    else if (answered) latest = []
    turn = []
    answered = false
  }
  for (const message of messages) {
    if (message.role === 'user') {
      close()
      continue
    }
    if (before.has(message.id)) continue
    answered = true
    const ready = turn.length
    message.parts.forEach((part, index) => {
      if (!isStageType(part.type) || !part.url) return
      turn.push({
        id: part.partId ?? `${message.id}:${index}`,
        type: part.type,
        url: part.url,
        ...(part.alt ? { alt: part.alt } : {}),
        ...(part.poster ? { poster: part.poster } : {}),
      })
    })
    const pending = turn.length === ready ? pendingType(message) : null
    if (pending) turn.push({ id: `${message.id}:pending`, type: pending, url: '', pending: true })
  }
  close()
  return latest
}
