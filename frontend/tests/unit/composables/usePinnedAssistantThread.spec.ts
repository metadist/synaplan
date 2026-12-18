import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, ref } from 'vue'

const queryAgentId = ref<number | null>(null)
const agentsEnabled = ref(true)
const auth = { isAuthenticated: true }
const history = {
  messages: [] as Array<{ agentId?: number | null }>,
  loadMessages: vi.fn(async () => {}),
}
const chats = {
  activeChatId: 1 as number | null,
  findOrCreateEmptyChat: vi.fn(async (): Promise<{ id: number } | null> => {
    chats.activeChatId = 2
    return { id: 2 }
  }),
}
const goToFreshChat = vi.fn(async () => {})

vi.mock('vue-router', () => ({
  useRoute: () => ({ query: {} }),
  useRouter: () => ({}),
}))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => auth }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => chats }))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => history }))
vi.mock('@/composables/useAgentsFeature', () => ({
  isAgentsEnabled: () => agentsEnabled.value,
}))
vi.mock('@/composables/useNewChatOpening', () => ({
  openNewChat: (open: () => Promise<void>) => open(),
}))
vi.mock('@/composables/usePinnedAssistant', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/composables/usePinnedAssistant')>()
  return {
    ...actual,
    goToFreshChat: (...args: unknown[]) => goToFreshChat(...(args as [])),
    usePinnedAssistant: () => ({
      agentId: ref(queryAgentId.value),
      queryAgentId,
      name: ref('Contract helper'),
      starterPrompts: ref([]),
    }),
  }
})

const { usePinnedAssistantThread } = await import('@/composables/usePinnedAssistantThread')

const scopes: Array<ReturnType<typeof effectScope>> = []

function setup() {
  const skip = { skipNext: vi.fn(), release: vi.fn() }
  const scope = effectScope()
  scopes.push(scope)
  const thread = scope.run(() => usePinnedAssistantThread(skip))!
  return { thread, skip, scope }
}

describe('usePinnedAssistantThread', () => {
  afterEach(() => {
    scopes.splice(0).forEach((scope) => scope.stop())
  })

  beforeEach(() => {
    queryAgentId.value = null
    agentsEnabled.value = true
    auth.isAuthenticated = true
    history.messages = []
    history.loadMessages.mockClear()
    chats.activeChatId = 1
    chats.findOrCreateEmptyChat.mockClear()
    goToFreshChat.mockClear()
  })

  it('lets Send run at once when no assistant is pinned', () => {
    const { thread } = setup()
    expect(thread.threadReady.value).toBe(true)
    expect(thread.isBootstrapped()).toBe(true)
  })

  it('holds Send for a pinned assistant until the mount settles', () => {
    queryAgentId.value = 7
    const { thread } = setup()
    expect(thread.threadReady.value).toBe(false)
    expect(thread.isBootstrapped()).toBe(false)
    thread.markBootstrapped()
    expect(thread.threadReady.value).toBe(true)
    expect(thread.isBootstrapped()).toBe(true)
  })

  it('opens an empty thread for the assistant instead of the last conversation', async () => {
    queryAgentId.value = 7
    history.messages = [{ agentId: null }]
    const { thread, skip } = setup()

    await thread.openFreshThreadIfNeeded()

    expect(skip.skipNext).toHaveBeenCalledTimes(1)
    expect(chats.findOrCreateEmptyChat).toHaveBeenCalledTimes(1)
    expect(history.loadMessages).toHaveBeenCalledWith(2)
    expect(skip.release).not.toHaveBeenCalled()
    expect(thread.threadReady.value).toBe(true)
  })

  it('releases the history skip when the chat did not change', async () => {
    queryAgentId.value = 7
    history.messages = [{ agentId: null }]
    chats.findOrCreateEmptyChat.mockImplementationOnce(async () => ({ id: 1 }))
    const { thread, skip } = setup()

    await thread.openFreshThreadIfNeeded()

    expect(skip.release).toHaveBeenCalledTimes(1)
    expect(history.loadMessages).not.toHaveBeenCalled()
  })

  it('stays on an empty chat and opens no other', async () => {
    queryAgentId.value = 7
    const { thread, skip } = setup()

    await thread.openFreshThreadIfNeeded()

    expect(chats.findOrCreateEmptyChat).not.toHaveBeenCalled()
    expect(skip.skipNext).not.toHaveBeenCalled()
    expect(thread.threadReady.value).toBe(true)
  })

  it('never opens a thread for a guest or with agents off', async () => {
    queryAgentId.value = 7
    history.messages = [{ agentId: null }]
    auth.isAuthenticated = false
    const { thread } = setup()
    await thread.openFreshThreadIfNeeded()

    auth.isAuthenticated = true
    agentsEnabled.value = false
    await thread.openFreshThreadIfNeeded()

    expect(chats.findOrCreateEmptyChat).not.toHaveBeenCalled()
    expect(thread.threadReady.value).toBe(true)
  })

  it('follows a new pin in the URL only after the mount settled', async () => {
    history.messages = [{ agentId: null }]
    const { thread } = setup()
    expect(thread.isBootstrapped()).toBe(true)

    queryAgentId.value = 9
    await nextTick()
    await vi.waitFor(() => expect(chats.findOrCreateEmptyChat).toHaveBeenCalledTimes(1))
    await vi.waitFor(() => expect(thread.threadReady.value).toBe(true))
  })

  it('opens Send again when the pin leaves the URL', async () => {
    queryAgentId.value = 7
    history.messages = [{ agentId: null }]
    const { thread } = setup()
    thread.markBootstrapped()
    thread.threadReady.value = false

    queryAgentId.value = null
    await nextTick()

    expect(thread.threadReady.value).toBe(true)
    expect(chats.findOrCreateEmptyChat).not.toHaveBeenCalled()
  })

  it('does not follow a new pin for a guest', async () => {
    history.messages = [{ agentId: null }]
    auth.isAuthenticated = false
    const { thread } = setup()

    queryAgentId.value = 9
    await nextTick()

    expect(thread.threadReady.value).toBe(true)
    expect(chats.findOrCreateEmptyChat).not.toHaveBeenCalled()
  })

  it('ignores a pin change before the mount settled', async () => {
    queryAgentId.value = 7
    history.messages = [{ agentId: null }]
    setup()

    queryAgentId.value = 9
    await nextTick()
    expect(chats.findOrCreateEmptyChat).not.toHaveBeenCalled()
  })

  it('names the explicit agent first, then the pin of a fresh thread', () => {
    queryAgentId.value = 7
    const { thread } = setup()
    expect(thread.outgoingAgentId(3)).toBe(3)
    expect(thread.outgoingAgentId()).toBe(7)

    history.messages = [{ agentId: null }]
    expect(thread.outgoingAgentId()).toBeUndefined()
    expect(thread.captureOutgoingAgentId()).toBeNull()
  })

  it('leaves the assistant for an empty chat without the pin', async () => {
    const { thread } = setup()
    await thread.stop()
    expect(chats.findOrCreateEmptyChat).toHaveBeenCalledTimes(1)
    expect(goToFreshChat).toHaveBeenCalledTimes(1)
  })
})
