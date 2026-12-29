import { afterEach, describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import NotificationContainer from '@/components/NotificationContainer.vue'
import { useNotification } from '@/composables/useNotification'

const { notifications, warning } = useNotification()

describe('NotificationContainer', () => {
  afterEach(() => {
    notifications.value = []
  })

  it('is a live region before the first toast and announces the ones that arrive', async () => {
    const wrapper = mount(NotificationContainer, {
      global: { stubs: { teleport: true, NotificationItem: { template: '<p>toast</p>' } } },
    })

    const list = wrapper.get('[data-testid="comp-notification-container"]')
    expect(list.attributes('aria-live')).toBe('polite')
    expect(list.text()).toBe('')

    warning('Signed out on this device only.', 0)
    await nextTick()

    expect(list.text()).toBe('toast')
  })
})
