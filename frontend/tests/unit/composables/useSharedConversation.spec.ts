import { beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, reactive } from 'vue'

const chats = reactive({
  activeChatId: 4 as number | null,
  conversationAccess: 'owner' as string | null,
  conversationSource: null as { owner?: { name?: string } } | null,
  loadConversationAccess: vi.fn(async () => {}),
  resolveConversationAccessAsOwn: vi.fn(),
  retryConversationAccess: vi.fn(async () => {}),
  setActiveChat: vi.fn((id: number) => {
    chats.activeChatId = id
  }),
  loadChats: vi.fn(async () => {}),
})
const incognito = reactive({ active: false })
const showError = vi.fn()
const continueChat = vi.fn()
let sharingOn = true

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => chats }))
vi.mock('@/stores/incognito', () => ({ useIncognitoStore: () => incognito }))
vi.mock('@/services/api/iamApi', () => ({
  iamApi: { continueChat: (id: number) => continueChat(id) },
}))
vi.mock('@/composables/useIamFeature', () => ({ isIamSharingEnabled: () => sharingOn }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => ({ error: showError }) }))

const { useSharedConversation } = await import('@/composables/useSharedConversation')

let guest = false
function setup() {
  const scope = effectScope()
  const shared = scope.run(() => useSharedConversation(() => guest))!
  return { shared, scope }
}

const gone = (status: number) => Object.assign(new Error('gone'), { name: 'ApiError', status })

beforeEach(() => {
  vi.clearAllMocks()
  chats.activeChatId = 4
  chats.conversationAccess = 'owner'
  chats.conversationSource = null
  incognito.active = false
  sharingOn = true
  guest = false
})

describe('useSharedConversation', () => {
  it('loads the access for the open chat and on every switch, and resolves no chat as own', async () => {
    const { scope } = setup()
    expect(chats.loadConversationAccess).toHaveBeenCalledWith(4)
    chats.activeChatId = 9
    await nextTick()
    expect(chats.loadConversationAccess).toHaveBeenCalledWith(9)
    chats.activeChatId = null
    await nextTick()
    expect(chats.resolveConversationAccessAsOwn).toHaveBeenCalled()
    scope.stop()
  })

  it('names the access and the owner of a shared chat, and locks a read-only one', () => {
    chats.conversationAccess = 'read'
    chats.conversationSource = { owner: { name: '  Ana  ' } }
    const { shared, scope } = setup()
    expect(shared.access.value).toBe('read')
    expect(shared.ownerName.value).toBe('Ana')
    expect(shared.locked.value).toBe(true)
    expect(shared.canCompose.value).toBe(false)
    chats.conversationAccess = 'owner'
    expect(shared.access.value).toBeNull()
    expect(shared.canCompose.value).toBe(true)
    scope.stop()
  })

  it('does not count a loading access as the owner', () => {
    chats.conversationAccess = null
    const { shared, scope } = setup()
    expect(shared.canCompose.value).toBe(false)
    scope.stop()
  })

  it('runs one retry at a time', async () => {
    let finish = () => {}
    chats.retryConversationAccess.mockImplementationOnce(
      () => new Promise<void>((resolve) => (finish = resolve))
    )
    const { shared, scope } = setup()
    const first = shared.retry()
    expect(shared.retrying.value).toBe(true)
    await shared.retry()
    expect(chats.retryConversationAccess).toHaveBeenCalledTimes(1)
    finish()
    await first
    expect(shared.retrying.value).toBe(false)
    scope.stop()
  })

  it('continues a shared chat as an own copy and opens it', async () => {
    continueChat.mockResolvedValueOnce({ id: 12 })
    const { shared, scope } = setup()
    await shared.continueAsCopy()
    expect(continueChat).toHaveBeenCalledWith(4)
    expect(chats.setActiveChat).toHaveBeenCalledWith(12)
    expect(chats.loadChats).toHaveBeenCalled()
    expect(chats.loadConversationAccess).toHaveBeenLastCalledWith(12)
    expect(showError).not.toHaveBeenCalled()
    scope.stop()
  })

  it('makes one copy at a time', async () => {
    let finish = (_copy: { id: number }) => {}
    continueChat.mockImplementationOnce(
      () => new Promise<{ id: number }>((resolve) => (finish = resolve))
    )
    const { shared, scope } = setup()
    const first = shared.continueAsCopy()
    expect(shared.continuing.value).toBe(true)
    await shared.continueAsCopy()
    expect(continueChat).toHaveBeenCalledTimes(1)
    finish({ id: 12 })
    await first
    expect(shared.continuing.value).toBe(false)
    scope.stop()
  })

  it('says why a copy failed after the share changed', async () => {
    const { shared, scope } = setup()
    continueChat.mockRejectedValueOnce(gone(403))
    chats.loadConversationAccess.mockImplementationOnce(async () => {
      chats.conversationAccess = 'read'
    })
    await shared.continueAsCopy()
    expect(showError).toHaveBeenLastCalledWith('iam.continueNeedsUse')
    continueChat.mockRejectedValueOnce(new Error('network'))
    await shared.continueAsCopy()
    expect(showError).toHaveBeenLastCalledWith('iam.continueFailed')
    scope.stop()
  })

  it('does nothing without an open chat', async () => {
    chats.activeChatId = null
    const { shared, scope } = setup()
    await shared.continueAsCopy()
    expect(continueChat).not.toHaveBeenCalled()
    scope.stop()
  })
})
