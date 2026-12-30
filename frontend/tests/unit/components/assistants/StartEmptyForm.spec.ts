import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import StartEmptyForm from '@/components/assistants/StartEmptyForm.vue'
import { ensureAccountTimezone } from '@/composables/useAccountTimezone'
import { isSavedTasksEnabled } from '@/composables/useSavedTasksFeature'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'
import { agentsApi, type Agent } from '@/services/api/agentsApi'
import { inboundEmailHandlersApi } from '@/services/api/inboundEmailHandlersApi'

vi.mock('@/composables/useAccountTimezone', () => ({ ensureAccountTimezone: vi.fn() }))
vi.mock('@/composables/useSavedTasksFeature', () => ({ isSavedTasksEnabled: vi.fn() }))

const TASK = 'collect the news of the last 24 hours. Five items with links.'

function mountForm() {
  const i18n = createI18n({
    legacy: false,
    locale: 'en',
    messages: { en: asI18nSchema(loadAllMessages('en')) },
  })
  const wrapper = mount(StartEmptyForm, { global: { plugins: [i18n] } })
  const at = (id: string) => wrapper.get(`[data-testid="${id}"]`)
  const submit = async () => {
    await wrapper.get('form').trigger('submit')
    await flushPromises()
  }
  return { wrapper, at, submit }
}

describe('StartEmptyForm', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.mocked(isSavedTasksEnabled).mockReturnValue(true)
    vi.mocked(ensureAccountTimezone).mockResolvedValue({ tz: 'Europe/Paris', source: 'profile' })
    vi.spyOn(agentsApi, 'create').mockResolvedValue({ id: 21 } as Agent)
  })

  it('makes an agent that answers in the chat, with texts nobody has to write', async () => {
    const { wrapper, at, submit } = mountForm()
    expect(at('btn-start-create').attributes('disabled')).toBeDefined()
    await at('input-start-task').setValue(
      'Answer customers politely. Ask when something is unclear.'
    )
    expect((at('input-start-name').element as HTMLInputElement).value).toBe(
      'Answer customers politely'
    )
    await submit()

    const payload = vi.mocked(agentsApi.create).mock.calls[0][0]
    expect(payload).toMatchObject({
      name: 'Answer customers politely',
      description: 'Answer customers politely.',
      instructions: 'Answer customers politely. Ask when something is unclear.',
    })
    expect(payload.draft?.behaviour.greeting).toContain('Answer customers politely')
    expect(payload.draft?.triggers).toEqual({ events: [], schedules: [] })
    expect(wrapper.emitted('created')).toEqual([
      [{ success: true, agentId: 21, openPoints: [], mail: null }],
    ])
  })

  it('makes one that works at set times and says where the result goes', async () => {
    const { at, submit } = mountForm()
    await at('input-start-task').setValue(TASK)
    await at('btn-place-schedule').trigger('click')
    await at('input-schedule-at').setValue('07:00')
    await at('input-start-name').setValue('Morning news')
    await submit()

    const payload = vi.mocked(agentsApi.create).mock.calls[0][0]
    expect(payload.name).toBe('Morning news')
    expect(payload.draft?.triggers.schedules).toEqual([
      {
        id: expect.stringMatching(/^sch-/),
        name: 'collect the news of the last 24 hours',
        every: { unit: 'day', on: '', at: '07:00' },
        tz: 'Europe/Paris',
        instruction: TASK,
        delivery: 'email',
        allowUnattended: false,
        enabled: true,
      },
    ])
  })

  it('waits for a time of day', async () => {
    const { at } = mountForm()
    await at('input-start-task').setValue(TASK)
    await at('btn-place-schedule').trigger('click')
    await at('input-schedule-at').setValue('')
    expect(at('btn-start-create').attributes('disabled')).toBeDefined()
  })

  it.each([
    [[], 'connect_mailbox'],
    [[{ id: '7', name: 'Invoices', status: 'inactive' }], 'connect_mailbox'],
    [[{ id: '7', name: 'Invoices', status: 'active' }], 'choose_mailbox'],
  ])('leaves the mailbox to the page of the agent', async (mailboxes, point) => {
    vi.spyOn(inboundEmailHandlersApi, 'list').mockResolvedValue(mailboxes as never)
    const { wrapper, at, submit } = mountForm()
    await at('input-start-task').setValue('Name the amount of an invoice')
    await at('btn-place-mail').trigger('click')
    await submit()

    expect(wrapper.emitted('created')).toEqual([
      [
        {
          success: true,
          agentId: 21,
          openPoints: [point],
          mail: { instruction: 'Name the amount of an invoice', from: [], contains: [] },
        },
      ],
    ])
  })

  it('takes the suggestion again when the name is emptied', async () => {
    const { wrapper, at } = mountForm()
    const name = at('input-start-name')
    expect(wrapper.vm.hasOwnText()).toBe(false)
    await at('input-start-task').setValue('Answer customers')
    expect(wrapper.vm.hasOwnText()).toBe(true)
    await name.setValue('  ')
    await name.trigger('blur')
    expect((name.element as HTMLInputElement).value).toBe('Answer customers')
  })

  it('does not offer what this server cannot do', () => {
    vi.mocked(isSavedTasksEnabled).mockReturnValue(false)
    expect(mountForm().wrapper.find('[data-testid="place-choice"]').exists()).toBe(false)
  })

  it('keeps everything when the agent could not be created', async () => {
    vi.mocked(agentsApi.create).mockRejectedValueOnce(new Error('offline'))
    const { wrapper, at, submit } = mountForm()
    await at('input-start-task').setValue(TASK)
    await submit()

    expect(at('text-start-failed').text()).toContain('Your entries are still here')
    expect((at('input-start-task').element as HTMLTextAreaElement).value).toBe(TASK)
    expect(wrapper.emitted('created')).toBeUndefined()
  })
})
