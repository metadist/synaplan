import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import StorageQuotaWidget from '@/components/StorageQuotaWidget.vue'
import files from '@/i18n/locales/en/files.json'

const runtime = vi.hoisted(() => ({
  planLimits: false,
  level: 'NEW',
  billing: false,
  percentage: 0,
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({
    billing: {
      get enabled() {
        return runtime.billing
      },
      get planLimits() {
        return runtime.planLimits
      },
    },
  }),
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    isAdmin: false,
    get userLevel() {
      return runtime.level
    },
  }),
}))

vi.mock('@/services/api/nativeServer', () => ({
  isPurchaseAllowed: () => true,
}))

vi.mock('@/services/filesService', () => ({
  getStorageStats: vi.fn().mockImplementation(async () => ({
    user_level: runtime.level,
    storage: {
      usage_formatted: '0 B',
      limit_formatted: '0 B',
      remaining_formatted: '0 B',
      percentage: runtime.percentage,
      unlimited: false,
    },
  })),
}))

const i18n = createI18n({
  legacy: false,
  locale: 'en',
  missingWarn: false,
  fallbackWarn: false,
  messages: {
    en: {
      storage: {
        title: 'Storage Quota',
        plan: 'Plan',
        unlimited: 'Unlimited',
        plans: { NEW: 'Free' },
      },
      files: { refusal: { storage: files.files.refusal.storage } },
      admin: {
        users: {
          levelName: { NEW: 'New', EDU: 'EDU', PRO: 'PRO', LPRO: 'Legacy Pro', TEAM: 'Team' },
        },
      },
    },
  },
})

const mountWidget = async () => {
  const wrapper = mount(StorageQuotaWidget, {
    global: { plugins: [i18n], stubs: { Icon: true } },
  })
  await flushPromises()
  return wrapper
}

describe('StorageQuotaWidget without billing', () => {
  beforeEach(() => {
    Object.assign(runtime, { planLimits: false, level: 'NEW', billing: false, percentage: 0 })
  })

  it('shows unlimited storage while the plan limits are off', async () => {
    const wrapper = await mountWidget()

    expect(wrapper.text()).toContain('Unlimited')
  })

  it('shows the plan quota once the plan limits apply', async () => {
    runtime.planLimits = true
    const wrapper = await mountWidget()

    expect(wrapper.text()).not.toContain('Unlimited')
    expect(wrapper.text()).toContain('0 B / 0 B')
  })

  it.each([
    ['NEW', 'Free'],
    ['EDU', 'EDU'],
    ['LPRO', 'Legacy Pro'],
    ['TEAM', 'Team'],
  ])('names the plan of an account on %s "%s"', async (level, name) => {
    runtime.planLimits = true
    runtime.level = level
    const wrapper = await mountWidget()

    expect(wrapper.get('[data-testid="storage-plan-name"]').text()).toBe(name)
  })

  it.each([
    ['no plan is sold', false, 'NEW', files.files.refusal.storage.ask],
    ['a larger plan is for sale', true, 'NEW', files.files.refusal.storage.plan],
    ['the largest plan', true, 'BUSINESS', files.files.refusal.storage.only],
  ])('says a full storage as the upload does: %s', async (_case, billing, level, sentence) => {
    Object.assign(runtime, { planLimits: true, billing, level, percentage: 100 })
    const wrapper = await mountWidget()

    expect(wrapper.text()).toContain(sentence)
  })

  it('shows a level it has no name for as it is', async () => {
    runtime.planLimits = true
    runtime.level = 'GOLD'
    const wrapper = await mountWidget()

    expect(wrapper.get('[data-testid="storage-plan-name"]').text()).toBe('GOLD')
  })
})
