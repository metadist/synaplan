import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import EmailAddressAppPanel from '@/components/apps/panels/EmailAddressAppPanel.vue'

const { getEmailKeyword, setEmailKeyword, success, error } = vi.hoisted(() => ({
  getEmailKeyword: vi.fn(),
  setEmailKeyword: vi.fn(),
  success: vi.fn(),
  error: vi.fn(),
}))

vi.mock('@/services/api/profileApi', () => ({
  profileApi: { getEmailKeyword, setEmailKeyword },
}))
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success, error }),
}))

const mountPanel = async () => {
  const wrapper = mount(EmailAddressAppPanel)
  await flushPromises()
  return wrapper
}

describe('EmailAddressAppPanel', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('shows the addresses on the domain the server is configured for', async () => {
    getEmailKeyword.mockResolvedValue({
      success: true,
      keyword: 'sales',
      emailAddress: 'smart+sales@example.org',
      baseAddress: 'smart@example.org',
    })

    const wrapper = await mountPanel()

    const items = wrapper.findAll('[data-testid="item-email-channel"]').map((item) => item.text())
    expect(items[0]).toContain('smart@example.org')
    expect(items[1]).toContain('smart+sales@example.org')
    expect(wrapper.find('[data-testid="section-email-keyword"]').text()).toContain('@example.org')
    expect(wrapper.text()).not.toContain('synaplan.net')
  })

  it('guesses no address when the server cannot be reached', async () => {
    getEmailKeyword.mockRejectedValue(new Error('offline'))

    const wrapper = await mountPanel()

    expect(wrapper.find('[data-testid="error-email-load"]').exists()).toBe(true)
    expect(wrapper.findAll('[data-testid="item-email-channel"]')).toHaveLength(0)
    expect(wrapper.find('[data-testid="section-email-keyword"]').exists()).toBe(false)
  })
})
