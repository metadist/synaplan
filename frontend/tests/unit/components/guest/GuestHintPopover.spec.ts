import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import GuestHintPopover from '@/components/guest/GuestHintPopover.vue'

vi.mock('@/stores/config', () => ({ useConfigStore: () => ({ auth: {} }) }))
vi.mock('@/utils/selfSignup', () => ({ isSelfSignupOpen: () => true }))
vi.mock('@iconify/vue', () => ({
  Icon: { props: ['icon'], template: '<i :data-icon="icon" />' },
}))

function mountHint(featureKey: string) {
  return mount(GuestHintPopover, {
    props: { isOpen: true, featureKey },
    global: {
      mocks: { $t: (key: string) => key },
      stubs: {
        Teleport: true,
        RouterLink: { template: '<a><slot /></a>' },
      },
    },
  })
}

function featureIcon(wrapper: ReturnType<typeof mountHint>): string | undefined {
  return wrapper.get('.rounded-xl.mb-3 [data-icon]').attributes('data-icon')
}

describe('GuestHintPopover', () => {
  it('names the feature the guest tapped', () => {
    const wrapper = mountHint('knowledge')
    expect(wrapper.text()).toContain('guest.featureGate.features.knowledge')
    expect(featureIcon(wrapper)).toBe('mdi:folder-outline')
  })

  // `?restricted=` comes from the URL, so any text can arrive here.
  it.each(['unknown', 'constructor', 'toString', '__proto__'])('falls back for %s', (key) => {
    const wrapper = mountHint(key)
    expect(wrapper.text()).toContain('guest.featureGate.features.general')
    expect(featureIcon(wrapper)).toBe('mdi:lock-open-outline')
  })
})
