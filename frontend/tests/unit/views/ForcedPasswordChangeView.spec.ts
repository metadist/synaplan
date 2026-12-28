import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

const { changePassword } = vi.hoisted(() => ({ changePassword: vi.fn() }))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ user: { email: 'admin@example.com' }, logout: vi.fn() }),
}))
vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ branding: { name: 'Synaplan' } }),
}))
vi.mock('@/composables/useBrandLogo', () => ({ useBrandLogo: () => ({ logoSrc: '' }) }))
vi.mock('@/composables/useTheme', () => ({ useTheme: () => ({ theme: { value: 'light' } }) }))
vi.mock('@/services/api', () => ({ profileApi: { changePassword } }))

import ForcedPasswordChangeView from '@/views/ForcedPasswordChangeView.vue'

describe('ForcedPasswordChangeView', () => {
  it('shows a broken password rule as a sentence and saves nothing', async () => {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/', component: { template: '<div />' } }],
    })
    const wrapper = mount(ForcedPasswordChangeView, { global: { plugins: [router] } })
    await wrapper.get('#current-password').setValue('initial')
    await wrapper.get('#new-password').setValue('ALLUPPERCASE1')
    await wrapper.get('#confirm-password').setValue('ALLUPPERCASE1')
    await wrapper.get('form').trigger('submit')

    expect(wrapper.text()).toContain('At least one lowercase letter required')
    expect(changePassword).not.toHaveBeenCalled()
  })
})
