import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ChatMemoryPill from '@/components/chat/ChatMemoryPill.vue'

describe('ChatMemoryPill', () => {
  it('keeps the live region mounted while the pill is hidden', () => {
    const wrapper = mount(ChatMemoryPill, {
      props: { visible: false, message: 'Memories updated' },
    })
    expect(wrapper.get('[role="status"]').attributes('aria-live')).toBe('polite')
    expect(wrapper.find('[data-testid="memory-toast"]').exists()).toBe(false)
  })

  it('shows the message inside the live region', async () => {
    const wrapper = mount(ChatMemoryPill, {
      props: { visible: false, message: 'Memories updated' },
    })
    await wrapper.setProps({ visible: true })
    const pill = wrapper.get('[role="status"] [data-testid="memory-toast"]')
    expect(pill.text()).toBe('Memories updated')
  })
})
