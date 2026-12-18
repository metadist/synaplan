import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { ref } from 'vue'

import { useChatLanding } from '@/composables/useChatLanding'
import { useAuthStore } from '@/stores/auth'
import { useHistoryStore, type Message } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'

const startsOnSend = ref(false)
const config = vi.hoisted(() => ({ setup: { chatReady: true } }))

vi.mock('@/composables/useFreeApiStartOnSend', () => ({
  useFreeApiStartOnSend: () => ({ startsOnSend, startErrorKey: ref(null), readyForSend: vi.fn() }),
}))
vi.mock('@/services/api/httpClient', () => ({
  httpClient: vi.fn(),
  getConfigSync: () => ({ features: {}, setup: config.setup }),
}))

// The account format: `YYYY-MM-DD HH:MM:SS`.
const now = () => new Date().toISOString().slice(0, 19).replace('T', ' ')

const signIn = (created: string) => {
  useAuthStore().user = { id: 1, email: 'demo@synaplan.com', level: 'NEW', created } as never
}

const landing = (overrides: Partial<Parameters<typeof useChatLanding>[0]> = {}) =>
  useChatLanding({
    hasPinnedAssistant: () => false,
    starterPromptCount: () => 0,
    canCompose: () => true,
    setInputText: vi.fn(),
    ...overrides,
  })

describe('useChatLanding', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    startsOnSend.value = false
    config.setup.chatReady = true
  })

  it('is an empty landing only without messages and while nothing loads', () => {
    const history = useHistoryStore()
    const { isEmptyLanding } = landing()
    expect(isEmptyLanding.value).toBe(true)

    history.isLoadingMessages = true
    expect(isEmptyLanding.value).toBe(false)

    history.isLoadingMessages = false
    history.messages = [{ id: 'u1', role: 'user', parts: [] } as unknown as Message]
    expect(isEmptyLanding.value).toBe(false)
  })

  it('asks for a provider when the chat has none, unless the free API starts on send', () => {
    signIn(now())
    config.setup.chatReady = false
    const { needsProviderSetup } = landing()
    expect(needsProviderSetup.value).toBe(true)

    startsOnSend.value = true
    expect(needsProviderSetup.value).toBe(false)
  })

  it('suggests the self-aware question to a new account that can write', () => {
    signIn(now())
    expect(landing().showSelfAwareEmptyHint.value).toBe(true)
    expect(landing({ canCompose: () => false }).showSelfAwareEmptyHint.value).toBe(false)
    expect(
      landing({ hasPinnedAssistant: () => true, starterPromptCount: () => 2 })
        .showSelfAwareEmptyHint.value
    ).toBe(false)

    useIncognitoStore().active = true
    expect(landing().showSelfAwareEmptyHint.value).toBe(false)
  })
})
