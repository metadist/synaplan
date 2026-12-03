import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

const { sendWidgetMessage } = vi.hoisted(() => ({ sendWidgetMessage: vi.fn() }))
vi.mock('@/services/api/widgetsApi', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/widgetsApi')>()),
  sendWidgetMessage,
}))

vi.mock('@heroicons/vue/24/outline', () => ({
  ChatBubbleLeftRightIcon: { template: '<svg />' },
  XMarkIcon: { template: '<svg />' },
  SunIcon: { template: '<svg />' },
  MoonIcon: { template: '<svg />' },
  ArrowUpIcon: { template: '<svg />' },
  ArrowDownTrayIcon: { template: '<svg />' },
  PaperClipIcon: { template: '<svg />' },
  ArrowsPointingOutIcon: { template: '<svg />' },
  ArrowsPointingInIcon: { template: '<svg />' },
  SparklesIcon: { template: '<svg />' },
  ArrowPathIcon: { template: '<svg />' },
  XCircleIcon: { template: '<svg />' },
  HandRaisedIcon: { template: '<svg />' },
  UserIcon: { template: '<svg />' },
  CpuChipIcon: { template: '<svg />' },
  DocumentIcon: { template: '<svg />' },
  PhotoIcon: { template: '<svg />' },
  DocumentTextIcon: { template: '<svg />' },
  MusicalNoteIcon: { template: '<svg />' },
  FilmIcon: { template: '<svg />' },
  TableCellsIcon: { template: '<svg />' },
  CodeBracketIcon: { template: '<svg />' },
  ArchiveBoxIcon: { template: '<svg />' },
  MagnifyingGlassIcon: { template: '<svg />' },
  ExclamationTriangleIcon: { template: '<svg />' },
  ArrowUpTrayIcon: { template: '<svg />' },
  BellAlertIcon: { template: '<svg />' },
}))

import ChatWidget from '@/components/widgets/ChatWidget.vue'

const ANSWER = 'The hotel pool is open until eight.'
const DONE = '[data-testid="message-done"]'

const TransitionStub = { template: '<div><slot /></div>', inheritAttrs: false }

function mountVisitor() {
  return mount(ChatWidget, {
    props: {
      widgetId: 'wdg_visitor',
      apiUrl: 'http://localhost:8000',
      testMode: false,
      openImmediately: true,
    },
    global: {
      stubs: {
        Teleport: { template: '<div><slot /></div>' },
        Transition: TransitionStub,
      },
    },
  })
}

describe('ChatWidget done marker', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    localStorage.clear()
    vi.stubGlobal(
      'fetch',
      vi.fn(async (url: string) => {
        if (String(url).includes('/history')) {
          return new Response(JSON.stringify({ success: true, messages: [] }), {
            status: 200,
            headers: { 'Content-Type': 'application/json' },
          })
        }
        return new Response('{}', { status: 404 })
      })
    )
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('marks the answer done when the stream ends, not on its first chunk', async () => {
    let endStream: () => void = () => {}
    const streamEnded = new Promise<void>((resolve) => {
      endStream = resolve
    })
    sendWidgetMessage.mockImplementation(async (_id, _text, _session, options) => {
      await options.onChunk?.(ANSWER.slice(0, 9))
      await streamEnded
      await options.onChunk?.(ANSWER.slice(9))
      return { chatId: 9, text: ANSWER }
    })

    const wrapper = mountVisitor()
    await flushPromises()
    await wrapper.get('[data-testid="input-message"]').setValue('What time does the pool close?')
    await wrapper.get('[data-testid="btn-send"]').trigger('click')
    await flushPromises()

    expect(sendWidgetMessage).toHaveBeenCalledTimes(1)
    expect(wrapper.findAll(DONE)).toHaveLength(0)

    endStream()
    await flushPromises()

    const answer = wrapper.findAll('[data-testid="message-ai-text"]').at(-1)
    expect(answer?.text()).toBe(ANSWER)
    expect(wrapper.findAll(DONE).length).toBeGreaterThan(0)
  })
})
