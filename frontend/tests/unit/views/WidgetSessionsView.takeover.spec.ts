import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import type { WidgetEvent } from '@/services/realtime/widgetOperatorRealtime'
import type { SessionMessage, WidgetSession } from '@/services/api/widgetSessionsApi'

/** The view's handler for the open session's realtime channel. */
const realtime = vi.hoisted(() => ({
  emit: vi.fn<(event: WidgetEvent) => void>(),
}))
vi.mock('@/services/realtime/widgetOperatorRealtime', async () => {
  const { NOOP_TYPING_HANDLE } = await import('@/services/realtime/widgetTypingChannel')
  return {
    subscribeToWidgetSessionAsOperator: (
      _widgetId: string,
      _sessionId: string,
      onEvent: (event: WidgetEvent) => void
    ) => {
      realtime.emit.mockImplementation(onEvent)
      return { unsubscribe: () => undefined }
    },
    openOperatorTypingChannel: () => NOOP_TYPING_HANDLE,
  }
})

const sessionsApi = vi.hoisted(() => ({
  listWidgetSessions: vi.fn(),
  getWidgetSession: vi.fn(),
  takeOverSession: vi.fn(),
  handBackSession: vi.fn(),
}))
vi.mock('@/services/api/widgetSessionsApi', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/widgetSessionsApi')>()),
  ...sessionsApi,
}))
vi.mock('@/services/api/widgetsApi', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/widgetsApi')>()),
  getWidget: vi.fn(async () => ({ widgetId: 'wdg_1', name: 'Shop', config: {} })),
}))

vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRoute: () => ({ params: { widgetId: 'wdg_1' }, query: {} }),
  useRouter: () => ({ push: vi.fn() }),
}))

const dialog = vi.hoisted(() => ({ confirm: vi.fn(async () => true) }))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => dialog }))
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() }),
}))

import WidgetSessionsView from '@/views/WidgetSessionsView.vue'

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
    lastMessage: 1,
    lastMessagePreview: 'Hello',
    lastHumanActivity: null,
    created: 1,
    expires: 9_999_999_999,
    isExpired: false,
    isFavorite: false,
    country: null,
    title: null,
    customFieldValues: null,
  }
}

const visitorMessage: SessionMessage = {
  id: 100,
  direction: 'IN',
  text: 'Hello',
  timestamp: 1,
  sender: 'user',
}

const switchEvent = (type: 'takeover' | 'handback', messageId: number): WidgetEvent => ({
  type,
  mode: type === 'takeover' ? 'human' : 'ai',
  message: type === 'takeover' ? TAKEOVER_TEXT : HANDBACK_TEXT,
  messageId,
  timestamp: 2,
})

async function openSession(): Promise<VueWrapper> {
  const wrapper = mount(WidgetSessionsView, {
    global: {
      stubs: {
        teleport: true,
        MainLayout: { template: '<div><slot /></div>' },
        MessageText: { props: ['content'], template: '<div>{{ content }}</div>' },
        WidgetExportDialog: true,
        WidgetSummaryPanel: true,
        AdvancedWidgetConfig: true,
        ConnectionStatusBadge: true,
        QuoteSelectionButton: true,
        QuoteChip: true,
        Icon: true,
      },
    },
  })
  await flushPromises()
  await wrapper.get('[data-testid="item-widget-session"]').trigger('click')
  await flushPromises()
  return wrapper
}

function counts(wrapper: VueWrapper) {
  const stat = (name: string) =>
    wrapper.get(`[data-testid="widget-sessions-stat-${name}"]`).attributes('data-count')
  return {
    total: stat('total'),
    ai: stat('ai'),
    human: stat('human'),
    notices: wrapper.findAll('[data-testid="widget-session-message"][data-sender="system"]').length,
  }
}

describe('WidgetSessionsView takeover and handback', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    sessionsApi.listWidgetSessions.mockResolvedValue({
      success: true,
      sessions: [session('ai')],
      pagination: { total: 1, limit: 30, offset: 0, hasMore: false },
      stats: { ai: 1, human: 0, waiting: 0, internal: 0 },
    })
    sessionsApi.getWidgetSession.mockResolvedValue({
      success: true,
      session: session('ai'),
      messages: [visitorMessage],
    })
  })

  it('counts each switch once when the realtime event lands before the answer', async () => {
    sessionsApi.takeOverSession.mockImplementation(async () => {
      realtime.emit(switchEvent('takeover', 101))
      return { success: true, session: session('human') }
    })
    sessionsApi.handBackSession.mockImplementation(async () => {
      realtime.emit(switchEvent('handback', 102))
      return { success: true, session: session('ai') }
    })
    const wrapper = await openSession()

    await wrapper.get('[data-testid="btn-widget-session-takeover"]').trigger('click')
    await flushPromises()
    expect(counts(wrapper)).toEqual({ total: '1', ai: '0', human: '1', notices: 1 })

    await wrapper.get('[data-testid="btn-widget-session-handback"]').trigger('click')
    await flushPromises()
    expect(counts(wrapper)).toEqual({ total: '1', ai: '1', human: '0', notices: 2 })
  })

  it('replaces the placeholder when the answer lands before the realtime event', async () => {
    sessionsApi.takeOverSession.mockResolvedValue({ success: true, session: session('human') })
    const wrapper = await openSession()

    await wrapper.get('[data-testid="btn-widget-session-takeover"]').trigger('click')
    await flushPromises()
    expect(counts(wrapper)).toEqual({ total: '1', ai: '0', human: '1', notices: 1 })

    realtime.emit(switchEvent('takeover', 101))
    await flushPromises()
    expect(counts(wrapper)).toEqual({ total: '1', ai: '0', human: '1', notices: 1 })
    expect(wrapper.text()).toContain(TAKEOVER_TEXT)
  })

  it('counts a mode the server changed after the list loaded', async () => {
    sessionsApi.getWidgetSession.mockResolvedValue({
      success: true,
      session: session('human'),
      messages: [visitorMessage],
    })

    const wrapper = await openSession()

    expect(counts(wrapper)).toEqual({ total: '1', ai: '0', human: '1', notices: 0 })
    expect(wrapper.find('[data-testid="btn-widget-session-handback"]').exists()).toBe(true)
  })
})
