import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import type { WidgetSession } from '@/services/api/widgetSessionsApi'

vi.mock('@/services/realtime/widgetOperatorRealtime', async () => {
  const { NOOP_TYPING_HANDLE } = await import('@/services/realtime/widgetTypingChannel')
  return {
    subscribeToWidgetSessionAsOperator: () => ({ unsubscribe: () => undefined }),
    openOperatorTypingChannel: () => NOOP_TYPING_HANDLE,
  }
})

const sessionsApi = vi.hoisted(() => ({
  listWidgetSessions: vi.fn(),
  getWidgetSession: vi.fn(),
  uploadOperatorFile: vi.fn(),
  sendHumanMessage: vi.fn(),
}))
vi.mock('@/services/api/widgetSessionsApi', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/widgetSessionsApi')>()),
  ...sessionsApi,
}))

const widgetsApi = vi.hoisted(() => ({
  getWidget: vi.fn(),
  uploadWidgetFile: vi.fn(),
  sendWidgetMessage: vi.fn(),
}))
vi.mock('@/services/api/widgetsApi', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/widgetsApi')>()),
  ...widgetsApi,
}))

vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRoute: () => ({ params: { widgetId: 'wdg_1' }, query: {} }),
  useRouter: () => ({ push: vi.fn() }),
}))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm: vi.fn() }) }))
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() }),
}))

import WidgetSessionsView from '@/views/WidgetSessionsView.vue'

const INTERNAL_HEADERS = { 'X-Widget-Internal-Mode': 'true' }
const file = new File(['Plan Pro'], 'prices.txt', { type: 'text/plain' })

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

async function openSession(
  mode: WidgetSession['mode'],
  allowFileUpload: boolean
): Promise<VueWrapper> {
  widgetsApi.getWidget.mockResolvedValue({
    widgetId: 'wdg_1',
    name: 'Shop',
    config: { allowFileUpload },
  })
  sessionsApi.listWidgetSessions.mockResolvedValue({
    success: true,
    sessions: [session(mode)],
    pagination: { total: 1, limit: 30, offset: 0, hasMore: false },
    stats: { ai: 0, human: 0, waiting: 0, internal: 0 },
  })
  sessionsApi.getWidgetSession.mockResolvedValue({
    success: true,
    session: session(mode),
    messages: [],
  })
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

async function sendFile(wrapper: VueWrapper) {
  const input = wrapper.get('input[type="file"]')
  Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
  await input.trigger('change')
  await wrapper.get('form').trigger('submit')
  await flushPromises()
}

const attachButton = (wrapper: VueWrapper) =>
  wrapper.find('form button[type="button"][title="Attach file"]')

describe('WidgetSessionsView attachments', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    widgetsApi.uploadWidgetFile.mockResolvedValue({ success: true, file: { id: 41 } })
    widgetsApi.sendWidgetMessage.mockResolvedValue({ messageId: 9, text: 'Twenty euros' })
    sessionsApi.uploadOperatorFile.mockResolvedValue({ success: true, fileId: 42 })
    sessionsApi.sendHumanMessage.mockResolvedValue({ success: true, messageId: 10 })
  })

  it('sends a file in an internal chat the way the internal chat itself does', async () => {
    const wrapper = await openSession('internal', true)
    await sendFile(wrapper)

    expect(sessionsApi.uploadOperatorFile).not.toHaveBeenCalled()
    expect(widgetsApi.uploadWidgetFile).toHaveBeenCalledWith('wdg_1', 'sess_7', file, {
      headers: INTERNAL_HEADERS,
    })
    expect(widgetsApi.sendWidgetMessage).toHaveBeenCalledWith(
      'wdg_1',
      '',
      'sess_7',
      expect.objectContaining({ fileIds: [41], headers: INTERNAL_HEADERS })
    )
    expect(wrapper.text()).toContain('prices.txt')
    expect(wrapper.text()).toContain('Twenty euros')
  })

  it('sends a file in a human reply through the operator route', async () => {
    const wrapper = await openSession('human', false)
    expect(attachButton(wrapper).exists()).toBe(true)
    await sendFile(wrapper)

    expect(widgetsApi.uploadWidgetFile).not.toHaveBeenCalled()
    expect(sessionsApi.uploadOperatorFile).toHaveBeenCalledWith('wdg_1', 'sess_7', file)
    expect(sessionsApi.sendHumanMessage).toHaveBeenCalledWith(
      'wdg_1',
      'sess_7',
      expect.any(String),
      [42]
    )
    expect(wrapper.text()).toContain('prices.txt')
  })

  it('offers no attachment in an internal chat of a widget that takes no files', async () => {
    expect(attachButton(await openSession('internal', false)).exists()).toBe(false)
    expect(attachButton(await openSession('internal', true)).exists()).toBe(true)
  })
})
