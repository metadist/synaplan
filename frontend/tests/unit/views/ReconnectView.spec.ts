import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { nextTick, ref } from 'vue'

const screen = vi.hoisted(() => ({
  checking: null as unknown as { value: boolean },
  tried: null as unknown as { value: boolean },
  sessionKnown: null as unknown as { value: boolean },
  tryNow: vi.fn(),
  signIn: vi.fn(),
}))

vi.mock('@/composables/useSessionReconnect', () => ({ useSessionReconnect: () => screen }))
vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ branding: { name: 'Acme Cloud' } }),
}))
vi.mock('@/composables/useTheme', () => ({ useTheme: () => ({ isDark: { value: false } }) }))
vi.mock('@/composables/useBrandLogo', () => ({ useBrandLogo: () => ({ logoSrc: '/logo.svg' }) }))

import ReconnectView from '@/views/ReconnectView.vue'

const find = (wrapper: ReturnType<typeof mount>, testId: string) =>
  wrapper.find(`[data-testid="${testId}"]`)

describe('ReconnectView', () => {
  beforeEach(() => {
    screen.checking = ref(true)
    screen.tried = ref(false)
    screen.sessionKnown = ref(true)
    screen.tryNow.mockClear()
    screen.signIn.mockClear()
  })

  it('shows only the spinner until the first try has answered', () => {
    const wrapper = mount(ReconnectView)

    expect(wrapper.find('svg.animate-spin').exists()).toBe(true)
    expect(find(wrapper, 'text-reconnect').exists()).toBe(false)
    expect(find(wrapper, 'btn-reconnect-try').exists()).toBe(false)
    expect(find(wrapper, 'btn-reconnect-sign-in').exists()).toBe(false)
  })

  it('says that the person is still signed in, names the product, and offers both ways on', async () => {
    const wrapper = mount(ReconnectView)
    screen.checking.value = false
    screen.tried.value = true
    await nextTick()

    expect(wrapper.find('svg.animate-spin').exists()).toBe(false)
    expect(find(wrapper, 'text-reconnect').text()).toContain('Acme Cloud')
    expect(find(wrapper, 'text-reconnect').text()).toContain('Your sign-in is kept on this device')
    expect(find(wrapper, 'btn-reconnect-sign-in').text()).toBe('Sign in again')

    await find(wrapper, 'btn-reconnect-try').trigger('click')
    expect(screen.tryNow).toHaveBeenCalledTimes(1)

    await find(wrapper, 'btn-reconnect-sign-in').trigger('click')
    expect(screen.signIn).toHaveBeenCalledTimes(1)
    // The click event must not arrive as the "session ended" flag.
    expect(screen.signIn).toHaveBeenCalledWith()
  })

  it('locks "Try now" while a try runs and keeps "Sign in again" open', async () => {
    screen.tried.value = true
    const wrapper = mount(ReconnectView)

    const tryButton = find(wrapper, 'btn-reconnect-try')
    expect(tryButton.attributes('disabled')).toBeDefined()
    expect(tryButton.text()).toBe('Connecting…')
    expect(find(wrapper, 'btn-reconnect-sign-in').attributes('disabled')).toBeUndefined()
  })

  it('promises no kept sign-in to a visitor this device holds no session for', async () => {
    screen.sessionKnown.value = false
    screen.checking.value = false
    screen.tried.value = true
    const wrapper = mount(ReconnectView)

    const message = find(wrapper, 'text-reconnect').text()
    expect(message).toContain('Acme Cloud')
    expect(message).toContain('This page continues as soon as the connection is back')
    expect(message).not.toContain('sign-in is kept')
    expect(find(wrapper, 'btn-reconnect-sign-in').text()).toBe('Sign in')

    // A session found in storage on a later try changes what the screen says.
    screen.sessionKnown.value = true
    await nextTick()
    expect(find(wrapper, 'text-reconnect').text()).toContain('Your sign-in is kept on this device')
  })

  it('announces the message, and only the message, to a screen reader', async () => {
    const wrapper = mount(ReconnectView)

    // The live region is on the page before its message, or the message is not announced.
    const status = find(wrapper, 'status-reconnect')
    expect(status.attributes('role')).toBe('status')
    expect(status.attributes('aria-live')).toBe('polite')
    expect(status.text()).toBe('')

    screen.checking.value = false
    screen.tried.value = true
    await nextTick()

    expect(status.find('[data-testid="text-reconnect"]').exists()).toBe(true)
    expect(status.find('button').exists()).toBe(false)
    expect(status.find('h1').exists()).toBe(false)
    expect(find(wrapper, 'section-content').attributes('role')).toBeUndefined()
  })
})
