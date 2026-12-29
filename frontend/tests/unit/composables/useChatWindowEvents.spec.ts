import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'

const router = { push: vi.fn(async () => {}) }
const chats = reactive({
  activeChatId: 4 as number | null,
  conversationAccess: 'owner' as string,
  conversationAccessFailed: false,
  loadConversationAccess: vi.fn(async () => {}),
})
const prefetch = vi.fn()

vi.mock('vue-router', () => ({ useRouter: () => router }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => chats }))
vi.mock('@/services/api/chatApi', () => ({ prefetchSseToken: () => prefetch() }))

const { useChatWindowEvents } = await import('@/composables/useChatWindowEvents')

function setup() {
  const options = {
    onOpenMemory: vi.fn(),
    onMessageReference: vi.fn(),
    openProviderSetup: vi.fn(),
    retryConversationAccess: vi.fn(),
  }
  return { events: useChatWindowEvents(options), options }
}

let visibility: DocumentVisibilityState = 'visible'
let current: ReturnType<typeof setup> | null = null

beforeEach(() => {
  vi.clearAllMocks()
  chats.activeChatId = 4
  chats.conversationAccess = 'owner'
  chats.conversationAccessFailed = false
  visibility = 'visible'
  vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => visibility)
})

afterEach(() => {
  current?.events.stop()
  current = null
  vi.restoreAllMocks()
})

const fire = (name: string, detail?: unknown) =>
  window.dispatchEvent(new CustomEvent(name, { detail }))

describe('useChatWindowEvents', () => {
  it('answers the page events while it listens', () => {
    current = setup()
    current.events.listen(true)
    fire('open-memory-dialog', { memoryId: 3 })
    fire('open-message-reference', { messageId: 8 })
    fire('open-first-run-setup')
    fire('open-feedback-dialog', { feedbackId: 12 })
    fire('open-feedback-dialog', {})
    expect(current.options.onOpenMemory).toHaveBeenCalledTimes(1)
    expect(current.options.onMessageReference).toHaveBeenCalledTimes(1)
    expect(current.options.openProviderSetup).toHaveBeenCalledTimes(1)
    expect(router.push).toHaveBeenCalledTimes(1)
    expect(router.push).toHaveBeenCalledWith({ name: 'feedbacks', query: { highlight: '12' } })
  })

  it('warms the token on focus and rechecks a shared chat when the tab comes back', () => {
    current = setup()
    current.events.listen(true)
    window.dispatchEvent(new Event('focus'))
    expect(prefetch).toHaveBeenCalledTimes(1)
    chats.conversationAccess = 'read'
    document.dispatchEvent(new Event('visibilitychange'))
    expect(prefetch).toHaveBeenCalledTimes(2)
    expect(chats.loadConversationAccess).toHaveBeenCalledWith(4)
    chats.conversationAccessFailed = true
    document.dispatchEvent(new Event('visibilitychange'))
    expect(current.options.retryConversationAccess).toHaveBeenCalledTimes(1)
  })

  it('ignores a hidden tab and the own chat', () => {
    current = setup()
    current.events.listen(true)
    visibility = 'hidden'
    document.dispatchEvent(new Event('visibilitychange'))
    visibility = 'visible'
    document.dispatchEvent(new Event('visibilitychange'))
    expect(prefetch).toHaveBeenCalledTimes(1)
    expect(chats.loadConversationAccess).not.toHaveBeenCalled()
  })

  it('leaves the token alone for a guest, and hears nothing after stop', () => {
    current = setup()
    current.events.listen(false)
    window.dispatchEvent(new Event('focus'))
    expect(prefetch).not.toHaveBeenCalled()
    current.events.stop()
    fire('open-memory-dialog', { memoryId: 3 })
    fire('open-first-run-setup')
    expect(current.options.onOpenMemory).not.toHaveBeenCalled()
    expect(current.options.openProviderSetup).not.toHaveBeenCalled()
  })
})
