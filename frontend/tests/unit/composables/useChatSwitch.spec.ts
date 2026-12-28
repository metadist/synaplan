import { beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, reactive } from 'vue'
import { createChatHistoryLoads } from '@/composables/useChatHistoryLoads'

const route = reactive({ query: {} as Record<string, string | undefined> })
const router = { replace: vi.fn(async () => {}) }
const chats = reactive({
  activeChatId: 4 as number | null,
  chats: [] as Array<{ id: number; messageCount?: number }>,
  setActiveChat: vi.fn((id: number) => {
    chats.activeChatId = id
  }),
  tidyAwayLeftChat: vi.fn(async () => {}),
})
const history = reactive({
  messages: [] as unknown[],
  clear: vi.fn(),
  loadMessages: vi.fn(async () => {}),
})
const incognito = reactive({ active: false, endSession: vi.fn(async () => {}) })
const taximeter = reactive({ active: false, seedFromHistory: vi.fn() })
const focusComposer = vi.fn()

vi.mock('vue-router', () => ({ useRoute: () => route, useRouter: () => router }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => chats }))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => history }))
vi.mock('@/stores/incognito', () => ({ useIncognitoStore: () => incognito }))
vi.mock('@/stores/usageTaximeter', () => ({ useUsageTaximeterStore: () => taximeter }))
vi.mock('@/composables/useComposerTyping', () => ({ requestComposerFocus: () => focusComposer() }))

const { useChatSwitch, useChatQueryLinks } = await import('@/composables/useChatSwitch')

let streaming = false
let bootstrapped = true
let focusMoved = false

function setup() {
  const loads = createChatHistoryLoads()
  loads.settleBoot()
  const options = {
    loads,
    isStreaming: () => streaming,
    run: { detach: vi.fn(), forget: vi.fn(), resume: vi.fn() },
    clearQuote: vi.fn(),
    focus: {
      current: () => 0,
      yieldsBottomScroll: () => focusMoved,
      enqueue: vi.fn(async () => {}),
    },
    scrollToBottom: vi.fn(),
  }
  const scope = effectScope()
  scope.run(() => {
    useChatSwitch(options)
    useChatQueryLinks({ isBootstrapped: () => bootstrapped, focus: options.focus.enqueue })
  })
  return { options, loads, scope }
}

const settle = async () => {
  for (let i = 0; i < 6; i++) await nextTick()
}

beforeEach(() => {
  vi.clearAllMocks()
  route.query = {}
  chats.activeChatId = 4
  chats.chats = []
  history.messages = []
  incognito.active = false
  taximeter.active = false
  streaming = false
  bootstrapped = true
  focusMoved = false
})

describe('useChatSwitch: picking a chat', () => {
  it("loads the picked chat's history, resumes its run, and lands at the bottom", async () => {
    taximeter.active = true
    const { options, loads, scope } = setup()
    chats.activeChatId = 9
    await settle()
    expect(history.loadMessages).toHaveBeenCalledWith(9)
    expect(loads.loadedChat.get()).toBe(9)
    expect(options.run.forget).toHaveBeenCalled()
    expect(options.run.resume).toHaveBeenCalled()
    expect(taximeter.seedFromHistory).toHaveBeenCalled()
    expect(options.scrollToBottom).toHaveBeenCalledWith(true)
    expect(focusComposer).toHaveBeenCalled()
    scope.stop()
  })

  it('detaches a running turn and ends incognito on a switch', async () => {
    streaming = true
    incognito.active = true
    const { options, scope } = setup()
    chats.activeChatId = 9
    await settle()
    expect(options.run.detach).toHaveBeenCalled()
    expect(incognito.endSession).toHaveBeenCalled()
    scope.stop()
  })

  it('leaves the load, the resume and the taximeter to whoever asked for a skip', async () => {
    taximeter.active = true
    const { options, loads, scope } = setup()
    loads.skip.skipNext()
    chats.activeChatId = 9
    await settle()
    expect(history.loadMessages).not.toHaveBeenCalled()
    expect(options.run.forget).toHaveBeenCalled()
    expect(options.run.resume).not.toHaveBeenCalled()
    expect(taximeter.seedFromHistory).not.toHaveBeenCalled()
    expect(loads.takeSkip()).toBe(false)
    scope.stop()
  })

  it('keeps an incognito transcript while the page start selects the first chat', async () => {
    chats.activeChatId = null
    incognito.active = true
    const loads = createChatHistoryLoads()
    const scope = effectScope()
    const options = {
      loads,
      isStreaming: () => false,
      run: { detach: vi.fn(), forget: vi.fn(), resume: vi.fn() },
      clearQuote: vi.fn(),
      focus: { current: () => 0, yieldsBottomScroll: () => false, enqueue: vi.fn() },
      scrollToBottom: vi.fn(),
    }
    scope.run(() => useChatSwitch(options))
    loads.skip.skipNext()
    chats.activeChatId = 9
    await settle()
    expect(incognito.endSession).not.toHaveBeenCalled()
    expect(history.loadMessages).not.toHaveBeenCalled()
    // The skip is used up even though the incognito boot already skipped.
    expect(loads.takeSkip()).toBe(false)
    scope.stop()
  })

  it('does not scroll down while a message link holds the view', async () => {
    focusMoved = true
    const { options, scope } = setup()
    chats.activeChatId = 9
    await settle()
    expect(options.scrollToBottom).not.toHaveBeenCalled()
    scope.stop()
  })

  it('tidies away an empty chat left for one with messages, never two empty ones', async () => {
    chats.chats = [{ id: 4, messageCount: 0 }, { id: 9, messageCount: 3 }, { id: 10 }]
    const { scope } = setup()
    chats.activeChatId = 9
    await settle()
    expect(chats.tidyAwayLeftChat).toHaveBeenCalledWith(4)
    chats.tidyAwayLeftChat.mockClear()
    history.messages = []
    chats.chats = [
      { id: 9, messageCount: 0 },
      { id: 10, messageCount: 0 },
    ]
    chats.activeChatId = 10
    await settle()
    expect(chats.tidyAwayLeftChat).not.toHaveBeenCalled()
    scope.stop()
  })

  it('keeps a left chat that holds messages in the transcript', async () => {
    chats.chats = [
      { id: 4, messageCount: 0 },
      { id: 9, messageCount: 3 },
    ]
    history.messages = [{ id: 'a' }]
    const { scope } = setup()
    chats.activeChatId = 9
    await settle()
    expect(chats.tidyAwayLeftChat).not.toHaveBeenCalled()
    scope.stop()
  })

  it('does nothing more when no chat is picked', async () => {
    const { options, scope } = setup()
    chats.activeChatId = null
    await settle()
    expect(history.loadMessages).not.toHaveBeenCalled()
    expect(options.run.forget).not.toHaveBeenCalled()
    scope.stop()
  })
})

describe('useChatSwitch: incognito on and off', () => {
  it('swaps in an empty transcript, then brings the stored chat back', async () => {
    streaming = true
    const { options, loads, scope } = setup()
    loads.loadedChat.set(4)
    incognito.active = true
    await settle()
    expect(options.run.detach).toHaveBeenCalled()
    expect(options.clearQuote).toHaveBeenCalled()
    expect(history.clear).toHaveBeenCalled()
    expect(loads.loadedChat.get()).toBeNull()
    expect(history.loadMessages).not.toHaveBeenCalled()
    incognito.active = false
    await settle()
    expect(history.loadMessages).toHaveBeenCalledWith(4)
    expect(loads.loadedChat.get()).toBe(4)
    expect(options.scrollToBottom).toHaveBeenCalledWith(true)
    scope.stop()
  })
})

describe('useChatQueryLinks: links while the page is open', () => {
  it('opens a ?chat= link and clears it', async () => {
    const { scope } = setup()
    route.query = { chat: '9', q: 'x' }
    await settle()
    expect(router.replace).toHaveBeenCalledWith({ query: { chat: undefined, q: 'x' } })
    expect(chats.setActiveChat).toHaveBeenCalledWith(9)
    scope.stop()
  })

  it('hands a ?message= link to the message focus', async () => {
    const { options, scope } = setup()
    route.query = { chat: '9', message: '77' }
    await settle()
    expect(options.focus.enqueue).toHaveBeenCalledWith({ chatId: 9, messageId: 77 })
    expect(chats.setActiveChat).not.toHaveBeenCalled()
    scope.stop()
  })

  it('leaves a link to the page start, and ignores a bad id', async () => {
    bootstrapped = false
    const first = setup()
    route.query = { chat: '9' }
    await settle()
    first.scope.stop()
    bootstrapped = true
    const second = setup()
    route.query = { chat: 'abc' }
    await settle()
    expect(router.replace).not.toHaveBeenCalled()
    expect(chats.setActiveChat).not.toHaveBeenCalled()
    second.scope.stop()
  })
})
