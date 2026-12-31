import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import DescribeAgent from '@/components/assistants/DescribeAgent.vue'
import { ensureAccountTimezone } from '@/composables/useAccountTimezone'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'
import { agentsApi, type DescribedAgent } from '@/services/api/agentsApi'
import { ApiError } from '@/services/api/httpClient'
import { browserTimezone } from '@/utils/zonedDay'

vi.mock('@/composables/useAccountTimezone', () => ({ ensureAccountTimezone: vi.fn() }))

const made: DescribedAgent = { success: true, agentId: 12, openPoints: [], mail: null }

function mountField() {
  const i18n = createI18n({
    legacy: false,
    locale: 'en',
    messages: { en: asI18nSchema(loadAllMessages('en')) },
  })
  const wrapper = mount(DescribeAgent, { global: { plugins: [i18n] }, attachTo: document.body })
  const field = wrapper.get<HTMLTextAreaElement>('[data-testid="input-describe-agent"]')
  const button = wrapper.get<HTMLButtonElement>('[data-testid="btn-describe-create"]')
  return { wrapper, field, button }
}

/** A call that stays open until the test ends it. */
function openCall() {
  let finish: (agent: DescribedAgent) => void = () => {}
  const call = vi
    .spyOn(agentsApi, 'describe')
    .mockReturnValue(new Promise<DescribedAgent>((resolve) => (finish = resolve)))
  return { call, finish: () => finish(made) }
}

describe('DescribeAgent', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.mocked(ensureAccountTimezone).mockResolvedValue({
      tz: 'Europe/Istanbul',
      source: 'profile',
    })
  })

  it('has something to lose only when the person wrote it', async () => {
    const { wrapper, field } = mountField()
    expect(wrapper.vm.hasOwnText()).toBe(false)
    await wrapper.get('[data-testid="btn-describe-example-news"]').trigger('click')
    expect(field.element.value).not.toBe('')
    expect(wrapper.vm.hasOwnText()).toBe(false)
    await field.setValue(`${field.element.value} And only in German.`)
    expect(wrapper.vm.hasOwnText()).toBe(true)
  })

  it('makes an agent of the text, in the time zone of the account', async () => {
    const { call, finish } = openCall()
    const { wrapper, field, button } = mountField()
    expect(button.element.disabled).toBe(true)
    await field.setValue('  Every morning at 7, email me the news ')
    await wrapper.get('form').trigger('submit')
    expect(button.element.disabled).toBe(true)
    expect(button.text()).toBe('Setting up your agent…')
    finish()
    await flushPromises()

    expect(call).toHaveBeenCalledExactlyOnceWith(
      'Every morning at 7, email me the news',
      'Europe/Istanbul'
    )
    expect(wrapper.emitted('created')).toEqual([[made]])
  })

  it('uses the time zone of the device when the one of the account is not to be had', async () => {
    vi.mocked(ensureAccountTimezone).mockResolvedValue(null)
    const describeCall = vi.spyOn(agentsApi, 'describe').mockResolvedValue(made)
    const { wrapper, field } = mountField()
    await field.setValue('Read contracts')
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(describeCall).toHaveBeenCalledWith('Read contracts', browserTimezone())
  })

  it('sends with Enter, but not in the middle of a line or of a composed character', async () => {
    const { call } = openCall()
    const { field } = mountField()
    await field.trigger('keydown', { key: 'Enter' })
    await field.setValue('Read contracts')
    await field.trigger('keydown', { key: 'Enter', shiftKey: true })
    await field.trigger('keydown', { key: 'Enter', isComposing: true })
    await flushPromises()
    expect(call).not.toHaveBeenCalled()

    await field.trigger('keydown', { key: 'Enter' })
    await field.trigger('keydown', { key: 'Enter' })
    await flushPromises()
    expect(call).toHaveBeenCalledTimes(1)
  })

  it('puts an example into the field, to be sent or changed', async () => {
    const describeCall = vi.spyOn(agentsApi, 'describe').mockResolvedValue(made)
    const { wrapper, field } = mountField()
    await wrapper.get('[data-testid="btn-describe-example-news"]').trigger('click')
    await flushPromises()

    expect(field.element.value).toBe('Every morning at 7, email me the open-source news')
    expect(document.activeElement).toBe(field.element)
    expect(describeCall).not.toHaveBeenCalled()
  })

  it.each([
    [new Error('offline'), 'could not be created'],
    [new ApiError(429, 'Too many descriptions.'), 'try again in a minute'],
  ])('keeps the text when the agent could not be created: %s', async (reason, text) => {
    vi.spyOn(agentsApi, 'describe').mockRejectedValueOnce(reason)
    const { wrapper, field, button } = mountField()
    await field.setValue('Read contracts')
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(wrapper.get('[data-testid="text-describe-failed"]').text()).toContain(
      'Your text is still here'
    )
    expect(wrapper.get('[data-testid="text-describe-failed"]').text()).toContain(text)
    expect(field.element.value).toBe('Read contracts')
    expect(button.element.disabled).toBe(false)
    expect(wrapper.emitted('created')).toBeUndefined()
  })
})
