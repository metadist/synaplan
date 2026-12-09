import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useForgetGoneChats } from '@/composables/search/forgetGoneChats'

interface ActionContext {
  name: string
  args: number[]
  after: (callback: () => void) => void
}

const store = vi.hoisted(() => ({
  chats: [] as Array<{ id: number }>,
  listeners: [] as Array<(context: ActionContext) => void>,
  $onAction(listener: (context: ActionContext) => void) {
    this.listeners.push(listener)
  },
}))
const forgetSearchRecent = vi.hoisted(() => vi.fn())

vi.mock('@/stores/chats', () => ({ useChatsStore: () => store }))
vi.mock('@/composables/search/useSearchRecents', () => ({ forgetSearchRecent }))

/** Runs one store action through the subscription: `effect` is what the action does. */
function act(name: string, chatId: number, effect: () => void = () => {}) {
  const afterCallbacks: Array<() => void> = []
  for (const listener of store.listeners) {
    listener({ name, args: [chatId], after: (callback) => afterCallbacks.push(callback) })
  }
  effect()
  for (const callback of afterCallbacks) callback()
}

describe('useForgetGoneChats', () => {
  beforeEach(() => {
    store.chats = [{ id: 5 }, { id: 6 }]
    store.listeners = []
    forgetSearchRecent.mockClear()
    useForgetGoneChats()
  })

  it('forgets a chat the server reports as gone', () => {
    act('releaseUnavailableChat', 9)
    expect(forgetSearchRecent).toHaveBeenCalledWith('chat:9')
  })

  it('forgets a chat once its delete removed it from the list', () => {
    act('deleteChat', 5, () => {
      store.chats = store.chats.filter((chat) => chat.id !== 5)
    })
    expect(forgetSearchRecent).toHaveBeenCalledWith('chat:5')
  })

  it('keeps the recent when the delete failed and the chat is still listed', () => {
    act('deleteChat', 5)
    expect(forgetSearchRecent).not.toHaveBeenCalled()
  })

  it('ignores other actions', () => {
    act('setActiveChat', 5)
    expect(forgetSearchRecent).not.toHaveBeenCalled()
  })
})
