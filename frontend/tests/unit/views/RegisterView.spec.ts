import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'

const config = {
  auth: { registrationEnabled: true, registrationMode: 'open', signupPaused: false },
  branding: {
    name: 'Synaplan',
    homepageUrl: 'https://synaplan.com',
    termsUrl: 'https://synaplan.com/terms',
    privacyUrl: 'https://synaplan.com/privacy',
    showPoweredBy: false,
  },
  billing: { enabled: false },
  appBaseUrl: '',
}

const loadSocialProviders = vi.fn()
const loadAdmissionPlans = vi.fn(async () => undefined)

vi.mock('@/stores/config', () => ({ useConfigStore: () => config }))
vi.mock('@/services/api/nativeRuntime', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/api/nativeRuntime')>()
  return {
    ...actual,
    isNativeApp: () => false,
    getNativePlatform: () => 'web',
  }
})
vi.mock('@/services/api/nativeServer', () => ({
  isNativeServerControlAvailable: () => false,
  openNativeServerOverlay: vi.fn(),
}))
vi.mock('@/composables/useSignupChallenge', () => ({
  useSignupChallenge: () => ({ getToken: vi.fn(async () => ''), isEnabled: false, provider: null }),
}))
vi.mock('@/composables/useAuth', () => ({
  useAuth: () => ({
    register: vi.fn(),
    error: { value: '' },
    errorCode: { value: null },
    loading: { value: false },
    clearError: vi.fn(),
  }),
}))
vi.mock('@/composables/useSocialAuth', () => ({
  useSocialAuth: () => ({
    providers: { value: [] },
    loadProviders: loadSocialProviders,
    signInWith: vi.fn(),
    error: { value: '' },
  }),
}))
vi.mock('@/composables/useRegisterAdmission', () => ({
  useRegisterAdmission: () => ({
    admissionMode: { value: false },
    admissionChoice: { value: null },
    admissionPlans: { value: [] },
    showIdentity: { value: true },
    initialPlan: { value: null },
    admissionChoiceLabel: { value: '' },
    onAdmissionContinue: vi.fn(),
    loadAdmissionPlans,
  }),
}))
vi.mock('@/composables/useTheme', () => ({
  useTheme: () => ({ isDark: { value: false }, cycleTheme: vi.fn() }),
}))
vi.mock('@/composables/useBrandLogo', () => ({
  useBrandLogo: () => ({ logoSrc: '', iconSrc: '' }),
}))

import RegisterView from '@/views/RegisterView.vue'
import { i18n } from '@/i18n'

async function mountView() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { template: '<div />' } },
      { path: '/login', name: 'login', component: { template: '<div />' } },
      { path: '/register', name: 'register', component: { template: '<div />' } },
    ],
  })
  await router.push('/register')
  await router.isReady()
  return mount(RegisterView, {
    global: {
      plugins: [router],
      stubs: { Icon: true },
    },
  })
}

describe('RegisterView address', () => {
  it('asks for a valid address in a sentence of the interface language', async () => {
    setActivePinia(createPinia())
    const wrapper = await mountView()
    await wrapper.get('[data-testid="input-email"]').setValue('abc')
    await wrapper.get('[data-testid="form-register"]').trigger('submit')
    await flushPromises()

    expect(wrapper.text()).toContain('Enter a valid email address.')
  })
})

describe('RegisterView terms', () => {
  it.each([
    ['en', 'By signing up, you agree to our Terms of service and Privacy policy.'],
    [
      'de',
      'Mit der Registrierung stimmst du unseren Nutzungsbedingungen und Datenschutzrichtlinien zu.',
    ],
  ])('names both documents in one whole sentence in %s', async (locale, sentence) => {
    setActivePinia(createPinia())
    i18n.global.locale.value = locale as typeof i18n.global.locale.value
    try {
      const terms = (await mountView()).get('[data-testid="text-terms-agree"]')

      expect(terms.text().replace(/\s+/g, ' ')).toBe(sentence)
      expect(terms.findAll('a').map((link) => link.attributes('href'))).toEqual([
        config.branding.termsUrl,
        config.branding.privacyUrl,
      ])
    } finally {
      i18n.global.locale.value = 'en'
    }
  })
})

describe('RegisterView password rules', () => {
  it('shows a broken rule as a sentence', async () => {
    setActivePinia(createPinia())
    const wrapper = await mountView()
    await wrapper.get('[data-testid="input-email"]').setValue('new@example.com')
    await wrapper.get('[data-testid="input-password"]').setValue('alllowercase1')
    await wrapper.get('[data-testid="form-register"]').trigger('submit')
    await flushPromises()

    expect(wrapper.text()).toContain('At least one uppercase letter required')
  })
})

describe('RegisterView closed and paused states', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    config.auth.registrationEnabled = true
    config.auth.signupPaused = false
    loadSocialProviders.mockClear()
    loadAdmissionPlans.mockClear()
  })

  it('shows the registration form when self-sign-up is open', async () => {
    const wrapper = await mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="form-register"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="register-closed"]').exists()).toBe(false)
    expect(loadSocialProviders).toHaveBeenCalledOnce()
  })

  it('shows the closed panel without fetching providers when registration is disabled', async () => {
    config.auth.registrationEnabled = false
    const wrapper = await mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="register-closed"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="form-register"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="register-closed"]').text()).toContain(
      'Registration is turned off.'
    )
    expect(loadSocialProviders).not.toHaveBeenCalled()
    expect(loadAdmissionPlans).not.toHaveBeenCalled()
  })

  it('shows the paused message when registration is enabled but paused', async () => {
    config.auth.registrationEnabled = true
    config.auth.signupPaused = true
    const wrapper = await mountView()
    await flushPromises()

    expect(wrapper.find('[data-testid="register-closed"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="form-register"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="register-closed"]').text()).toContain(
      'Sign-up is paused for a short while.'
    )
    expect(loadSocialProviders).not.toHaveBeenCalled()
  })
})
