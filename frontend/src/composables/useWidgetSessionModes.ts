import type { Ref } from 'vue'
import type {
  SessionMessage,
  WidgetSession,
  WidgetSessionsResponse,
} from '@/services/api/widgetSessionsApi'

export type SessionMode = WidgetSession['mode']
export type SessionModeStats = WidgetSessionsResponse['stats']

/** System notice of a takeover or handback, as the realtime event carries it. */
export interface SystemNotice {
  /** Message id from the backend; an event without one gets a local id. */
  id?: number
  text: string
  timestamp?: number
}

export interface WidgetSessionModeState {
  selectedSession: Ref<WidgetSession | null>
  sessions: Ref<WidgetSession[]>
  stats: Ref<SessionModeStats>
  messages: Ref<SessionMessage[]>
}

const nowInSeconds = (): number => Math.floor(Date.now() / 1000)

/**
 * Mode switches of widget sessions in the operator view, counted once.
 *
 * A takeover or handback reaches the view twice: as the answer to the
 * operator's own request and as the realtime event the backend publishes
 * before it answers, so the event usually comes first. Both paths go through
 * here. A session that already shows the new mode is not counted again, and
 * its system notice is shown once, whichever of the two arrives first.
 */
export function useWidgetSessionModes(state: WidgetSessionModeState) {
  /**
   * Move a session to `next` and the header counters with it. Returns false
   * when the session already showed `next`, so nothing was counted.
   */
  function setMode(session: WidgetSession, next: SessionMode): boolean {
    const selected =
      state.selectedSession.value?.id === session.id ? state.selectedSession.value : null
    const listed = state.sessions.value.find((s) => s.id === session.id) ?? null
    const previous = (selected ?? listed ?? session).mode

    for (const copy of [session, selected, listed]) {
      if (copy) copy.mode = next
    }
    if (previous === next) return false

    const stats = state.stats.value
    stats[previous] = Math.max(0, stats[previous] - 1)
    stats[next]++
    return true
  }

  function dropPlaceholders(): void {
    state.messages.value = state.messages.value.filter((m) => !(m.sender === 'system' && m.id < 0))
  }

  /**
   * Show the notice of a realtime takeover or handback. It replaces the
   * placeholder of the operator's own action and appears once per message
   * id. Returns whether a message was added.
   */
  function showServerNotice(notice: SystemNotice): boolean {
    dropPlaceholders()
    const id = notice.id || -Date.now()
    if (state.messages.value.some((m) => m.id === id)) return false

    state.messages.value.push({
      id,
      direction: 'OUT',
      text: notice.text,
      timestamp: notice.timestamp ?? nowInSeconds(),
      sender: 'system',
    })
    return true
  }

  /**
   * Apply the operator's own takeover or handback once its request has
   * answered. If the realtime event came first, the session already shows
   * `next` and the real notice is on screen, so nothing changes. Otherwise
   * the session is counted and, while it is open, a placeholder notice
   * (negative id) stands in until the event replaces it. Returns whether the
   * placeholder was added.
   */
  function applyOwnSwitch(session: WidgetSession, next: SessionMode, noticeText: string): boolean {
    if (!setMode(session, next)) return false
    if (state.selectedSession.value?.id !== session.id) return false

    state.messages.value.push({
      id: -Date.now(),
      direction: 'OUT',
      text: noticeText,
      timestamp: nowInSeconds(),
      sender: 'system',
    })
    return true
  }

  return { setMode, showServerNotice, applyOwnSwitch }
}
