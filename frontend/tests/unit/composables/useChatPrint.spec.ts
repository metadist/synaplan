import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, reactive } from 'vue'
import { mount, type VueWrapper } from '@vue/test-utils'
import { createChatHistoryLoads } from '@/composables/useChatHistoryLoads'

const state = vi.hoisted(() => ({
  setPrintTheme: vi.fn(),
  error: vi.fn(),
  info: vi.fn(),
}))

const history = reactive({
  messages: [] as Array<{ id: number }>,
  isLoadingMessages: false,
  hasMoreMessages: false,
  loadMoreMessages: vi.fn(),
})
const chats = reactive({ activeChatId: null as number | null })

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/composables/useTheme', () => ({ setPrintTheme: state.setPrintTheme }))
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ error: state.error, info: state.info }),
}))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => history }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => chats }))

const { requestChatPrint, useChatPrint } = await import('@/composables/useChatPrint')

/** A chat of `total` messages that hands out pages of 50, oldest last. */
function pagedChat(total: number) {
  history.messages = Array.from({ length: Math.min(50, total) }, (_, i) => ({ id: i }))
  history.hasMoreMessages = total > 50
  history.loadMoreMessages.mockImplementation(async () => {
    const have = history.messages.length
    const next = Math.min(50, total - have)
    history.messages = [
      ...Array.from({ length: next }, (_, i) => ({ id: have + i })),
      ...history.messages,
    ]
    history.hasMoreMessages = history.messages.length < total
  })
}

let wrapper: VueWrapper | null = null
let print: ReturnType<typeof vi.fn>

function mountPrint(loads = createChatHistoryLoads()) {
  wrapper = mount(
    defineComponent({
      setup() {
        useChatPrint({ loads })
        return () => h('div')
      },
    })
  )
  return loads
}

function openChat(loads: ReturnType<typeof createChatHistoryLoads>, chatId: number) {
  chats.activeChatId = chatId
  loads.loadedChat.set(chatId)
}

beforeEach(() => {
  vi.useFakeTimers()
  print = vi.fn()
  window.print = print as unknown as typeof window.print
  history.messages = []
  history.isLoadingMessages = false
  history.hasMoreMessages = false
  history.loadMoreMessages.mockReset()
  chats.activeChatId = null
  state.setPrintTheme.mockReset()
  state.error.mockReset()
  state.info.mockReset()
})

afterEach(() => {
  wrapper?.unmount()
  wrapper = null
  vi.useRealTimers()
})

describe('useChatPrint', () => {
  it('loads every older page of the chat, then prints it on the light palette', async () => {
    const loads = mountPrint()
    openChat(loads, 4)
    pagedChat(130)

    requestChatPrint(4)
    await vi.advanceTimersByTimeAsync(1000)

    expect(history.loadMoreMessages).toHaveBeenCalledTimes(2)
    expect(history.messages).toHaveLength(130)
    expect(state.info).toHaveBeenCalledWith('chat.print.loading')
    expect(print).toHaveBeenCalledOnce()
    expect(state.setPrintTheme.mock.calls).toEqual([[true], [false]])
    expect(state.error).not.toHaveBeenCalled()
  })

  it('waits until the chat it opens has loaded before it prints', async () => {
    const loads = mountPrint()
    openChat(loads, 3)
    pagedChat(20)

    requestChatPrint(9)
    chats.activeChatId = 9
    await vi.advanceTimersByTimeAsync(500)
    expect(print).not.toHaveBeenCalled()

    loads.loadedChat.set(9)
    await vi.advanceTimersByTimeAsync(500)
    expect(print).toHaveBeenCalledOnce()
    expect(history.loadMoreMessages).not.toHaveBeenCalled()
  })

  it('prints nothing and says so when an older page does not load', async () => {
    const loads = mountPrint()
    openChat(loads, 4)
    pagedChat(130)
    history.loadMoreMessages.mockImplementation(async () => {})

    requestChatPrint(4)
    await vi.advanceTimersByTimeAsync(1000)

    expect(print).not.toHaveBeenCalled()
    expect(state.error).toHaveBeenCalledWith('chat.print.failed')
  })

  it('gives up when the chat never opens', async () => {
    mountPrint()
    requestChatPrint(5)
    await vi.advanceTimersByTimeAsync(16_000)

    expect(print).not.toHaveBeenCalled()
    expect(state.error).toHaveBeenCalledWith('chat.print.failed')
  })

  it('takes over the print shortcut while older messages are still unloaded', async () => {
    const loads = mountPrint()
    openChat(loads, 4)
    pagedChat(80)

    const event = new KeyboardEvent('keydown', { key: 'p', ctrlKey: true, cancelable: true })
    window.dispatchEvent(event)
    await vi.advanceTimersByTimeAsync(1000)

    expect(event.defaultPrevented).toBe(true)
    expect(history.messages).toHaveLength(80)
    expect(print).toHaveBeenCalledOnce()
  })

  it('leaves the print shortcut to the browser when the chat is loaded whole', async () => {
    const loads = mountPrint()
    openChat(loads, 4)
    pagedChat(30)

    const event = new KeyboardEvent('keydown', { key: 'p', metaKey: true, cancelable: true })
    window.dispatchEvent(event)
    await vi.advanceTimersByTimeAsync(1000)

    expect(event.defaultPrevented).toBe(false)
    expect(print).not.toHaveBeenCalled()
  })

  it('stops listening for the shortcut when the chat unmounts', async () => {
    const loads = mountPrint()
    openChat(loads, 4)
    pagedChat(80)
    wrapper?.unmount()
    wrapper = null

    const event = new KeyboardEvent('keydown', { key: 'p', ctrlKey: true, cancelable: true })
    window.dispatchEvent(event)

    expect(event.defaultPrevented).toBe(false)
  })
})
