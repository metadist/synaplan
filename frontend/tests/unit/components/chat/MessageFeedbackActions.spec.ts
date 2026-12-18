import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import MessageFeedbackActions from '@/components/chat/MessageFeedbackActions.vue'
import GuestLockBadge from '@/components/chat/GuestLockBadge.vue'

const i18n = createI18n({
  legacy: false,
  locale: 'en',
  missingWarn: false,
  fallbackWarn: false,
  messages: {
    en: {
      feedback: { falsePositive: { button: 'Not correct' } },
      moderation: { report: { button: 'Report' } },
    },
  },
})

function mountActions(props: Partial<InstanceType<typeof MessageFeedbackActions>['$props']> = {}) {
  return mount(MessageFeedbackActions, {
    props: { showFalsePositive: true, showReport: true, falsePositiveDisabled: false, ...props },
    global: { plugins: [i18n] },
  })
}

describe('MessageFeedbackActions', () => {
  it('shows Not correct and Report directly, without a menu', () => {
    const wrapper = mountActions()
    const falsePositive = wrapper.get('[data-testid="btn-message-false-positive"]')
    const report = wrapper.get('[data-testid="btn-message-report"]')

    expect(falsePositive.attributes('aria-label')).toBe('Not correct')
    expect(falsePositive.attributes('title')).toBe('Not correct')
    expect(report.attributes('aria-label')).toBe('Report')
    expect(wrapper.find('[role="menu"]').exists()).toBe(false)
  })

  it('emits one event per button', async () => {
    const wrapper = mountActions()
    await wrapper.get('[data-testid="btn-message-false-positive"]').trigger('click')
    await wrapper.get('[data-testid="btn-message-report"]').trigger('click')

    expect(wrapper.emitted('false-positive')).toHaveLength(1)
    expect(wrapper.emitted('report')).toHaveLength(1)
  })

  it('keeps Not correct disabled when asked and hides what is not offered', async () => {
    const wrapper = mountActions({ falsePositiveDisabled: true, showReport: false })
    const falsePositive = wrapper.get('[data-testid="btn-message-false-positive"]')

    expect(falsePositive.attributes('disabled')).toBeDefined()
    await falsePositive.trigger('click')
    expect(wrapper.emitted('false-positive')).toBeUndefined()
    expect(wrapper.find('[data-testid="btn-message-report"]').exists()).toBe(false)
  })

  it('marks Not correct with the lock for a guest only', () => {
    const lockOn = (guest: boolean) =>
      mountActions({ guest })
        .get('[data-testid="btn-message-false-positive"]')
        .findComponent(GuestLockBadge)
        .exists()

    expect(lockOn(true)).toBe(true)
    expect(lockOn(false)).toBe(false)
  })
})
