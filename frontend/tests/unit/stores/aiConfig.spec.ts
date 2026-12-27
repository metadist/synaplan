import { describe, it, expect, beforeEach, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { useAiConfigStore } from '@/stores/aiConfig'
import { useAuthStore } from '@/stores/auth'
import { configApi, type LockedChatModel, type ModelsResponse } from '@/services/api/configApi'
import { beginSessionTeardown, endSessionTeardown } from '@/services/sessionTeardown'

// Booting the chat asks for the model catalog from two places in the same tick
// (ChatView directly, the model-mix store via ensureLoaded). The backend
// serialises identical requests, so the duplicate came back seconds late and
// delayed everything ChatView awaits after it — the chat list, the first chat
// and with it the composer. These specs pin that a race shares one request.

vi.mock('@/services/api/configApi', () => ({
  configApi: {
    getModels: vi.fn(),
    getDefaultModels: vi.fn(),
  },
}))

const getModelsMock = vi.mocked(configApi.getModels)
const getDefaultsMock = vi.mocked(configApi.getDefaultModels)

const locked = (id: number): LockedChatModel => ({
  id,
  name: `Frontier ${id}`,
  service: 'OpenAI',
  providerId: `frontier-${id}`,
  availableOn: 'PRO',
  purchasable: true,
})

type SignedIn = ReturnType<typeof useAuthStore>['user']
const signIn = (id: number | null, level = 'EDU') => {
  useAuthStore().user = (id === null ? null : { id, level }) as SignedIn
}

describe('aiConfig store', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
  })

  describe('loadModels', () => {
    it('serves callers that race from a single request', async () => {
      const store = useAiConfigStore()
      let respond: (value: ModelsResponse) => void = () => {}
      getModelsMock.mockReturnValueOnce(
        new Promise<ModelsResponse>((resolve) => {
          respond = resolve
        })
      )

      const first = store.loadModels()
      const second = store.loadModels()
      respond({ success: true, models: { CHAT: [] }, providers: [] })
      await Promise.all([first, second])

      expect(getModelsMock).toHaveBeenCalledTimes(1)
      expect(store.models).toEqual({ CHAT: [] })
    })

    it('fetches again once the shared request has settled', async () => {
      const store = useAiConfigStore()
      getModelsMock.mockResolvedValue({ success: true, models: {}, providers: [] })

      await store.loadModels()
      await store.loadModels()

      expect(getModelsMock).toHaveBeenCalledTimes(2)
    })

    it('lets a later caller retry after a failed request', async () => {
      const store = useAiConfigStore()
      vi.spyOn(console, 'error').mockImplementation(() => {})
      getModelsMock.mockRejectedValueOnce(new Error('network'))
      getModelsMock.mockResolvedValueOnce({ success: true, models: { CHAT: [] }, providers: [] })

      await store.loadModels()
      await store.loadModels()

      expect(getModelsMock).toHaveBeenCalledTimes(2)
      expect(store.models).toEqual({ CHAT: [] })
      expect(store.loading).toBe(false)
    })
  })

  describe('locked models', () => {
    it('keeps the locked models of the answer, and none when the answer has none', async () => {
      const store = useAiConfigStore()
      getModelsMock.mockResolvedValueOnce({
        success: true,
        models: {},
        providers: [],
        lockedChat: [locked(1)],
      })
      await store.loadModels()
      expect(store.lockedChat).toEqual([locked(1)])

      getModelsMock.mockResolvedValueOnce({ success: true, models: {}, providers: [] })
      await store.loadModels()
      expect(store.lockedChat).toEqual([])
    })
  })

  describe('the plan of the account', () => {
    it('keeps the plan the defaults came with and drops it with the account', async () => {
      signIn(1)
      const store = useAiConfigStore()
      getDefaultsMock.mockResolvedValueOnce({
        success: true,
        defaults: { CHAT: 76 } as never,
        plan: { level: 'EDU', name: 'EDU' },
      })
      await store.loadDefaults()
      expect(store.plan).toEqual({ level: 'EDU', name: 'EDU' })

      getDefaultsMock.mockResolvedValueOnce({ success: true, defaults: {} as never })
      await store.loadDefaults()
      expect(store.plan).toBeNull()

      store.plan = { level: 'PRO', name: 'PRO' }
      store.reset()
      expect(store.plan).toBeNull()
    })
  })

  describe('another account', () => {
    beforeEach(() => {
      getDefaultsMock.mockResolvedValue({ success: true, defaults: {} as never })
    })

    it('asks again for the lists in use when another account signs in', async () => {
      signIn(1)
      const store = useAiConfigStore()
      getModelsMock.mockResolvedValueOnce({
        success: true,
        models: { CHAT: [] },
        providers: [],
        lockedChat: [locked(1)],
      })
      await store.loadModels()

      getModelsMock.mockResolvedValueOnce({
        success: true,
        models: { CHAT: [] },
        providers: [],
        lockedChat: [],
      })
      signIn(2)
      await flushPromises()

      expect(getModelsMock).toHaveBeenCalledTimes(2)
      expect(store.lockedChat).toEqual([])
    })

    it('drops an answer the account before asked for', async () => {
      signIn(1)
      const store = useAiConfigStore()
      let answerOld: (value: ModelsResponse) => void = () => {}
      getModelsMock.mockReturnValueOnce(
        new Promise<ModelsResponse>((resolve) => {
          answerOld = resolve
        })
      )
      const old = store.loadModels()

      getModelsMock.mockResolvedValueOnce({
        success: true,
        models: { CHAT: [] },
        providers: [],
        lockedChat: [locked(2)],
      })
      signIn(2)
      await flushPromises()
      answerOld({ success: true, models: { CHAT: [] }, providers: [], lockedChat: [locked(1)] })
      await old
      await flushPromises()

      expect(store.lockedChat).toEqual([locked(2)])
    })

    it('asks again when a purchase changes the level of the same account', async () => {
      signIn(1, 'EDU')
      const store = useAiConfigStore()
      getModelsMock.mockResolvedValueOnce({
        success: true,
        models: { CHAT: [] },
        providers: [],
        lockedChat: [locked(1)],
      })
      await store.loadModels()

      getModelsMock.mockResolvedValueOnce({
        success: true,
        models: { CHAT: [] },
        providers: [],
        lockedChat: [],
      })
      signIn(1, 'PRO')
      await flushPromises()

      expect(getModelsMock).toHaveBeenCalledTimes(2)
      expect(store.lockedChat).toEqual([])
    })

    it('keeps the lists when the same account is read again unchanged', async () => {
      signIn(1, 'EDU')
      const store = useAiConfigStore()
      getModelsMock.mockResolvedValueOnce({
        success: true,
        models: { CHAT: [] },
        providers: [],
        lockedChat: [locked(1)],
      })
      await store.loadModels()

      signIn(1, 'EDU')
      await flushPromises()

      expect(getModelsMock).toHaveBeenCalledTimes(1)
      expect(store.lockedChat).toEqual([locked(1)])
    })

    it('asks again at the next sign-in for the lists in use before a sign-out', async () => {
      signIn(1)
      const store = useAiConfigStore()
      getModelsMock.mockResolvedValueOnce({
        success: true,
        models: { CHAT: [] },
        providers: [],
        lockedChat: [locked(1)],
      })
      await store.loadModels()

      // A refresh of the account that failed once, or a sign-out in another tab.
      signIn(null)
      await flushPromises()
      getModelsMock.mockResolvedValueOnce({
        success: true,
        models: { CHAT: [] },
        providers: [],
        lockedChat: [locked(2)],
      })
      signIn(1)
      await flushPromises()

      expect(getModelsMock).toHaveBeenCalledTimes(2)
      expect(store.lockedChat).toEqual([locked(2)])
    })

    it('leaves the lists to the chat after a sign-out in this tab', async () => {
      signIn(1)
      const store = useAiConfigStore()
      getModelsMock.mockResolvedValueOnce({ success: true, models: { CHAT: [] }, providers: [] })
      await store.loadModels()

      beginSessionTeardown()
      try {
        signIn(null)
        await flushPromises()
      } finally {
        endSessionTeardown()
      }
      signIn(2)
      await flushPromises()

      expect(getModelsMock).toHaveBeenCalledTimes(1)
    })

    it('asks for nothing at a sign-in when no list was in use', async () => {
      signIn(1)
      useAiConfigStore()
      signIn(null)
      await flushPromises()
      signIn(2)
      await flushPromises()

      expect(getModelsMock).not.toHaveBeenCalled()
    })

    it('forgets the lists and asks for nothing when the account signs out', async () => {
      signIn(1)
      const store = useAiConfigStore()
      getModelsMock.mockResolvedValueOnce({
        success: true,
        models: { CHAT: [] },
        providers: [],
        lockedChat: [locked(1)],
      })
      await store.loadModels()

      signIn(null)
      await flushPromises()

      expect(getModelsMock).toHaveBeenCalledTimes(1)
      expect(store.models).toEqual({})
      expect(store.lockedChat).toEqual([])
    })
  })
})
