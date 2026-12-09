import { describe, it, expect } from 'vitest'
import { ref } from 'vue'
import { useWidgetSessionModes, type SessionModeStats } from '@/composables/useWidgetSessionModes'
import type { SessionMessage, WidgetSession } from '@/services/api/widgetSessionsApi'

const TAKEOVER_TEXT = 'You are now connected with a person from our team.'
const HANDBACK_TEXT = 'You are now chatting with our AI assistant.'

function session(mode: WidgetSession['mode']): WidgetSession {
  return {
    id: 7,
    sessionId: 'sess_7',
    chatId: 70,
    messageCount: 1,
    fileCount: 0,
    mode,
    humanOperatorId: null,
    lastMessage: 0,
    lastMessagePreview: null,
    lastHumanActivity: null,
    created: 0,
    expires: 0,
    isExpired: false,
    isFavorite: false,
    country: null,
    title: null,
    customFieldValues: null,
  }
}

/** One open AI session, as the operator view holds it: a list row and the selected copy. */
function setup() {
  const listed = session('ai')
  const state = {
    selectedSession: ref<WidgetSession | null>({ ...listed }),
    sessions: ref<WidgetSession[]>([listed]),
    stats: ref<SessionModeStats>({ ai: 1, human: 0, waiting: 0, internal: 0 }),
    messages: ref<SessionMessage[]>([
      { id: 100, direction: 'IN', text: 'Hello', timestamp: 1, sender: 'user' },
    ]),
  }
  return { state, modes: useWidgetSessionModes(state) }
}

function systemMessages(messages: SessionMessage[]): SessionMessage[] {
  return messages.filter((m) => m.sender === 'system')
}

describe('useWidgetSessionModes', () => {
  it('counts a takeover once when the realtime event lands before the answer', () => {
    const { state, modes } = setup()
    const open = state.selectedSession.value!

    modes.setMode(open, 'human')
    modes.showServerNotice({ id: 101, text: TAKEOVER_TEXT, timestamp: 2 })
    const placeholderAdded = modes.applyOwnSwitch(open, 'human', TAKEOVER_TEXT)

    expect(placeholderAdded).toBe(false)
    expect(systemMessages(state.messages.value).map((m) => m.id)).toEqual([101])
    expect(state.stats.value).toEqual({ ai: 0, human: 1, waiting: 0, internal: 0 })
    expect(state.sessions.value[0].mode).toBe('human')
  })

  it('replaces the placeholder when the answer lands before the realtime event', () => {
    const { state, modes } = setup()
    const open = state.selectedSession.value!

    const placeholderAdded = modes.applyOwnSwitch(open, 'human', TAKEOVER_TEXT)
    expect(placeholderAdded).toBe(true)
    expect(systemMessages(state.messages.value)).toHaveLength(1)
    expect(systemMessages(state.messages.value)[0].id).toBeLessThan(0)

    modes.setMode(open, 'human')
    modes.showServerNotice({ id: 101, text: TAKEOVER_TEXT, timestamp: 2 })

    expect(systemMessages(state.messages.value).map((m) => m.id)).toEqual([101])
    expect(state.stats.value).toEqual({ ai: 0, human: 1, waiting: 0, internal: 0 })
  })

  it('shows a replayed realtime event once', () => {
    const { state, modes } = setup()
    const open = state.selectedSession.value!

    for (let i = 0; i < 2; i++) {
      modes.setMode(open, 'human')
      modes.showServerNotice({ id: 101, text: TAKEOVER_TEXT, timestamp: 2 })
    }

    expect(systemMessages(state.messages.value)).toHaveLength(1)
    expect(state.stats.value.human).toBe(1)
  })

  it('keeps one notice per switch through takeover and handback, event first', () => {
    const { state, modes } = setup()
    const open = state.selectedSession.value!

    modes.setMode(open, 'human')
    modes.showServerNotice({ id: 101, text: TAKEOVER_TEXT })
    modes.applyOwnSwitch(open, 'human', TAKEOVER_TEXT)
    modes.setMode(open, 'ai')
    modes.showServerNotice({ id: 102, text: HANDBACK_TEXT })
    modes.applyOwnSwitch(open, 'ai', 'You are now chatting with our AI.')

    expect(systemMessages(state.messages.value).map((m) => m.text)).toEqual([
      TAKEOVER_TEXT,
      HANDBACK_TEXT,
    ])
    expect(state.stats.value).toEqual({ ai: 1, human: 0, waiting: 0, internal: 0 })
  })

  it('counts the switch of a session the operator left during the request', () => {
    const { state, modes } = setup()
    const open = state.selectedSession.value!
    state.selectedSession.value = null

    const placeholderAdded = modes.applyOwnSwitch(open, 'human', TAKEOVER_TEXT)

    expect(placeholderAdded).toBe(false)
    expect(systemMessages(state.messages.value)).toHaveLength(0)
    expect(state.sessions.value[0].mode).toBe('human')
    expect(state.stats.value).toEqual({ ai: 0, human: 1, waiting: 0, internal: 0 })
  })

  it('moves a waiting session back to human once', () => {
    const { state, modes } = setup()
    const open = state.selectedSession.value!
    modes.setMode(open, 'waiting')

    expect(modes.setMode(open, 'human')).toBe(true)
    expect(modes.setMode(open, 'human')).toBe(false)
    expect(state.stats.value).toEqual({ ai: 0, human: 1, waiting: 0, internal: 0 })
  })
})
