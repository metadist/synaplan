import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { Component } from 'vue'
import { i18n } from '@/i18n'

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ branding: { name: 'Synaplan' } }),
}))
vi.mock('@/composables/useBrandLogo', () => ({ useBrandLogo: () => ({ logoSrc: '' }) }))
vi.mock('@/composables/useTheme', () => ({ useTheme: () => ({ isDark: { value: false } }) }))

const verifyEmail = vi.fn()
const resetPassword = vi.fn()

vi.mock('@/services/api', () => ({
  authApi: {
    verifyEmail: (...args: unknown[]) => verifyEmail(...args),
    resetPassword: (...args: unknown[]) => resetPassword(...args),
  },
}))

import ResetPasswordView from '@/views/ResetPasswordView.vue'
import VerifyEmailCallbackView from '@/views/VerifyEmailCallbackView.vue'
import { ApiError } from '@/services/api/httpClient'

/**
 * The two pages a link in a mail opens. The reader comes from a mail in their
 * own language, so no state may fall back to English, and the English error
 * text of the server never reaches the page.
 */
const TRANSLATIONS = ['de', 'es', 'fr', 'tr'] as const

const deadLink = () => new ApiError(400, 'Invalid or expired token')
const outage = () => new ApiError(503, 'Service unavailable')
const suspended = () => new ApiError(403, 'This account is suspended.', 'ACCOUNT_SUSPENDED')

async function open(view: Component, url: string): Promise<VueWrapper> {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/login', component: { template: '<div />' } },
      { path: '/:rest(.*)', component: { template: '<div />' } },
    ],
  })
  await router.push(url)
  const wrapper = mount(view, { global: { plugins: [router] } })
  await flushPromises()
  return wrapper
}

async function sendPassword(password: string, repeated = password): Promise<VueWrapper> {
  const wrapper = await open(ResetPasswordView, '/reset-password?token=abc')
  await wrapper.get('[data-testid="input-new-password"]').setValue(password)
  await wrapper.get('[data-testid="input-confirm-password"]').setValue(repeated)
  await wrapper.get('[data-testid="form-reset-password"]').trigger('submit')
  await flushPromises()
  return wrapper
}

/** Every text a person can read on the page, placeholders included. */
function readable(wrapper: VueWrapper): string[] {
  const texts: string[] = []
  const walker = document.createTreeWalker(wrapper.element, NodeFilter.SHOW_TEXT)
  while (walker.nextNode()) texts.push(walker.currentNode.textContent ?? '')
  for (const input of wrapper.findAll('input')) texts.push(input.attributes('placeholder') ?? '')
  return texts.map((text) => text.trim()).filter((text) => text !== '')
}

const STATES: Record<string, () => Promise<VueWrapper>> = {
  'confirmation: waiting': () => {
    verifyEmail.mockReturnValue(new Promise(() => {}))
    return open(VerifyEmailCallbackView, '/verify-email-callback?token=abc')
  },
  'confirmation: done': () => {
    verifyEmail.mockResolvedValue({ success: true })
    return open(VerifyEmailCallbackView, '/verify-email-callback?token=abc')
  },
  'confirmation: dead link': () => {
    verifyEmail.mockRejectedValue(deadLink())
    return open(VerifyEmailCallbackView, '/verify-email-callback?token=abc')
  },
  'confirmation: no token': () => open(VerifyEmailCallbackView, '/verify-email-callback'),
  'confirmation: outage': () => {
    verifyEmail.mockRejectedValue(outage())
    return open(VerifyEmailCallbackView, '/verify-email-callback?token=abc')
  },
  'new password: form': () => open(ResetPasswordView, '/reset-password?token=abc'),
  'new password: no token': () => open(ResetPasswordView, '/reset-password'),
  'new password: too weak': () => sendPassword('-'),
  'new password: not the same twice': () => sendPassword('Correct1horse', 'Correct2horse'),
  'new password: saving': () => {
    resetPassword.mockReturnValue(new Promise(() => {}))
    return sendPassword('Correct1horse')
  },
  'new password: saved': () => {
    resetPassword.mockResolvedValue({ success: true })
    return sendPassword('Correct1horse')
  },
  'new password: dead link': () => {
    resetPassword.mockRejectedValue(deadLink())
    return sendPassword('Correct1horse')
  },
  'new password: outage': () => {
    resetPassword.mockRejectedValue(outage())
    return sendPassword('Correct1horse')
  },
  'new password: suspended account': () => {
    resetPassword.mockRejectedValue(suspended())
    return sendPassword('Correct1horse')
  },
}

describe('the pages behind the links in a mail', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.spyOn(console, 'error').mockImplementation(() => {})
    verifyEmail.mockReset()
    resetPassword.mockReset()
  })

  afterEach(() => {
    i18n.global.locale.value = 'en'
    vi.restoreAllMocks()
    vi.useRealTimers()
  })

  describe.each(Object.keys(STATES))('%s', (state) => {
    it.each(TRANSLATIONS)('shares no text with the English page in %s', async (locale) => {
      i18n.global.locale.value = 'en'
      const english = readable(await STATES[state]())
      i18n.global.locale.value = locale
      const translated = readable(await STATES[state]())

      expect(english.length).toBeGreaterThan(0)
      expect(translated).toHaveLength(english.length)
      expect(translated.filter((text) => english.includes(text))).toEqual([])
    })

    it('shows no raw key', async () => {
      const texts = readable(await STATES[state]())

      expect(texts.filter((text) => /\b[a-z]+\.[a-z]\w*\.?\w*$/i.test(text))).toEqual([])
    })
  })

  it('says that a used link is dead, and that an outage left it alive', async () => {
    for (const state of ['confirmation: dead link', 'confirmation: no token']) {
      const dead = (await STATES[state]()).get('[data-testid="state-error"]').text()
      expect(dead).toContain('This link does not work')
      expect(dead).toContain('was already used')
      // A second click on a used link: the address is confirmed.
      expect(dead).not.toContain('Email not confirmed')
    }

    const alive = await STATES['confirmation: outage']()
    expect(alive.get('[data-testid="state-error"]').text()).toContain('Email not confirmed')
    expect(alive.get('[data-testid="state-error"]').text()).toContain('The link still works')
  })

  it('asks for a new password only until one is saved', async () => {
    const question = 'Enter your new password'

    expect(readable(await STATES['new password: form']())).toContain(question)
    expect(readable(await STATES['new password: saved']())).not.toContain(question)
  })

  it.each(['new password: no token', 'new password: dead link', 'new password: saved'])(
    'leads to the sign-in page: %s',
    async (state) => {
      const links = (await STATES[state]()).findAll('a').map((link) => link.attributes('href'))

      expect(links).toEqual(['/login'])
    }
  )

  it('goes on to the sign-in page by itself once a new password is saved', async () => {
    const push = vi.spyOn((await STATES['new password: saved']()).vm.$router, 'push')

    await vi.advanceTimersByTimeAsync(3000)

    expect(push).toHaveBeenCalledExactlyOnceWith('/login')
  })

  it.each([
    ['after the password was saved', true],
    ['while the password is being saved', false],
  ])('stays where a person went %s', async (_when, savedFirst) => {
    let save = (): void => {}
    resetPassword.mockReturnValue(new Promise((resolve) => (save = () => resolve({}))))
    const page = await sendPassword('Correct1horse')
    const push = vi.spyOn(page.vm.$router, 'push')

    if (savedFirst) save()
    await flushPromises()
    page.unmount()
    save()
    await vi.advanceTimersByTimeAsync(3000)

    expect(push).not.toHaveBeenCalled()
  })

  it('names the reason a new password was not saved', async () => {
    const alert = async (state: string) =>
      (await STATES[state]()).get('[data-testid="alert-reset-error"]').text()

    expect(await alert('new password: dead link')).toContain('was already used')
    expect(await alert('new password: no token')).toContain('This link is incomplete')
    expect(await alert('new password: outage')).toContain('Try again in a few minutes')
    expect(await alert('new password: suspended account')).toContain('has been suspended')
  })
})
