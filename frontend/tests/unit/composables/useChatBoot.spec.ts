import { beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'

const route = reactive({ query: {} as Record<string, string | undefined> })
const router = { replace: vi.fn(async () => {}) }
const auth = reactive({ isAuthenticated: true, user: { id: 2 } as { id: number } | null })
const chats = reactive({
  activeChatId: 4 as number | null,
  loadChats: vi.fn(async () => {}),
  setActiveChat: vi.fn((id: number) => {
    chats.activeChatId = id
  }),
  createChat: vi.fn(async () => {}),
})
const history = reactive({
  messages: [] as unknown[],
  clear: vi.fn(),
  loadMessages: vi.fn(async () => {}),
})
const guest = reactive({
  chatId: null as number | null,
  initSession: vi.fn(async () => {}),
  loadMessages: vi.fn(async () => [] as unknown[]),
})
const incognito = reactive({ active: false })
const mediaJobs = { subscribe: vi.fn(async () => {}), loadActive: vi.fn(async () => {}) }
const approvals = { subscribe: vi.fn(async () => {}), load: vi.fn(async () => {}) }
const aiConfig = { loadModels: vi.fn(async () => {}), loadDefaults: vi.fn(async () => {}) }
const taximeter = reactive({ active: false, loadSummary: vi.fn(), seedFromHistory: vi.fn() })
const memories = { fetchMemories: vi.fn(async () => {}) }
const feedback = { fetchFeedbacks: vi.fn(async () => {}) }
const focusComposer = vi.fn()
const prefetch = vi.fn()
let approvalsOn = true

vi.mock('vue-router', () => ({ useRoute: () => route, useRouter: () => router }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => auth }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => chats }))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => history }))
vi.mock('@/stores/guest', () => ({ useGuestStore: () => guest }))
vi.mock('@/stores/incognito', () => ({ useIncognitoStore: () => incognito }))
vi.mock('@/stores/mediaJobs', () => ({ useMediaJobsStore: () => mediaJobs }))
vi.mock('@/stores/approvals', () => ({ useApprovalsStore: () => approvals }))
vi.mock('@/stores/aiConfig', () => ({ useAiConfigStore: () => aiConfig }))
vi.mock('@/stores/usageTaximeter', () => ({ useUsageTaximeterStore: () => taximeter }))
vi.mock('@/stores/userMemories', () => ({ useMemoriesStore: () => memories }))
vi.mock('@/stores/userFeedback', () => ({ useFeedbackStore: () => feedback }))
vi.mock('@/composables/useApprovalsFeature', () => ({ isApprovalsEnabled: () => approvalsOn }))
vi.mock('@/composables/useComposerTyping', () => ({ requestComposerFocus: () => focusComposer() }))
vi.mock('@/services/api/chatApi', () => ({ prefetchSseToken: () => prefetch() }))
vi.mock('@/utils/messageMapper', () => ({
  mapApiMessageRow: (row: { id: number }) => ({ id: row.id, role: 'user' }),
}))

const { openNewChat } = await import('@/composables/useNewChatOpening')
const { useChatBoot } = await import('@/composables/useChatBoot')

let unmounted = false
let loaded: number | null = null
let watcher: { chatId: number; done: Promise<void> } | null = null

function setup() {
  const options = {
    isUnmounted: () => unmounted,
    resumeRun: vi.fn(),
    scrollToBottom: vi.fn(),
    openFeatureGate: vi.fn(),
    remindAboutUpgrade: vi.fn(),
    restoreIncognitoTab: vi.fn(async () => {}),
    focusMessage: vi.fn(async () => {}),
    watcherLoad: () => watcher,
    loadedChat: {
      get: () => loaded,
      set: vi.fn((id: number) => {
        loaded = id
      }),
    },
    pinnedAssistant: {
      openFreshThreadIfNeeded: vi.fn(async () => {}),
      markBootstrapped: vi.fn(),
    },
    onSettled: vi.fn(),
  }
  return { start: useChatBoot(options).start, options }
}

beforeEach(() => {
  vi.clearAllMocks()
  route.query = {}
  auth.isAuthenticated = true
  auth.user = { id: 2 }
  chats.activeChatId = 4
  history.messages = []
  guest.chatId = null
  incognito.active = false
  taximeter.active = false
  approvalsOn = true
  unmounted = false
  loaded = null
  watcher = null
})

describe('useChatBoot signed in', () => {
  it('opens the last chat with its history, resumes its run, and focuses the composer', async () => {
    const { start, options } = setup()
    await start()
    expect(mediaJobs.subscribe).toHaveBeenCalledWith(2)
    expect(approvals.load).toHaveBeenCalledWith('pending')
    expect(mediaJobs.loadActive).toHaveBeenCalled()
    expect(memories.fetchMemories).toHaveBeenCalled()
    expect(history.loadMessages).toHaveBeenCalledWith(4)
    expect(options.loadedChat.set).toHaveBeenCalledWith(4)
    expect(options.resumeRun).toHaveBeenCalled()
    expect(options.pinnedAssistant.openFreshThreadIfNeeded).toHaveBeenCalled()
    expect(options.pinnedAssistant.markBootstrapped).toHaveBeenCalled()
    expect(options.onSettled).toHaveBeenCalled()
    expect(options.scrollToBottom).toHaveBeenCalledWith(true)
    expect(focusComposer).toHaveBeenCalled()
    expect(prefetch).toHaveBeenCalled()
    expect(options.remindAboutUpgrade).toHaveBeenCalled()
  })

  it('creates a chat when none is active, and subscribes no approvals when they are off', async () => {
    chats.activeChatId = null
    approvalsOn = false
    await setup().start()
    expect(chats.createChat).toHaveBeenCalledWith('New Chat')
    expect(history.loadMessages).not.toHaveBeenCalled()
    expect(approvals.subscribe).not.toHaveBeenCalled()
  })

  it('joins the watcher load for the same chat instead of loading it twice', async () => {
    let finish = () => {}
    watcher = { chatId: 4, done: new Promise<void>((resolve) => (finish = resolve)) }
    const { start, options } = setup()
    const started = start()
    await Promise.resolve()
    finish()
    await started
    expect(history.loadMessages).not.toHaveBeenCalled()
    expect(options.onSettled).toHaveBeenCalled()
  })

  it('keeps a loaded chat and an incognito transcript as they are', async () => {
    loaded = 4
    await setup().start()
    incognito.active = true
    loaded = null
    await setup().start()
    expect(history.loadMessages).not.toHaveBeenCalled()
  })

  it('opens a ?chat= link, clears it from the address, and keeps the pinned assistant out', async () => {
    route.query = { chat: '9', agentId: '3' }
    const { start, options } = setup()
    await start()
    expect(router.replace).toHaveBeenCalledWith({ query: { agentId: '3', chat: undefined } })
    expect(chats.setActiveChat).toHaveBeenCalledWith(9)
    expect(history.loadMessages).toHaveBeenCalledWith(9)
    expect(options.pinnedAssistant.openFreshThreadIfNeeded).not.toHaveBeenCalled()
    expect(options.pinnedAssistant.markBootstrapped).toHaveBeenCalled()
  })

  it('stays with the new chat when New chat is pressed while a link still loads', async () => {
    route.query = { chat: '9' }
    chats.loadChats.mockImplementationOnce(() =>
      openNewChat(async () => {
        chats.activeChatId = 31
      })
    )
    const { start, options } = setup()
    await start()
    expect(router.replace).toHaveBeenCalledWith({ query: { chat: undefined } })
    expect(chats.setActiveChat).not.toHaveBeenCalled()
    expect(chats.activeChatId).toBe(31)
    expect(options.pinnedAssistant.openFreshThreadIfNeeded).not.toHaveBeenCalled()
  })

  it('hands a ?message= link to the message focus and does not scroll to the bottom', async () => {
    route.query = { chat: '9', message: '77' }
    const { start, options } = setup()
    await start()
    expect(options.focusMessage).toHaveBeenCalledWith({ chatId: 9, messageId: 77 })
    expect(router.replace).toHaveBeenCalledWith({ query: { chat: undefined, message: undefined } })
    expect(history.loadMessages).not.toHaveBeenCalled()
    expect(options.scrollToBottom).not.toHaveBeenCalled()
  })

  it('stops after the chat list when the user has already left', async () => {
    chats.loadChats.mockImplementationOnce(async () => {
      unmounted = true
    })
    route.query = { chat: '9' }
    const { start, options } = setup()
    await start()
    expect(router.replace).not.toHaveBeenCalled()
    expect(options.restoreIncognitoTab).not.toHaveBeenCalled()
    expect(focusComposer).not.toHaveBeenCalled()
  })

  it('still marks the assistant settled when its thread fails to open', async () => {
    const { start, options } = setup()
    options.pinnedAssistant.openFreshThreadIfNeeded.mockRejectedValueOnce(new Error('down'))
    await expect(start()).rejects.toThrow('down')
    expect(options.pinnedAssistant.markBootstrapped).toHaveBeenCalled()
    expect(options.onSettled).toHaveBeenCalled()
    expect(focusComposer).not.toHaveBeenCalled()
  })

  it('seeds the taximeter from the loaded history when it runs', async () => {
    taximeter.active = true
    await setup().start()
    expect(taximeter.loadSummary).toHaveBeenCalled()
    expect(taximeter.seedFromHistory).toHaveBeenCalledWith(history.messages)
  })
})

describe('useChatBoot as a guest', () => {
  beforeEach(() => {
    auth.isAuthenticated = false
    auth.user = null
  })

  it("restores the guest's chat, resumes its run, and warms no token", async () => {
    guest.chatId = 5
    guest.loadMessages.mockResolvedValueOnce([{ id: 1 }, { id: 2 }])
    const { start, options } = setup()
    await start()
    expect(history.clear).toHaveBeenCalled()
    expect(history.messages).toEqual([
      { id: 1, role: 'user' },
      { id: 2, role: 'user' },
    ])
    expect(options.scrollToBottom).toHaveBeenCalledWith(true)
    expect(options.resumeRun).toHaveBeenCalled()
    expect(focusComposer).toHaveBeenCalled()
    expect(options.pinnedAssistant.markBootstrapped).toHaveBeenCalled()
    expect(chats.loadChats).not.toHaveBeenCalled()
    expect(approvals.load).not.toHaveBeenCalled()
    expect(mediaJobs.loadActive).not.toHaveBeenCalled()
    expect(prefetch).not.toHaveBeenCalled()
  })

  it('opens the feature gate a ?restricted= link names and clears the address', async () => {
    route.query = { restricted: 'files' }
    const { start, options } = setup()
    await start()
    expect(options.openFeatureGate).toHaveBeenCalledWith('files')
    expect(router.replace).toHaveBeenCalledWith({ query: {} })
    expect(options.resumeRun).not.toHaveBeenCalled()
  })

  it('stops when the guest has left during the session start', async () => {
    guest.initSession.mockImplementationOnce(async () => {
      unmounted = true
    })
    const { start, options } = setup()
    await start()
    expect(focusComposer).not.toHaveBeenCalled()
    expect(options.pinnedAssistant.markBootstrapped).not.toHaveBeenCalled()
  })
})
