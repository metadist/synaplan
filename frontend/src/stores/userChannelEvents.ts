import type { RealtimeEnvelope } from '@/services/realtime/types'
import { useChatsStore } from '@/stores/chats'
import { useProjectBoardStore } from '@/stores/projectBoard'
import { useProjectStatusStore } from '@/stores/projectStatus'

/**
 * What the per-user channel carries besides media job updates: each event
 * goes to the store that shows it.
 */
export function noteUserChannelEvent(envelope: RealtimeEnvelope): void {
  if ('chat.activity' === envelope.type) {
    // An inbound-channel message (WhatsApp, email) landed — re-sort
    // that chat to the top of the list without a manual reload (#1372).
    const data = envelope.data as { chat_id?: number; preview?: string | null }
    if ('number' === typeof data.chat_id) {
      void useChatsStore().noteExternalActivity(data.chat_id, {
        firstMessagePreview: data.preview ?? undefined,
      })
    }
  } else if ('project.item' === envelope.type) {
    // The board changed after an answer, whose line reads what was written,
    // or because a file of the project was read: then there is no answer.
    const data = envelope.data as { projectId?: string; messageId?: number | null }
    if ('string' !== typeof data.projectId) return
    if ('number' === typeof data.messageId || null === data.messageId) {
      useProjectBoardStore().changed(data.projectId, data.messageId)
    }
  } else if ('project.status' === envelope.type) {
    // The status of a board was written anew: its Overview reads it.
    const data = envelope.data as { projectId?: string }
    if ('string' === typeof data.projectId) useProjectStatusStore().wrote(data.projectId)
  }
}
