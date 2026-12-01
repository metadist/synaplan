import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createI18n } from 'vue-i18n'
import AdminView from '@/views/AdminView.vue'

/**
 * The Usage tab writes `?tab=usage` into the address, so a reload or a shared
 * link opens it directly. Its numbers load then too, not only after a click.
 */

const getOverview = vi.hoisted(() => vi.fn())
const getRegistrationAnalytics = vi.hoisted(() => vi.fn())
const getUsageStats = vi.hoisted(() => vi.fn())
vi.mock('@/services/api/adminApi', () => ({
  adminApi: { getOverview, getRegistrationAnalytics, getUsageStats },
}))
vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ billing: { enabled: false }, voiceLive: { enabled: false } }),
}))
vi.mock('@/composables/useDateFormat', () => ({
  useDateFormat: () => ({ formatDateTime: (date: Date) => date.toISOString() }),
}))
vi.mock('@/services/api/nativeRuntime', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/nativeRuntime')>()),
  isNativeApp: () => false,
}))

const usageStats = {
  period: 'week',
  total_requests: 1265,
  total_tokens: 2090585,
  total_cost: 10.985429,
  avg_latency: 169.75,
  byAction: {},
  byProvider: {},
  byModel: {},
  topUsers: [],
}

async function openAdmin(path: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/admin', component: AdminView }],
  })
  await router.push(path)
  await router.isReady()
  const i18n = createI18n({
    legacy: false,
    locale: 'en',
    messages: { en: {} },
    missingWarn: false,
    fallbackWarn: false,
  })
  const wrapper = mount(AdminView, {
    global: {
      plugins: [router, i18n],
      stubs: {
        MainLayout: { template: '<div><slot /></div>' },
        PageHeader: true,
        AdminAttentionPanel: true,
        RegistrationChart: true,
        UsageChart: true,
        AdminLiveVoicePanel: true,
        Icon: true,
      },
    },
  })
  await flushPromises()

  return wrapper
}

describe('AdminView', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    getOverview.mockResolvedValue({ totalUsers: 0, usersByLevel: {}, recentUsers: [] })
    getRegistrationAnalytics.mockResolvedValue({ timeline: [], byProvider: {}, byType: {} })
    getUsageStats.mockResolvedValue(usageStats)
  })

  it('shows the usage numbers when the page opens on the Usage tab', async () => {
    const wrapper = await openAdmin('/admin?tab=usage')

    expect(getUsageStats).toHaveBeenCalledWith('week')
    const section = wrapper.get('[data-testid="section-usage"]').text()
    expect(section).toContain((1265).toLocaleString())
    expect(section).toContain('$10.99')
    expect(section).toContain('170ms')
  })
})
