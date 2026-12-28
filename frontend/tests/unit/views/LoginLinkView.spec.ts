/**
 * An emailed sign-in link opens a session in whatever browser it is clicked
 * in: one that never signed in, or one that wrote down "nobody is signed in
 * here" at the last sign-out. The session check asks the server only when the
 * browser's hint allows it, so the view has to set the hint before it asks.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { clearSessionHint, hasSessionHint, sessionRuledOut } from '@/services/sessionHint'

const consumeEmailSignInLink = vi.fn()
const refreshUser = vi.fn()
const reloadConfig = vi.fn()

const USER = { id: 7, email: 'person@example.test', level: 'PRO' }

vi.mock('@/services/api/emailLinkApi', () => ({
  consumeEmailSignInLink: (token: string) => consumeEmailSignInLink(token),
}))
vi.mock('@/services/resetPrincipalClientState', () => ({
  resetPrincipalClientState: vi.fn(async () => undefined),
}))
const sessionCheck = vi.hoisted(() => ({ value: 'signed-out' as string }))

vi.mock('@/services/authService', () => ({
  authService: {
    // As the real check: without the hint nobody is asked, and nobody is found.
    getCurrentUser: vi.fn(async () => (hasSessionHint() ? USER : null)),
    getSessionCheck: () => sessionCheck,
  },
}))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ refreshUser }) }))
vi.mock('@/stores/config', () => ({ useConfigStore: () => ({ reload: reloadConfig }) }))

import LoginLinkView from '@/views/LoginLinkView.vue'

async function openLink(path: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { template: '<div />' } },
      { path: '/login', component: { template: '<div />' } },
      { path: '/login/link', component: LoginLinkView },
      { path: '/reconnect', name: 'reconnect', component: { template: '<div />' } },
    ],
  })
  await router.push(path)
  await router.isReady()
  const wrapper = mount(LoginLinkView, { global: { plugins: [router] } })
  await flushPromises()
  return wrapper
}

describe('LoginLinkView', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    localStorage.clear()
    sessionCheck.value = 'signed-out'
    consumeEmailSignInLink.mockResolvedValue({ success: true })
  })

  it('signs the person in on a browser that had written down "nobody is signed in"', async () => {
    clearSessionHint()
    expect(sessionRuledOut()).toBe(true)

    const wrapper = await openLink('/login/link?token=link-token-for-the-test')

    expect(consumeEmailSignInLink).toHaveBeenCalledWith('link-token-for-the-test')
    expect(wrapper.find('[data-testid="text-ready"]').exists()).toBe(true)
    expect(hasSessionHint()).toBe(true)
    expect(refreshUser).toHaveBeenCalledTimes(1)
    expect(reloadConfig).toHaveBeenCalledTimes(1)
  })

  it('does not call the link invalid when the session check cannot reach the server', async () => {
    const { authService } = await import('@/services/authService')
    vi.mocked(authService.getCurrentUser).mockImplementation(async () => {
      sessionCheck.value = 'unreachable'
      return null
    })

    const wrapper = await openLink('/login/link?token=link-token-for-the-test')

    expect(wrapper.find('[data-testid="text-invalid"]').exists()).toBe(false)
    expect(wrapper.vm.$route.name).toBe('reconnect')
  })

  it('says so when the server refuses the link, and leaves the browser as it was', async () => {
    clearSessionHint()
    consumeEmailSignInLink.mockRejectedValue(new Error('This link is no longer valid'))

    const wrapper = await openLink('/login/link?token=used-link-token')

    expect(wrapper.find('[data-testid="text-invalid"]').exists()).toBe(true)
    expect(sessionRuledOut()).toBe(true)
    expect(refreshUser).not.toHaveBeenCalled()
  })

  it('asks the server nothing for an address without a token', async () => {
    const wrapper = await openLink('/login/link')

    expect(wrapper.find('[data-testid="text-invalid"]').exists()).toBe(true)
    expect(consumeEmailSignInLink).not.toHaveBeenCalled()
  })
})
