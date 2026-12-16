import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { i18n } from '@/i18n/instance'

const getPlans = vi.hoisted(() => vi.fn())

vi.mock('vue-router', () => ({
  useRoute: () => ({ query: {} }),
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ auth: { registrationMode: 'admission' } }),
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ user: null }),
}))

vi.mock('@/services/api/nativeRuntime', () => ({
  isNativeApp: () => false,
}))

vi.mock('@/services/api/subscriptionApi', () => ({
  subscriptionApi: { getPlans },
}))

import { useRegisterAdmission } from '@/composables/useRegisterAdmission'

describe('useRegisterAdmission', () => {
  it('writes the plan cards again when the language of the page changes', async () => {
    getPlans.mockResolvedValue({
      stripeConfigured: true,
      plans: [
        {
          id: 'EDU',
          name: 'EDU',
          seat: true,
          price: 10,
          currency: 'EUR',
          includedBudget: 3,
          modelClasses: ['basic'],
          features: [],
        },
      ],
    })
    let admission: ReturnType<typeof useRegisterAdmission> | undefined
    mount(
      defineComponent({
        setup() {
          admission = useRegisterAdmission()
          return () => h('div')
        },
      })
    )
    await admission?.loadAdmissionPlans()
    await flushPromises()
    expect(admission?.admissionPlans.value[0]?.price).toContain('/ month')

    i18n.global.locale.value = 'de'
    await nextTick()

    try {
      expect(admission?.admissionPlans.value[0]?.price).toContain('/ Monat')
      expect(admission?.admissionPlans.value[0]?.lines[1]).toBe(
        i18n.global.t('subscription.features.everydayModels')
      )
    } finally {
      i18n.global.locale.value = 'en'
    }
  })
})
