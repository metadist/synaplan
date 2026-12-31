import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { setApiBaseUrl } from '@/services/api/httpClient'
import type { SessionMessage, WidgetSession } from '@/services/api/widgetSessionsApi'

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
const notifyError = vi.hoisted(() => vi.fn())
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({
    success: vi.fn(),
    error: notifyError,
    warning: vi.fn(),
    info: vi.fn(),
  }),
}))

const app = vi.hoisted(() => ({ native: false }))
vi.mock('@/services/api/nativeRuntime', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/nativeRuntime')>()),
  isNativeApp: () => app.native,
}))
vi.mock('@/services/api/nativeAuth', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/nativeAuth')>()),
  getNativeAccessToken: () => 'app-token',
}))
const saveBlob = vi.hoisted(() => vi.fn<(blob: Blob, filename: string) => Promise<void>>())
vi.mock('@/services/api/nativeDownload', () => ({ saveOrDownloadBlob: saveBlob }))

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
  allowFileUpload: boolean,
  messages: SessionMessage[] = []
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
    messages,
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

describe('WidgetSessionsView attachment download', () => {
  const fetchMock = vi.fn<(url: string, init?: RequestInit) => Promise<Response>>()
  const message: SessionMessage = {
    id: 1,
    direction: 'IN',
    text: 'See attachment',
    timestamp: 1,
    sender: 'user',
    files: [
      { id: 41, filename: 'prices.txt', mimeType: 'text/plain', size: 8 },
      { id: 42, filename: 'of\u202Efer.pdf', mimeType: 'application/pdf', size: 2048 },
    ],
  }

  async function clickSecondFile() {
    const wrapper = await openSession('human', true, [message])
    await wrapper.findAll('[data-testid="btn-session-file-download"]')[1].trigger('click')
    await vi.waitFor(() =>
      expect(saveBlob.mock.calls.length + notifyError.mock.calls.length).toBe(1)
    )
  }

  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    setApiBaseUrl('https://api.example')
    fetchMock.mockImplementation(async () => new Response('%PDF'))
    vi.stubGlobal('fetch', fetchMock)
  })
  afterEach(() => {
    app.native = false
    vi.unstubAllGlobals()
  })

  it.each([
    { where: 'app', native: true, token: 'Bearer app-token', credentials: 'omit' },
    { where: 'web', native: false, token: null, credentials: 'include' },
  ])('saves the clicked file with the session of the $where', async (session) => {
    app.native = session.native
    await clickSecondFile()

    expect(fetchMock).toHaveBeenCalledTimes(1)
    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('https://api.example/api/v1/files/42/download')
    expect(new Headers(init?.headers).get('Authorization')).toBe(session.token)
    expect(init?.credentials).toBe(session.credentials)
    expect(saveBlob).toHaveBeenCalledWith(expect.any(Blob), 'offer.pdf')
    expect(notifyError).not.toHaveBeenCalled()
  })

  it('fetches a file once while it is on its way, and again after that', async () => {
    let answer: (response: Response) => void = () => undefined
    fetchMock.mockImplementation(() => new Promise((resolve) => (answer = resolve)))
    const wrapper = await openSession('human', true, [message])
    const [first, second] = wrapper.findAll('[data-testid="btn-session-file-download"]')
    // A visitor's mark that turns the reading direction is not shown either.
    expect(second.attributes('title')).toBe('offer.pdf')
    expect(first.text()).toMatch(/^Download file:\s*prices\.txt/)

    first.element.dispatchEvent(new MouseEvent('click'))
    first.element.dispatchEvent(new MouseEvent('click'))
    await flushPromises()
    expect(fetchMock).toHaveBeenCalledTimes(1)
    expect(first.attributes('aria-busy')).toBe('true')
    expect(first.attributes('aria-disabled')).toBe('true')
    expect(second.attributes('aria-disabled')).toBe('false')
    // A disabled button would drop the keyboard focus.
    expect(first.attributes()).not.toHaveProperty('disabled')

    answer(new Response('text'))
    await vi.waitFor(() => expect(first.attributes('aria-disabled')).toBe('false'))
    expect(saveBlob).toHaveBeenCalledTimes(1)
    await first.trigger('click')
    await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2))
  })

  it.each([
    { status: 500, says: 'Download failed. Please try again.' },
    { status: 404, says: 'This file is no longer available.' },
    { status: 410, says: 'This file is no longer available.' },
  ])('says what happened when the server answers $status', async ({ status, says }) => {
    fetchMock.mockImplementation(
      async () => new Response(JSON.stringify({ error: 'No file' }), { status })
    )
    await clickSecondFile()

    expect(saveBlob).not.toHaveBeenCalled()
    expect(notifyError).toHaveBeenCalledWith(says)
  })
})
