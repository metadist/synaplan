import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import { mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { useIncognitoTab } from '@/composables/useIncognitoTab'
import { useIncognitoStore } from '@/stores/incognito'
import { useHistoryStore, type Message } from '@/stores/history'
import { useChatRunsStore } from '@/stores/chatRuns'

vi.mock('@/services/api/httpClient', () => ({
  ApiError: class extends Error {},
  httpClient: vi.fn().mockResolvedValue({}),
}))

const api = vi.hoisted(() => ({
  touchIncognitoSession: vi.fn().mockResolvedValue(undefined),
  resumeIncognitoSession: vi.fn(),
  fetchIncognitoRun: vi.fn(),
  fetchIncognitoRunEvents: vi.fn().mockResolvedValue({ events: [], next: 0 }),
  stopIncognitoRun: vi.fn(),
  answerIncognitoRun: vi.fn(),
  continueIncognitoRun: vi.fn(),
  leaveIncognitoSession: vi.fn().mockResolvedValue(undefined),
  leaveIncognitoSessionLater: vi.fn(),
}))
vi.mock('@/services/api/incognitoApi', () => api)

const SECRET = 'R'.repeat(43)
const LOST = '01M9CQHZ8TTZT4GDPKQEQMQR80'

function runView(): object {
  return {
    id: LOST,
    chatId: null,
    messageId: null,
    status: 'running',
    waitReason: null,
    reason: null,
    steps: 1,
    startedAt: 1_800_000_000,
    finishedAt: null,
    continuable: false,
    questions: null,
    answer: null,
    files: [],
  }
}

/** What the tab kept when the reload cut the answer's stream before it named its run. */
function keptBeforeReload(): void {
  sessionStorage.setItem(
    STORAGE_KEY,
    JSON.stringify({
      secret: SECRET,
      useSavedContext: true,
      files: [],
      transcript: [
        { id: 'q-1', role: 'user', parts: [{ type: 'text', content: 'Weather?' }], timestamp: 1 },
        { id: 'a-1', role: 'assistant', parts: [], timestamp: 2 },
      ],
      runs: {},
    })
  )
}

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

  function mounted(): ReturnType<typeof useIncognitoTab> {
    let tab: ReturnType<typeof useIncognitoTab> | null = null
    wrapper = mount(
      defineComponent({
        setup() {
          tab = useIncognitoTab()
          return () => h('div')
        },
      })
    )
    return tab!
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

  it('a reload finds the run of the answer it cut before the run was named', async () => {
    keptBeforeReload()
    api.resumeIncognitoSession.mockResolvedValue([LOST])
    api.fetchIncognitoRun.mockResolvedValue(runView())
    const tab = mounted()

    expect(await tab.restore()).toBe(true)
    await vi.advanceTimersByTimeAsync(0)

    expect(useChatRunsStore().incognitoOfMessages()['a-1']).toBe(LOST)
    expect(useHistoryStore().messages[1].errorReason).toBeUndefined()
    expect(useHistoryStore().messages[1].isStreaming).toBe(false)
  })

  it('a reload waits for the run the server starts a moment later', async () => {
    keptBeforeReload()
    api.resumeIncognitoSession.mockResolvedValueOnce([]).mockResolvedValue([LOST])
    api.fetchIncognitoRun.mockResolvedValue(runView())
    const tab = mounted()

    expect(await tab.restore()).toBe(true)
    await vi.advanceTimersByTimeAsync(0)
    // Still working: the run is not there yet.
    expect(useHistoryStore().messages[1].isStreaming).toBe(true)

    await vi.advanceTimersByTimeAsync(1500)

    expect(useChatRunsStore().incognitoOfMessages()['a-1']).toBe(LOST)
    expect(useHistoryStore().messages[1].isStreaming).toBe(false)
    expect(useHistoryStore().messages[1].errorReason).toBeUndefined()
  })

  it('a reload that cut an answer before any run started says the answer did not finish', async () => {
    keptBeforeReload()
    api.resumeIncognitoSession.mockResolvedValue([])
    const tab = mounted()

    expect(await tab.restore()).toBe(true)
    await vi.advanceTimersByTimeAsync(30_000)
    expect(useHistoryStore().messages[1].errorReason).toBeUndefined()
    await vi.advanceTimersByTimeAsync(31_000)

    const last = useHistoryStore().messages[1]
    expect(last.errorReason).toBe('unknown')
    expect(last.canRetryModel).toBe(true)
    expect(last.parts[0].content).not.toBe('')
  })
})
