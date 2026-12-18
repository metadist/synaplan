import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, h, nextTick, ref } from 'vue'
import ChatGateModals from '@/components/chat/ChatGateModals.vue'
import { useChatGates } from '@/composables/useChatGates'
import type { LimitCheckResult } from '@/composables/useLimitCheck'
import type { PaywallReason } from '@/composables/usePaywallPrompt'

const paywall = vi.hoisted(() => ({ canSell: true }))

vi.mock('@/composables/usePaywallPrompt', () => {
  const isPaywallOpen = ref(false)
  const paywallReason = ref<PaywallReason>('reminder')
  return {
    paywallReasonForLimit: () => 'free_limit',
    usePaywallPrompt: () => ({
      isPaywallOpen,
      paywallReason,
      shouldRemind: () => true,
      openPaywall: (reason: PaywallReason) => {
        paywallReason.value = reason
        isPaywallOpen.value = paywall.canSell
        return paywall.canSell
      },
      closePaywall: () => {
        isPaywallOpen.value = false
      },
    }),
  }
})

/** Each dialog is a stub that shows whether it is open and passes its events up. */
function dialogStub(name: string, events: string[]) {
  return defineComponent({
    name,
    props: {
      isOpen: Boolean,
      reason: { type: String, default: '' },
      featureKey: { type: String, default: '' },
    },
    emits: events,
    setup(props, { emit }) {
      return () =>
        props.isOpen
          ? h(
              'div',
              { 'data-testid': name },
              events.map((event) =>
                h('a', { 'data-testid': `${name}-${event}`, onClick: () => emit(event) })
              )
            )
          : null
    },
  })
}

const blocked: LimitCheckResult = {
  allowed: false,
  limitType: 'lifetime',
  actionType: 'MESSAGES',
  used: 5,
  limit: 5,
  remaining: 0,
  userLevel: 'NEW',
  phoneVerified: false,
}

function mountGates() {
  const gates = useChatGates(() => true)
  const wrapper = mount(ChatGateModals, {
    props: { gates },
    global: {
      stubs: {
        LimitReachedModal: dialogStub('LimitReachedModal', ['close', 'upgrade', 'verify-phone']),
        GuestSignupModal: dialogStub('GuestSignupModal', ['close']),
        SubscriptionPaywallModal: dialogStub('SubscriptionPaywallModal', ['close', 'unavailable']),
        GuestHintPopover: dialogStub('GuestHintPopover', ['close']),
      },
    },
  })
  return { gates, wrapper }
}

describe('ChatGateModals', () => {
  beforeEach(() => {
    paywall.canSell = true
  })

  it('swaps an empty paywall for the limit modal, which then closes', async () => {
    const { gates, wrapper } = mountGates()
    gates.showLimitOrPaywall(blocked)
    await nextTick()
    expect(wrapper.find('[data-testid="SubscriptionPaywallModal"]').exists()).toBe(true)

    await wrapper.get('[data-testid="SubscriptionPaywallModal-unavailable"]').trigger('click')
    expect(wrapper.find('[data-testid="SubscriptionPaywallModal"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="LimitReachedModal"]').exists()).toBe(true)

    await wrapper.get('[data-testid="LimitReachedModal-close"]').trigger('click')
    expect(wrapper.find('[data-testid="LimitReachedModal"]').exists()).toBe(false)
  })

  it('opens the guest sign-up without a purchase channel and closes it', async () => {
    paywall.canSell = false
    const { gates, wrapper } = mountGates()
    gates.offerGuestSignup()
    await nextTick()
    expect(wrapper.find('[data-testid="SubscriptionPaywallModal"]').exists()).toBe(false)

    await wrapper.get('[data-testid="GuestSignupModal-close"]').trigger('click')
    expect(wrapper.find('[data-testid="GuestSignupModal"]').exists()).toBe(false)
  })

  it('shows the feature hint for the tapped feature and closes it', async () => {
    const { gates, wrapper } = mountGates()
    gates.openFeatureGate('knowledge')
    await nextTick()
    const hint = wrapper.findComponent({ name: 'GuestHintPopover' })
    expect(hint.props('featureKey')).toBe('knowledge')

    await wrapper.get('[data-testid="GuestHintPopover-close"]').trigger('click')
    expect(wrapper.find('[data-testid="GuestHintPopover"]').exists()).toBe(false)
  })
})
