import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { reactive } from 'vue'
import ChatGuestError from '@/components/chat/ChatGuestError.vue'

const guest = reactive({
  guestChatDisabled: false,
  sessionExpired: false,
  rateLimited: false,
  retryInit: vi.fn(),
})
const signupOpen = { value: true }

vi.mock('@/stores/guest', () => ({ useGuestStore: () => guest }))
vi.mock('@/stores/config', () => ({ useConfigStore: () => ({ auth: {} }) }))
vi.mock('@/utils/selfSignup', () => ({ isSelfSignupOpen: () => signupOpen.value }))

function mountError() {
  return mount(ChatGuestError, {
    global: {
      mocks: { $t: (key: string) => key },
      stubs: { RouterLink: { props: ['to'], template: '<a :data-to="to.name"><slot /></a>' } },
    },
  })
}

describe('ChatGuestError', () => {
  beforeEach(() => {
    guest.guestChatDisabled = false
    guest.sessionExpired = false
    guest.rateLimited = false
    guest.retryInit.mockClear()
    signupOpen.value = true
  })

  it('offers a retry for a failed start', async () => {
    const wrapper = mountError()
    expect(wrapper.text()).toContain('guest.errorTitle')
    await wrapper.get('button').trigger('click')
    expect(guest.retryInit).toHaveBeenCalled()
  })

  it.each([
    ['sessionExpired', 'guest.expiredTitle'],
    ['rateLimited', 'guest.rateLimitedTitle'],
  ] as const)('names the reason when %s', (flag, title) => {
    guest[flag] = true
    expect(mountError().text()).toContain(title)
  })

  it('offers no retry for a disabled trial', () => {
    guest.guestChatDisabled = true
    const wrapper = mountError()
    expect(wrapper.text()).toContain('guest.disabledTitle')
    expect(wrapper.find('button').exists()).toBe(false)
  })

  it('offers an account when strangers can register', () => {
    const link = mountError().get('a')
    expect(link.attributes('data-to')).toBe('register')
    expect(link.text()).toBe('guest.createAccount')
  })

  it('sends to sign-in when strangers cannot register', () => {
    signupOpen.value = false
    const link = mountError().get('a')
    expect(link.attributes('data-to')).toBe('login')
    expect(link.text()).toBe('auth.signIn')
  })
})
