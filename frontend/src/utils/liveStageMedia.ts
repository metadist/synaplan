import type { Message } from '@/stores/history'

export interface LiveStageMediaItem {
  id: string
  type: 'image' | 'video'
  url: string
  alt?: string
  poster?: string
}

/**
 * The pictures and videos a live conversation shows on the phone: those of
 * the latest question that has any ready. Older ones stay until a newer
 * question's media is ready, then they give way. Messages that were in the
 * chat before the conversation started are left out.
 */
export function liveStageMedia(
  messages: readonly Message[],
  before: ReadonlySet<string>
): LiveStageMediaItem[] {
  let latest: LiveStageMediaItem[] = []
  let turn: LiveStageMediaItem[] = []
  const close = () => {
    if (turn.length > 0) latest = turn
    turn = []
  }
  for (const message of messages) {
    if (message.role === 'user') {
      close()
      continue
    }
    if (before.has(message.id)) continue
    message.parts.forEach((part, index) => {
      if ((part.type !== 'image' && part.type !== 'video') || !part.url) return
      turn.push({
        id: part.partId ?? `${message.id}:${index}`,
        type: part.type,
        url: part.url,
        ...(part.alt ? { alt: part.alt } : {}),
        ...(part.poster ? { poster: part.poster } : {}),
      })
    })
  }
  close()
  return latest
}
