import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

import { useAuthStore } from '@/stores/auth'
import { useChatModelPickStore } from '@/stores/chatModelPick'

const session = vi.hoisted(() => ({ check: vi.fn(), user: { value: null as unknown } }))

vi.mock('@/services/authService', () => ({
  authService: {
    getUser: () => session.user,
    getImpersonator: () => ({ value: null }),
    getCurrentUser: session.check,
  },
}))
vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ reload: vi.fn().mockResolvedValue(undefined) }),
}))
vi.mock('@/services/guestChatHandover', () => ({
  keepGuestChatAfterSignIn: vi.fn().mockResolvedValue(undefined),
  forgetGuestChatToKeep: vi.fn(),
}))
const resetChats = vi.hoisted(() => vi.fn())
vi.mock('@/stores/chats', () => ({ useChatsStore: () => ({ $reset: resetChats }) }))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => ({ clear: vi.fn() }) }))

const ACCOUNT = { id: 2, email: 'rs@example.com', level: 'PRO' }

/** What another tab writes once its own session check has answered. */
function otherTabSays(userId: number): void {
  window.dispatchEvent(
    new StorageEvent('storage', {
      key: 'synaplan_auth_principal',
      newValue: JSON.stringify({ userId, ts: 1 }),
    })
  )
}

describe('useAuthStore — two tabs', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    localStorage.clear()
  })

  it('takes another tab that loads at the same time for no change of account', async () => {
    localStorage.setItem(
      'synaplan_chat_model_picks',
      JSON.stringify({ userId: 2, byChat: { 12: 240 } })
    )
    let answer!: (user: typeof ACCOUNT) => void
    session.check.mockReturnValue(new Promise((resolve) => (answer = resolve)))
    const auth = useAuthStore()
    const checked = auth.checkAuth()

    otherTabSays(2)
    // A reset would load the stores it empties first.
    await vi.dynamicImportSettled()
    await flushPromises()
    session.user.value = ACCOUNT
    answer(ACCOUNT)
    await checked
    await flushPromises()

    expect(auth.user?.id).toBe(2)
    expect(resetChats).not.toHaveBeenCalled()
    expect(useChatModelPickStore().remembered(12)).toBe(240)

    // Someone else signing in over there still is one.
    session.user.value = { ...ACCOUNT, id: 3 }
    session.check.mockResolvedValue(session.user.value)
    otherTabSays(3)
    await vi.waitFor(() => expect(auth.user?.id).toBe(3))

    expect(resetChats).toHaveBeenCalled()
    expect(localStorage.getItem('synaplan_chat_model_picks')).toBeNull()
  })
})
