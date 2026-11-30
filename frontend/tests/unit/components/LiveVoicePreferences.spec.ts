import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import LiveVoicePreferences from '@/components/config/LiveVoicePreferences.vue'

const fetchLiveVoiceOptions = vi.hoisted(() => vi.fn())
const setLiveVoiceConsent = vi.hoisted(() => vi.fn())
const success = vi.hoisted(() => vi.fn())
const notifyError = vi.hoisted(() => vi.fn())

vi.mock('@/services/api/liveVoiceApi', () => ({
  fetchLiveVoiceOptions,
  setLiveVoiceConsent,
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success, error: notifyError }),
}))

describe('LiveVoicePreferences', () => {
  beforeEach(() => {
    fetchLiveVoiceOptions.mockReset()
    setLiveVoiceConsent.mockReset()
    success.mockReset()
    notifyError.mockReset()
  })

  it('offers no captions switch and hides withdraw until permission was given', async () => {
    fetchLiveVoiceOptions.mockResolvedValue({ consentGiven: false })
    const wrapper = mount(LiveVoicePreferences)
    await flushPromises()

    expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="btn-live-voice-withdraw"]').exists()).toBe(false)
  })

  it('withdraws permission so the next conversation asks again', async () => {
    fetchLiveVoiceOptions.mockResolvedValue({ consentGiven: true })
    setLiveVoiceConsent.mockResolvedValue({ given: false })
    const wrapper = mount(LiveVoicePreferences)
    await flushPromises()

    expect(wrapper.text()).toContain('Chat will ask again before the next conversation')
    await wrapper.get('[data-testid="btn-live-voice-withdraw"]').trigger('click')
    await flushPromises()

    expect(setLiveVoiceConsent).toHaveBeenCalledWith(false)
    expect(success).toHaveBeenCalledWith('Live conversations will ask for permission again.')
    expect(wrapper.find('[data-testid="btn-live-voice-withdraw"]').exists()).toBe(false)
  })
})
