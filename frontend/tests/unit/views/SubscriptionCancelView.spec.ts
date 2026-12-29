/**
 * The page a person lands on when they leave the payment page without
 * paying. It was English for everyone; it now reads in the person's
 * language and says that nothing was charged.
 */
import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import SubscriptionCancelView from '@/views/SubscriptionCancelView.vue'
import { i18n } from '@/i18n'

const router = vi.hoisted(() => ({ push: vi.fn() }))

vi.mock('vue-router', () => ({ useRouter: () => router }))

function mountView() {
  return mount(SubscriptionCancelView, {
    global: { stubs: { MainLayout: { template: '<div><slot /></div>' }, Icon: true } },
  })
}

describe('SubscriptionCancelView', () => {
  afterEach(() => {
    i18n.global.locale.value = 'en'
    router.push.mockClear()
  })

  it('says that nothing was charged and leads back to the plans', async () => {
    const view = mountView()

    expect(view.get('h1').text()).toBe('Payment cancelled')
    expect(view.text()).toContain('No charges were made.')

    await view.get('[data-testid="btn-cancel-back-to-plans"]').trigger('click')
    expect(router.push).toHaveBeenCalledWith('/subscription')
  })

  it.each(['de', 'es', 'fr', 'tr'] as const)('reads in %s, not in English', (locale) => {
    i18n.global.locale.value = locale

    const view = mountView()

    expect(view.get('h1').text()).not.toBe('Payment cancelled')
    expect(view.text()).not.toContain('Payment Canceled')
    expect(view.text()).not.toContain('Back to Home')
  })
})
