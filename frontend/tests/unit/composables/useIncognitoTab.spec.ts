import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import { mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { useIncognitoTab } from '@/composables/useIncognitoTab'
import { useIncognitoStore } from '@/stores/incognito'
import { useHistoryStore, type Message } from '@/stores/history'

vi.mock('@/services/api/httpClient', () => ({
  ApiError: class extends Error {},
  httpClient: vi.fn().mockResolvedValue({}),
}))

vi.mock('@/services/api/incognitoApi', () => ({
  touchIncognitoSession: vi.fn().mockResolvedValue(undefined),
  leaveIncognitoSession: vi.fn().mockResolvedValue(undefined),
  leaveIncognitoSessionLater: vi.fn(),
}))

const STORAGE_KEY = 'synaplan.incognito'

function answer(): Message {
  return {
    id: 'a-1',
    role: 'assistant',
    type: 'text',
    parts: [{ type: 'text', content: 'Hello.' }],
    timestamp: new Date(1_000),
    isStreaming: true,
    providerMessages: [{ role: 'you', text: 'The whole chat, again.' }],
    providerMessagesTruncated: false,
  } as Message
}

describe('useIncognitoTab', () => {
  let wrapper: VueWrapper | null = null

  beforeEach(() => {
    setActivePinia(createPinia())
    sessionStorage.clear()
    vi.useFakeTimers()
  })

  afterEach(async () => {
    const incognito = useIncognitoStore()
    if (incognito.active) await incognito.endSession()
    wrapper?.unmount()
    wrapper = null
    vi.useRealTimers()
  })

  function mounted(): void {
    wrapper = mount(
      defineComponent({
        setup() {
          useIncognitoTab()
          return () => h('div')
        },
      })
    )
  }

  it('keeps the answer for a reload without what the model was sent', async () => {
    mounted()
    useIncognitoStore().startSession()
    useHistoryStore().messages = [answer()]
    await nextTick()
    await vi.advanceTimersByTimeAsync(500)

    const saved = JSON.parse(sessionStorage.getItem(STORAGE_KEY) ?? '{}')
    const kept = saved.transcript[0]
    expect(kept.parts[0].content).toBe('Hello.')
    expect(kept.timestamp).toBe(1_000)
    expect(kept.isStreaming).toBe(false)
    expect(kept).not.toHaveProperty('providerMessages')
    expect(kept).not.toHaveProperty('providerMessagesTruncated')
    // The page itself still shows it.
    expect(useHistoryStore().messages[0].providerMessages).toHaveLength(1)
  })
})
