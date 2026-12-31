import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'

import ImpersonationBanner from '@/components/ImpersonationBanner.vue'
import { useAuthStore } from '@/stores/auth'

const successMock = vi.fn()
const errorMock = vi.fn()
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({
    success: successMock,
    error: errorMock,
    warning: vi.fn(),
    info: vi.fn(),
  }),
}))

const stopImpersonationMock = vi.fn()
vi.mock('@/services/api/impersonationApi', () => ({
  impersonationApi: {
    start: vi.fn(),
    stop: (...args: unknown[]) => stopImpersonationMock(...args),
  },
}))

const getConfigSync = vi.fn()

vi.mock('@/services/api/httpClient', () => ({
  getApiBaseUrl: () => 'http://localhost:8000',
  refreshAccessToken: vi.fn().mockResolvedValue(true),
  beginAuthMutation: vi.fn(),
  endAuthMutation: vi.fn(),
  getInFlightRefresh: vi.fn().mockReturnValue(null),
  getConfigSync: () => getConfigSync(),
  getConfig: () => Promise.resolve(getConfigSync()),
}))

vi.mock('@/services/authService', async () => {
  const { ref } = await import('vue')
  const userRef = ref<unknown>(null)
  const impersonatorRef = ref<unknown>(null)
  return {
    authService: {
      getUser: () => userRef,
      getImpersonator: () => impersonatorRef,
      adoptSwappedAccount: vi.fn(),
      getCurrentUser: vi.fn().mockResolvedValue(null),
      getSessionCheck: () => ({ value: 'signed-out' }),
      getInFlightRefresh: vi.fn().mockReturnValue(null),
      logout: vi.fn(),
    },
  }
})

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({
    reload: vi.fn().mockResolvedValue(undefined),
    billing: { enabled: false },
  }),
}))

// auth.ts dynamically imports chats + history stores on every principal
// swap (#999) to wipe user-scoped client state. The full modules pull in a
// lot of unrelated utilities; this banner spec only cares that the reset is
// invoked and does not throw, so we stub them out to keep the test fast and
// hermetic.
vi.mock('@/stores/chats', () => ({
  useChatsStore: () => ({ $reset: vi.fn() }),
}))
vi.mock('@/stores/history', () => ({
  useHistoryStore: () => ({ clear: vi.fn() }),
}))
vi.mock('@/services/api/chatApi', () => ({
  clearSseToken: vi.fn(),
  getInFlightRefresh: vi.fn().mockReturnValue(null),
}))
vi.mock('@/services/apiService', () => ({
  getInFlightRefresh: vi.fn().mockReturnValue(null),
}))
vi.mock('@/stores/userMemories', () => ({
  useMemoriesStore: () => ({ $reset: vi.fn() }),
}))
vi.mock('@/stores/userFeedback', () => ({
  useFeedbackStore: () => ({ $reset: vi.fn() }),
}))
vi.mock('@/stores/chatModelPick', () => ({
  useChatModelPickStore: () => ({ clear: vi.fn() }),
}))
// #1381: auth.ts tears the realtime client down and resubscribes mediaJobs on
// every principal swap. Stub both so the banner spec stays hermetic and fast.
vi.mock('@/stores/realtime', () => ({
  useRealtimeStore: () => ({ disconnect: vi.fn().mockResolvedValue(undefined) }),
}))
vi.mock('@/stores/mediaJobs', () => ({
  useMediaJobsStore: () => ({
    subscribe: vi.fn().mockResolvedValue(undefined),
    unsubscribe: vi.fn(),
  }),
}))

const buildRouter = () =>
  createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', name: 'home', component: { template: '<div />' } },
      { path: '/admin', name: 'admin', component: { template: '<div />' } },
      { path: '/admin/people', name: 'admin-people', component: { template: '<div />' } },
    ],
  })

// i18n is provided globally via `tests/unit/setup.ts` (which registers the
// real `@/i18n` plugin on `config.global.plugins`). All other specs in this
// suite rely on the same global setup — building a local stub here would
// duplicate that wiring and risk drifting from the real translation keys.
const mountBanner = async () => {
  const router = buildRouter()
  await router.push('/')
  await router.isReady()

  return mount(ImpersonationBanner, {
    global: {
      plugins: [router],
      stubs: { Icon: true },
    },
  })
}

describe('ImpersonationBanner', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    successMock.mockClear()
    errorMock.mockClear()
    getConfigSync.mockReset()
    getConfigSync.mockReturnValue({ features: {} })
    stopImpersonationMock.mockReset()
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('does not render when no impersonation is active', async () => {
    const wrapper = await mountBanner()
    expect(wrapper.find('[data-testid="banner-impersonation"]').exists()).toBe(false)
  })

  it('renders the impersonated user and the original admin when active', async () => {
    const store = useAuthStore()
    store.user = {
      id: 99,
      email: 'normal-user@example.com',
      level: 'PRO',
    }
    store.impersonator = {
      id: 1,
      email: 'admin@example.com',
      level: 'ADMIN',
    }

    const wrapper = await mountBanner()

    expect(wrapper.find('[data-testid="banner-impersonation"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="banner-impersonation-target"]').text()).toContain(
      'normal-user@example.com'
    )
    expect(wrapper.find('[data-testid="banner-impersonation-admin"]').text()).toContain(
      'admin@example.com'
    )
  })

  it('makes the page start below the pill while viewing, and only then', async () => {
    const root = document.documentElement.classList
    const store = useAuthStore()
    const wrapper = await mountBanner()
    expect(root.contains('synaplan-viewing-as')).toBe(false)

    store.user = { id: 99, email: 'normal-user@example.com', level: 'PRO' }
    store.impersonator = { id: 1, email: 'admin@example.com', level: 'ADMIN' }
    await flushPromises()
    expect(root.contains('synaplan-viewing-as')).toBe(true)

    store.impersonator = null
    await flushPromises()
    expect(root.contains('synaplan-viewing-as')).toBe(false)

    store.impersonator = { id: 1, email: 'admin@example.com', level: 'ADMIN' }
    await flushPromises()
    wrapper.unmount()
    expect(root.contains('synaplan-viewing-as')).toBe(false)
  })

  it('clicking Exit calls stopImpersonation and notifies on success', async () => {
    const store = useAuthStore()
    store.user = { id: 99, email: 'normal-user@example.com', level: 'PRO' }
    store.impersonator = { id: 1, email: 'admin@example.com', level: 'ADMIN' }

    stopImpersonationMock.mockResolvedValueOnce({
      success: true,
      data: { success: true, user: { id: 1, email: 'admin@example.com', level: 'ADMIN' } },
      status: 200,
    })

    const wrapper = await mountBanner()
    await wrapper.find('[data-testid="btn-impersonation-exit"]').trigger('click')
    // The awaited stop + resetUserScopedClientState (dynamic imports of real
    // stores) + refreshUser() chain takes as long as those modules take to
    // load, so wait for its end and not for one turn of the event loop.
    await vi.waitFor(() => expect(successMock).toHaveBeenCalledWith('Admin session restored.'))
    await flushPromises()

    expect(stopImpersonationMock).toHaveBeenCalledTimes(1)
    expect(wrapper.vm.$router.currentRoute.value.name).toBe('admin-people')
    expect(wrapper.vm.$router.currentRoute.value.path).toBe('/admin/people')
  })

  it('returns to People after Exit regardless of the IAM groups flag', async () => {
    getConfigSync.mockReturnValue({ features: { iamGroups: true } })
    const store = useAuthStore()
    store.user = { id: 99, email: 'normal-user@example.com', level: 'PRO' }
    store.impersonator = { id: 1, email: 'admin@example.com', level: 'ADMIN' }

    stopImpersonationMock.mockResolvedValueOnce({
      success: true,
      data: { success: true, user: { id: 1, email: 'admin@example.com', level: 'ADMIN' } },
      status: 200,
    })

    const wrapper = await mountBanner()
    await wrapper.find('[data-testid="btn-impersonation-exit"]').trigger('click')
    await vi.waitFor(() => expect(wrapper.vm.$router.currentRoute.value.name).toBe('admin-people'))

    expect(wrapper.vm.$router.currentRoute.value.path).toBe('/admin/people')
  })

  it('shows the server-supplied error when Exit fails', async () => {
    const store = useAuthStore()
    store.user = { id: 99, email: 'normal-user@example.com', level: 'PRO' }
    store.impersonator = { id: 1, email: 'admin@example.com', level: 'ADMIN' }

    stopImpersonationMock.mockResolvedValueOnce({
      success: false,
      error: 'Impersonation session expired. Please sign in again.',
      status: 403,
    })

    const wrapper = await mountBanner()
    await wrapper.find('[data-testid="btn-impersonation-exit"]').trigger('click')
    await flushPromises()

    expect(errorMock).toHaveBeenCalledWith('Impersonation session expired. Please sign in again.')
    expect(successMock).not.toHaveBeenCalled()
  })
})
