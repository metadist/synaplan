import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import type { WidgetSession } from '@/services/api/widgetSessionsApi'
import en from '@/i18n/locales/en/widgets.json'

const sessionsApi = vi.hoisted(() => ({ listWidgetSessions: vi.fn(), deleteSessions: vi.fn() }))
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
const ui = vi.hoisted(() => ({ confirm: vi.fn(), success: vi.fn(), error: vi.fn() }))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm: ui.confirm }) }))
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ ...ui, warning: vi.fn(), info: vi.fn() }),
}))

import WidgetSessionsView from '@/views/WidgetSessionsView.vue'

const session = (id: number): WidgetSession => ({
  id,
  sessionId: `sess_${id}`,
  chatId: id * 10,
  messageCount: 1,
  fileCount: 0,
  mode: 'ai',
  humanOperatorId: null,
  lastMessage: 1,
  lastMessagePreview: `Hello ${id}`,
  lastHumanActivity: null,
  created: 1,
  expires: 9_999_999_999,
  isExpired: false,
  isFavorite: false,
  country: null,
  title: null,
  customFieldValues: null,
})

const listOf = (...sessions: WidgetSession[]) => ({
  success: true,
  sessions,
  pagination: { total: sessions.length, limit: 30, offset: 0, hasMore: false },
  stats: { ai: sessions.length, human: 0, waiting: 0, internal: 0 },
})

const rows = (wrapper: VueWrapper) =>
  wrapper.findAll('[data-testid="item-widget-session"]').map((row) => row.text())

async function deleteFirst(): Promise<VueWrapper> {
  const wrapper = mount(WidgetSessionsView, {
    global: {
      stubs: {
        teleport: true,
        MainLayout: { template: '<div><slot /></div>' },
        MessageText: true,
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
  const select = `[title="${en.widgetSessions.clickToSelect}"]`
  await wrapper.get(`[data-testid="item-widget-session"] ${select}`).trigger('click')
  await wrapper.get('button[title="Delete"]').trigger('click')
  await flushPromises()
  return wrapper
}

describe('WidgetSessionsView deletion of visitor chats', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    ui.confirm.mockResolvedValue(true)
    sessionsApi.listWidgetSessions.mockResolvedValue(listOf(session(1), session(2)))
  })

  it('deletes only the selected chat after the question', async () => {
    sessionsApi.deleteSessions.mockImplementation(async () => {
      sessionsApi.listWidgetSessions.mockResolvedValue(listOf(session(2)))
      return { success: true, deleted: 1 }
    })

    const wrapper = await deleteFirst()

    expect(sessionsApi.deleteSessions).toHaveBeenCalledWith('wdg_1', ['sess_1'])
    expect(rows(wrapper)).toHaveLength(1)
    expect(rows(wrapper)[0]).toContain('Hello 2')
    expect(ui.success).toHaveBeenCalledOnce()
  })

  it('deletes nothing when the question is cancelled', async () => {
    ui.confirm.mockResolvedValue(false)

    const wrapper = await deleteFirst()

    expect(sessionsApi.deleteSessions).not.toHaveBeenCalled()
    expect(rows(wrapper)).toHaveLength(2)
  })

  it('says in the language of the app that it failed and keeps the chats', async () => {
    sessionsApi.deleteSessions.mockRejectedValue(new Error('HTTP 500: Internal Server Error'))

    const wrapper = await deleteFirst()

    expect(ui.error).toHaveBeenCalledWith(en.widgetSessions.deleteFailed)
    expect(ui.success).not.toHaveBeenCalled()
    expect(rows(wrapper)).toHaveLength(2)
  })
})
