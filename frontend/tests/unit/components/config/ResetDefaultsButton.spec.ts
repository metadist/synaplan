import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'

import ResetDefaultsButton from '@/components/config/ResetDefaultsButton.vue'

const { resetDefaultModels, confirm, success, error, warning } = vi.hoisted(() => ({
  resetDefaultModels: vi.fn(),
  confirm: vi.fn(),
  success: vi.fn(),
  error: vi.fn(),
  warning: vi.fn(),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success, error, warning }),
}))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm }) }))
vi.mock('@/services/api/configApi', () => ({ resetDefaultModels }))

const EDU = { level: 'EDU', name: 'EDU' }

describe('ResetDefaultsButton', () => {
  let wrapper: VueWrapper | null = null

  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    vi.clearAllMocks()
  })

  const mountWith = (plan: typeof EDU | null) => {
    wrapper = mount(ResetDefaultsButton, { props: { plan } })
    return wrapper.get('[data-testid="btn-reset-defaults"]')
  }

  it('names the plan of the account on the button and in the question', async () => {
    confirm.mockResolvedValue(false)
    const button = mountWith(EDU)

    expect(button.text()).toBe('Reset to EDU defaults')
    await button.trigger('click')

    expect(confirm).toHaveBeenCalledWith(
      expect.objectContaining({
        title: 'Reset to EDU defaults',
        message: expect.stringContaining('your EDU plan'),
        confirmText: 'Reset to EDU defaults',
      })
    )
  })

  it('goes back to the plan defaults and tells the page to read them again', async () => {
    confirm.mockResolvedValue(true)
    resetDefaultModels.mockResolvedValue({
      success: true,
      message: 'Reset to the EDU defaults (removed 2 own choice(s))',
      defaults: { CHAT: 76 },
      plan: EDU,
    })
    const button = mountWith(EDU)

    await button.trigger('click')
    await flushPromises()

    expect(resetDefaultModels).toHaveBeenCalledTimes(1)
    expect(success).toHaveBeenCalledWith('Your models are back on the EDU defaults')
    expect(warning).not.toHaveBeenCalled()
    expect(wrapper?.emitted('reset')).toHaveLength(1)
  })

  it('names the plan the server went back to, which may be newer than the page', async () => {
    confirm.mockResolvedValue(true)
    resetDefaultModels.mockResolvedValue({
      success: true,
      message: '',
      defaults: { CHAT: 479 },
      plan: { level: 'PRO', name: 'PRO' },
    })
    const button = mountWith(EDU)

    await button.trigger('click')
    await flushPromises()

    expect(success).toHaveBeenCalledWith('Your models are back on the PRO defaults')
    expect(wrapper?.emitted('reset')).toHaveLength(1)
  })

  it('reports the suggested models when the account has no plan defaults any more', async () => {
    confirm.mockResolvedValue(true)
    resetDefaultModels.mockResolvedValue({ success: true, message: '', defaults: { CHAT: 30 } })
    const button = mountWith(EDU)

    await button.trigger('click')
    await flushPromises()

    expect(success).toHaveBeenCalledWith('Suggested models have been applied')
    expect(wrapper?.emitted('reset')).toHaveLength(1)
  })

  it('does nothing when the person does not confirm', async () => {
    confirm.mockResolvedValue(false)
    const button = mountWith(EDU)

    await button.trigger('click')
    await flushPromises()

    expect(resetDefaultModels).not.toHaveBeenCalled()
    expect(wrapper?.emitted('reset')).toBeUndefined()
  })

  it('says so when the reset to the plan fails and leaves the page as it is', async () => {
    confirm.mockResolvedValue(true)
    resetDefaultModels.mockRejectedValue(new Error('boom'))
    const button = mountWith(EDU)

    await button.trigger('click')
    await flushPromises()

    expect(error).toHaveBeenCalledWith('Could not reset to the plan defaults')
    expect(wrapper?.emitted('reset')).toBeUndefined()
    expect(button.attributes('disabled')).toBeUndefined()
  })

  it('offers the suggested models to an account without a plan of its own', async () => {
    confirm.mockResolvedValue(true)
    resetDefaultModels.mockResolvedValue({ success: true, message: '', defaults: { CHAT: 30 } })
    const button = mountWith(null)

    expect(button.text()).toBe('Select suggested models')
    await button.trigger('click')
    await flushPromises()

    expect(confirm).toHaveBeenCalledWith(
      expect.objectContaining({ title: 'Select suggested models' })
    )
    expect(success).toHaveBeenCalledWith('Suggested models have been applied')
    expect(wrapper?.emitted('reset')).toHaveLength(1)
  })

  it('warns when no suggested model could be applied', async () => {
    confirm.mockResolvedValue(true)
    resetDefaultModels.mockResolvedValue({ success: true, message: '', defaults: {} })
    const button = mountWith(null)

    await button.trigger('click')
    await flushPromises()

    expect(warning).toHaveBeenCalledTimes(1)
    expect(success).not.toHaveBeenCalled()
    expect(wrapper?.emitted('reset')).toHaveLength(1)
  })
})
