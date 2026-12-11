import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

/**
 * The widget chat summary belongs to every paid level.
 *
 * It was the one feature only Team and Business had, and its paywall asked
 * for a Team plan on a page that no longer sells one. The panel reads the
 * real auth store here, so the test holds the rule where it is decided:
 * every paid level, every level while billing is off, and an administrator.
 */

const billing = vi.hoisted(() => ({ enabled: true }))

vi.mock('@/services/api/httpClient', () => ({
  httpClient: vi.fn(),
  getApiBaseUrl: () => 'http://localhost:8000',
  refreshAccessToken: vi.fn().mockResolvedValue({ success: true }),
  getConfigSync: () => ({ realtime: { enabled: false, wsUrl: '' } }),
  beginAuthMutation: vi.fn(),
  endAuthMutation: vi.fn(),
  getInFlightRefresh: vi.fn().mockReturnValue(null),
  isAuthMutationInProgress: vi.fn().mockReturnValue(false),
  awaitAuthMutation: vi.fn().mockResolvedValue(undefined),
}))

vi.mock('@/stores/realtime', () => ({
  useRealtimeStore: () => ({ disconnect: vi.fn().mockResolvedValue(undefined) }),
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

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ reload: vi.fn().mockResolvedValue(undefined), billing }),
}))

vi.mock('@/services/api/widgetSessionsApi', () => ({
  getWidgetSummaries: vi.fn().mockResolvedValue({ summaries: [] }),
  analyzeWidgetSessions: vi.fn(),
}))

vi.mock('@/services/api/nativeServer', () => ({
  isPurchaseAllowed: () => true,
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn(), error: vi.fn() }),
}))

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn() }),
}))

vi.mock('@iconify/vue', () => ({
  Icon: { template: '<i />' },
}))

import WidgetSummaryPanel from '@/components/widgets/WidgetSummaryPanel.vue'
import { useAuthStore } from '@/stores/auth'

/** The button that starts an analysis: on the panel only once it is open. */
const GENERATE = 'Generate AI analysis'

async function mountPanelAs(level: string) {
  const auth = useAuthStore()
  auth.user = { id: 7, email: 'ada@example.com', level }
  const wrapper = mount(WidgetSummaryPanel, { props: { widgetId: 'wdg_test' } })
  await flushPromises()
  return wrapper
}

describe('WidgetSummaryPanel', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    billing.enabled = true
  })

  it.each(['EDU', 'CORE', 'PRO', 'LPRO', 'TEAM', 'BUSINESS', 'ADMIN'])(
    'opens for an account on %s',
    async (level) => {
      const wrapper = await mountPanelAs(level)

      expect(wrapper.find('[data-testid="summary-paywall"]').exists()).toBe(false)
      expect(wrapper.text()).toContain(GENERATE)
    }
  )

  it('asks a free account for a paid plan and names none', async () => {
    const wrapper = await mountPanelAs('NEW')

    const paywall = wrapper.get('[data-testid="summary-paywall"]')
    expect(paywall.text()).toContain('A paid plan is required')
    expect(paywall.text()).toContain('part of a paid plan')
    expect(paywall.text()).not.toMatch(/Team|Business|PRO/)
    expect(wrapper.text()).not.toContain(GENERATE)
  })

  it('opens for every account while billing is off', async () => {
    billing.enabled = false
    const wrapper = await mountPanelAs('NEW')

    expect(wrapper.find('[data-testid="summary-paywall"]').exists()).toBe(false)
  })
})
