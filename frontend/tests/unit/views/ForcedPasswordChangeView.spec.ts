import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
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
import { ApiError } from '@/services/api/httpClient'
import { i18n } from '@/i18n'

async function save(password: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/', component: { template: '<div />' } }],
  })
  const wrapper = mount(ForcedPasswordChangeView, { global: { plugins: [router] } })
  await wrapper.get('#current-password').setValue('initial')
  await wrapper.get('#new-password').setValue(password)
  await wrapper.get('#confirm-password').setValue(password)
  await wrapper.get('form').trigger('submit')
  await flushPromises()
  return wrapper
}

describe('ForcedPasswordChangeView', () => {
  afterEach(() => {
    i18n.global.locale.value = 'en'
    changePassword.mockReset()
  })

  it('shows a broken password rule as a sentence and saves nothing', async () => {
    const wrapper = await save('ALLUPPERCASE1')

    expect(wrapper.text()).toContain('At least one lowercase letter required')
    expect(changePassword).not.toHaveBeenCalled()
  })

  it('takes a broken rule back as soon as the password follows it', async () => {
    const wrapper = await save('ALLUPPERCASE1')
    const field = wrapper.get('#new-password')
    expect(field.attributes('aria-invalid')).toBe('true')

    await field.setValue('ALLUPPERCASE1a')

    expect(field.attributes('aria-invalid')).toBe('false')
    expect(wrapper.text()).not.toContain('At least one lowercase letter required')
  })

  it.each([
    [
      'a wrong initial password',
      new ApiError(403, 'Current password is incorrect', 'Current password is incorrect'),
      'Das Erstpasswort ist falsch.',
    ],
    [
      'a suspended account',
      new ApiError(403, 'This account is suspended.', 'ACCOUNT_SUSPENDED'),
      'Dieses Konto wurde gesperrt.',
    ],
    [
      'an account the organisation manages',
      new ApiError(403, 'This account is managed by your organization.'),
      'Passwortänderung fehlgeschlagen',
    ],
    [
      'a busy server',
      new ApiError(503, 'server_busy', 'server_busy'),
      'Synaplan ist gerade ausgelastet.',
    ],
    ['an outage', new ApiError(503, 'Service unavailable'), 'Passwortänderung fehlgeschlagen'],
    ['a lost connection', new TypeError('Failed to fetch'), 'Passwortänderung fehlgeschlagen'],
  ])('answers %s in the interface language', async (_case, failure, sentence) => {
    i18n.global.locale.value = 'de'
    changePassword.mockRejectedValue(failure)

    const alert = (await save('Correct1horse')).get('[data-testid="alert-change-error"]')

    expect(alert.text()).toContain(sentence)
    expect(alert.text()).not.toContain(failure.message)
  })
})
