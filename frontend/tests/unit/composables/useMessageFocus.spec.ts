import { beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, reactive, ref } from 'vue'
import type { OpenMessageTarget } from '@/composables/useScrollToMessage'

type OpenDeps = {
  ensureChatReady: (chatId: number) => Promise<'ready' | 'gone'>
  notifyMissing: () => void
  isCancelled: () => boolean
}

const auth = { isAuthenticated: true }
const history = reactive({
  isLoadingMessages: false,
  messages: [] as Array<{ backendMessageId?: number }>,
  hasMoreMessages: false,
  loadMessages: vi.fn(async () => {}),
  loadMoreMessages: vi.fn(async () => {}),
})
const chats = reactive({
  activeChatId: 1 as number | null,
  setActiveChat: vi.fn((id: number) => {
    chats.activeChatId = id
  }),
})
const incognito = reactive({ active: false, endSession: vi.fn(async () => {}) })
const info = vi.fn()
const openSourceMessage = vi.fn(async (target: OpenMessageTarget, deps: OpenDeps) => {
  await deps.ensureChatReady(target.chatId)
})

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => auth }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => chats }))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => history }))
vi.mock('@/stores/incognito', () => ({ useIncognitoStore: () => incognito }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => ({ info }) }))
vi.mock('@/composables/useScrollToMessage', () => ({
  openSourceMessage: (target: OpenMessageTarget, deps: OpenDeps) => openSourceMessage(target, deps),
}))

const { useMessageFocus } = await import('@/composables/useMessageFocus')

function setup(loaded: number | null = 1) {
  let loadedChat = loaded
  const options = {
    container: ref<HTMLElement | null>(null),
    historyLoad: { skipNext: vi.fn(), release: vi.fn() },
    loadedChat: {
      get: () => loadedChat,
      set: vi.fn((id: number) => {
        loadedChat = id
      }),
    },
    onHistoryLoaded: vi.fn(),
    beforeScroll: vi.fn(),
    afterScroll: vi.fn(),
    isUnmounted: () => false,
  }
  const focus = effectScope().run(() => useMessageFocus(options))!
  return { focus, options }
}

describe('useMessageFocus', () => {
  beforeEach(() => {
    auth.isAuthenticated = true
    history.isLoadingMessages = false
    history.loadMessages.mockClear()
    chats.activeChatId = 1
    chats.setActiveChat.mockClear()
    incognito.active = false
    incognito.endSession.mockClear()
    info.mockClear()
    openSourceMessage.mockReset()
    openSourceMessage.mockImplementation(async (target, deps) => {
      await deps.ensureChatReady(target.chatId)
    })
  })

  it('switches to the chat and loads its history itself', async () => {
    const { focus, options } = setup()
    await focus.enqueue({ chatId: 5, messageId: 9 })

    expect(options.historyLoad.skipNext).toHaveBeenCalledTimes(1)
    expect(chats.setActiveChat).toHaveBeenCalledWith(5)
    expect(history.loadMessages).toHaveBeenCalledWith(5)
    expect(options.loadedChat.set).toHaveBeenCalledWith(5)
    expect(options.onHistoryLoaded).toHaveBeenCalledTimes(1)
  })

  it('does not reload a chat whose history is already on screen', async () => {
    const { focus, options } = setup(1)
    await focus.enqueue({ chatId: 1, messageId: 9 })

    expect(chats.setActiveChat).not.toHaveBeenCalled()
    expect(history.loadMessages).not.toHaveBeenCalled()
    expect(options.onHistoryLoaded).not.toHaveBeenCalled()
  })

  it('ends an incognito session before it opens a saved chat', async () => {
    incognito.active = true
    const { focus } = setup()
    await focus.enqueue({ chatId: 5, messageId: 9 })
    expect(incognito.endSession).toHaveBeenCalledTimes(1)
  })

  it('opens nothing for a guest', async () => {
    auth.isAuthenticated = false
    const { focus } = setup()
    await focus.enqueue({ chatId: 5, messageId: 9 })
    expect(openSourceMessage).not.toHaveBeenCalled()
  })

  it('waits for a running history load before it checks the chat', async () => {
    history.isLoadingMessages = true
    const { focus } = setup()
    const done = focus.enqueue({ chatId: 1, messageId: 9 })
    await nextTick()
    await nextTick()
    expect(history.loadMessages).not.toHaveBeenCalled()

    history.isLoadingMessages = false
    await done
    expect(openSourceMessage).toHaveBeenCalledTimes(1)
  })

  it('cancels an older focus when a newer one arrives', async () => {
    const cancelled: boolean[] = []
    openSourceMessage.mockImplementation(async (_target, deps) => {
      await Promise.resolve()
      cancelled.push(deps.isCancelled())
    })
    const { focus } = setup()
    const first = focus.enqueue({ chatId: 1, messageId: 1 })
    const second = focus.enqueue({ chatId: 1, messageId: 2 })
    await Promise.all([first, second])

    expect(openSourceMessage).toHaveBeenCalledTimes(1)
    expect(cancelled).toEqual([false])
  })

  it('keeps a chat load from pulling the view to the bottom over a focus', async () => {
    let during: boolean | null = null
    openSourceMessage.mockImplementationOnce(async () => {
      during = focus.yieldsBottomScroll(focus.current())
    })
    const { focus } = setup()
    const before = focus.current()
    expect(focus.yieldsBottomScroll(before)).toBe(false)

    await focus.enqueue({ chatId: 1, messageId: 9 })

    expect(during).toBe(true)
    expect(focus.yieldsBottomScroll(focus.current())).toBe(false)
    expect(focus.yieldsBottomScroll(before)).toBe(true)
  })

  it('tells the person when the message is gone', async () => {
    openSourceMessage.mockImplementationOnce(async (_target, deps) => {
      deps.notifyMissing()
    })
    const { focus } = setup()
    await focus.enqueue({ chatId: 1, messageId: 9 })
    expect(info).toHaveBeenCalledWith('messageRefs.notFound')
  })

  it('takes a reference event only with positive integer ids', async () => {
    const { focus } = setup()
    const event = (detail: unknown) => new CustomEvent('open-message-reference', { detail })

    focus.onReferenceEvent(event({ chatId: 0, messageId: 3 }))
    focus.onReferenceEvent(event({ chatId: 2, messageId: -1 }))
    focus.onReferenceEvent(event(undefined))
    focus.onReferenceEvent(event({ chatId: '1', messageId: '3' }))
    focus.onReferenceEvent(event({ chatId: 1, messageId: 1.5 }))
    focus.onReferenceEvent(event({ chatId: 1, messageId: Number.POSITIVE_INFINITY }))
    await Promise.resolve()
    expect(openSourceMessage).not.toHaveBeenCalled()

    focus.onReferenceEvent(event({ chatId: 1, messageId: 3 }))
    await vi.waitFor(() => expect(openSourceMessage).toHaveBeenCalledTimes(1))
  })

  it('releases a pending wait when the view goes away', async () => {
    history.isLoadingMessages = true
    const { focus } = setup()
    const done = focus.enqueue({ chatId: 1, messageId: 9 })
    await nextTick()
    await nextTick()

    focus.dispose()
    await done
    expect(openSourceMessage).toHaveBeenCalledTimes(1)
  })
})
