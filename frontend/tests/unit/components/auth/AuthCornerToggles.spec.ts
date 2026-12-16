import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const { replace, current, cycleLocale } = vi.hoisted(() => ({
  replace: vi.fn(),
  current: { route: { query: {} as Record<string, string> } },
  cycleLocale: vi.fn(),
}))

vi.mock('vue-router', () => ({
  useRoute: () => current.route,
  useRouter: () => ({ replace }),
}))

vi.mock('@/i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/i18n')>()),
  cycleLocale,
}))

import { i18n } from '@/i18n'
import AuthCornerToggles from '@/components/auth/AuthCornerToggles.vue'

describe('AuthCornerToggles', () => {
  beforeEach(() => {
    replace.mockReset()
    current.route = { query: {} }
    i18n.global.locale.value = 'en'
    // The next language, as the app steps through them: English is followed by Spanish.
    cycleLocale.mockReset().mockImplementation(async () => {
      i18n.global.locale.value = 'es'
      return true
    })
  })

  afterEach(() => {
    i18n.global.locale.value = 'en'
  })

  it('shows the language of the page and switches it', async () => {
    const corner = mount(AuthCornerToggles)
    const button = corner.get('[data-testid="btn-language-toggle"]')
    expect(button.text()).toBe('EN')
    expect(button.attributes('aria-label')).toBe('EN – Change language')

    await button.trigger('click')
    await flushPromises()

    expect(cycleLocale).toHaveBeenCalledOnce()
    expect(corner.get('[data-testid="btn-language-toggle"]').text()).toBe('ES')
    expect(replace).not.toHaveBeenCalled()
  })

  it('rewrites a language the link named, so a reload keeps the new one', async () => {
    current.route = { query: { plan: 'CORE', lang: 'en' } }
    const corner = mount(AuthCornerToggles)

    await corner.get('[data-testid="btn-language-toggle"]').trigger('click')
    await flushPromises()

    expect(replace).toHaveBeenCalledWith({ query: { plan: 'CORE', lang: 'es' } })
  })

  it('offers the appearance switch beside it', () => {
    const corner = mount(AuthCornerToggles)
    expect(corner.get('[data-testid="btn-theme-toggle"]').attributes('aria-label')).toBe(
      'Switch appearance'
    )
  })
})
