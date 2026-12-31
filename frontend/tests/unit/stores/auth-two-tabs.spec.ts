import { afterEach, beforeEach, describe, expect, it, vi, type MockInstance } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

import { useAuthStore } from '@/stores/auth'
import { useChatModelPickStore } from '@/stores/chatModelPick'
import { setDraftAccount } from '@/services/draftStorage'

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
const page = vi.hoisted(() => ({
  currentRoute: { value: { name: 'files', fullPath: '/files', meta: {} as object } },
  push: vi.fn().mockResolvedValue(undefined),
  replace: vi.fn().mockResolvedValue(undefined),
}))
vi.mock('@/router', () => ({ default: page }))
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
  let listening: MockInstance<typeof window.addEventListener>

  beforeEach(() => {
    vi.stubGlobal('BroadcastChannel', undefined)
    listening = vi.spyOn(window, 'addEventListener')
    setActivePinia(createPinia())
    localStorage.clear()
    page.currentRoute.value = { name: 'files', fullPath: '/files', meta: {} }
    page.push.mockClear()
    page.replace.mockClear()
  })

  // A store of an earlier test would answer what this one is told.
  afterEach(() => {
    for (const [type, listener] of listening.mock.calls) {
      if (type === 'storage') window.removeEventListener(type, listener)
    }
    listening.mockRestore()
    vi.unstubAllGlobals()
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

  /** This tab has Ana (2) signed in and holds an unsent text. */
  async function signedInWithDraft(): Promise<void> {
    setDraftAccount(null)
    session.user.value = ACCOUNT
    session.check.mockResolvedValue(ACCOUNT)
    useAuthStore().adoptCurrentSession()
    await flushPromises()
    localStorage.setItem(
      'synaplan_input_u2_chat_7',
      JSON.stringify({ message: 'Half a question', timestamp: Date.now() })
    )
    session.user.value = null
    session.check.mockResolvedValue(null)
  }

  it.each([
    ['removes the unsent text when the person signs out in another tab', true, null],
    ['keeps the unsent text when the session only ended in another tab', false, 'Half a question'],
  ])('%s', async (_what, signedOut, left) => {
    await signedInWithDraft()

    window.dispatchEvent(
      new StorageEvent('storage', {
        key: 'synaplan_auth_principal',
        newValue: JSON.stringify({ userId: null, signedOut, ts: 2 }),
      })
    )
    await vi.waitFor(() => expect(useAuthStore().user).toBeNull())

    const draft = localStorage.getItem('synaplan_input_u2_chat_7')
    expect(draft && JSON.parse(draft).message).toBe(left)
  })

  function otherTab(principal: { userId: number | null; signedOut?: boolean }): void {
    window.dispatchEvent(
      new StorageEvent('storage', {
        key: 'synaplan_auth_principal',
        newValue: JSON.stringify({ ...principal, ts: 3 }),
      })
    )
  }

  it('follows a sign-in that comes right after the sign-out', async () => {
    await signedInWithDraft()
    let answer!: (user: null) => void
    session.check.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)))

    otherTab({ userId: null, signedOut: true })
    await vi.waitFor(() => expect(useAuthStore().user).toBeNull())
    await vi.waitFor(() => expect(answer).toBeTypeOf('function'))
    const ben = { ...ACCOUNT, id: 3 }
    session.user.value = ben
    session.check.mockResolvedValue(ben)
    otherTab({ userId: 3 })
    answer(null)

    await vi.waitFor(() => expect(useAuthStore().user?.id).toBe(3))
    expect(localStorage.getItem('synaplan_input_u2_chat_7')).toBeNull()
  })

  it('signs out here too when the server still knew the session at the first look', async () => {
    await signedInWithDraft()
    session.user.value = ACCOUNT
    session.check.mockResolvedValue(ACCOUNT)
    const looks = session.check.mock.calls.length

    otherTab({ userId: null, signedOut: true })
    await vi.waitFor(() => expect(session.check.mock.calls.length).toBeGreaterThan(looks))
    await vi.waitFor(() => expect(useAuthStore().user?.id).toBe(2))
    await flushPromises()

    // What the other tab says once the server has ended the session.
    session.user.value = null
    session.check.mockResolvedValue(null)
    otherTab({ userId: null, signedOut: true })
    await vi.waitFor(() => expect(useAuthStore().user).toBeNull())
  })

  it.each([
    ['leaves a page of the person who signed out', 'files', {}, true, 1],
    ['leaves the chat too, which a guest may open', 'chat', { requiresAuth: false }, true, 1],
    ['stays on a page that is open to everybody', 'shared-chat', { requiresAuth: false }, true, 0],
    ['stays where the same person goes on after the session ended', 'files', {}, false, 0],
  ])('%s', async (_what, name, meta, signedOut, moves) => {
    await signedInWithDraft()
    page.currentRoute.value = { name, fullPath: `/${name}`, meta }

    otherTab({ userId: null, signedOut })
    await vi.waitFor(() => expect(useAuthStore().user).toBeNull())
    await vi.dynamicImportSettled()
    await flushPromises()

    expect(page.push).toHaveBeenCalledTimes(moves)
    if (moves) expect(page.push).toHaveBeenCalledWith({ name: 'login' })
  })

  it('leaves the sign-in form when somebody signs in in another tab', async () => {
    await signedInWithDraft()
    otherTab({ userId: null, signedOut: true })
    await vi.waitFor(() => expect(useAuthStore().user).toBeNull())
    await flushPromises()
    page.currentRoute.value = { name: 'login', fullPath: '/login?redirect=/files', meta: {} }

    session.user.value = ACCOUNT
    session.check.mockResolvedValue(ACCOUNT)
    otherTab({ userId: 2 })

    await vi.waitFor(() =>
      expect(page.replace).toHaveBeenCalledWith({ path: '/login?redirect=/files', force: true })
    )
  })
})
