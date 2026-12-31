import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import AddScheduleForm from '@/components/assistants/AddScheduleForm.vue'
import { resetAccountTimezone } from '@/composables/useAccountTimezone'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'
import { browserTimezone } from '@/utils/zonedDay'

const { mockGetProfile, mockUpdateProfile } = vi.hoisted(() => ({
  mockGetProfile: vi.fn(),
  mockUpdateProfile: vi.fn(),
}))

vi.mock('@/services/api/profileApi', () => ({
  profileApi: {
    getProfile: (...args: unknown[]) => mockGetProfile(...args),
    updateProfile: (...args: unknown[]) => mockUpdateProfile(...args),
  },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    user: { id: 4 },
    isImpersonating: false,
  }),
}))

const en = loadAllMessages('en')

function mountForm(props: InstanceType<typeof AddScheduleForm>['$props'] = {}) {
  const i18n = createI18n({ legacy: false, locale: 'en', messages: { en: asI18nSchema(en) } })
  return mount(AddScheduleForm, { props, global: { plugins: [i18n] } })
}

describe('AddScheduleForm', () => {
  beforeEach(() => {
    resetAccountTimezone()
    mockGetProfile.mockReset()
    mockUpdateProfile.mockReset()
    mockUpdateProfile.mockResolvedValue({ success: true })
    mockGetProfile.mockResolvedValue({
      success: true,
      profile: { timezone: 'Europe/Berlin' },
    })
  })

  it('keeps cron out of the primary form', async () => {
    const wrapper = mountForm()
    await flushPromises()
    expect(wrapper.get('[data-testid="form-add-schedule"]').text().toLowerCase()).not.toContain(
      'cron'
    )
    expect(wrapper.find('[data-testid="input-schedule-cron"]').exists()).toBe(true)
  })

  it('requires an instruction and the profile time zone', async () => {
    const wrapper = mountForm()
    await flushPromises()
    expect(wrapper.get('[data-testid="btn-save-schedule"]').attributes('disabled')).toBeDefined()
    expect(wrapper.get('[data-testid="schedule-timezone"]').text()).toContain('Europe/Berlin')
    await wrapper.get('[data-testid="input-schedule-instruction"]').setValue('Mail me a summary')
    expect(wrapper.get('[data-testid="btn-save-schedule"]').attributes('disabled')).toBeUndefined()
  })

  it('stores the profile time zone on the schedule', async () => {
    const wrapper = mountForm()
    await flushPromises()
    await wrapper.get('[data-testid="input-schedule-instruction"]').setValue('Mail me a summary')
    await wrapper.get('[data-testid="btn-save-schedule"]').trigger('click')

    const payload = wrapper.emitted('save')?.[0]?.[0] as { tz: string }
    expect(payload.tz).toBe('Europe/Berlin')
  })

  it('asks where the result goes and stores the choice on the schedule', async () => {
    const wrapper = mountForm()
    await flushPromises()
    await wrapper.get('[data-testid="input-schedule-instruction"]').setValue('Mail me a summary')
    await wrapper.get('[data-testid="btn-delivery-email"]').trigger('click')
    await wrapper.get('[data-testid="btn-save-schedule"]').trigger('click')

    const payload = wrapper.emitted('save')?.[0]?.[0] as { delivery: string }
    expect(payload.delivery).toBe('email')
  })

  it('saves the device zone into the profile and uses it for the schedule', async () => {
    mockGetProfile.mockResolvedValue({ success: true, profile: { timezone: '' } })
    const wrapper = mountForm()
    await flushPromises()
    const device = browserTimezone()

    expect(mockUpdateProfile).toHaveBeenCalledWith({ timezone: device })
    expect(wrapper.get('[data-testid="schedule-timezone"]').text()).toContain(device)
    await wrapper.get('[data-testid="input-schedule-instruction"]').setValue('Mail me a summary')
    expect(wrapper.get('[data-testid="btn-save-schedule"]').attributes('disabled')).toBeUndefined()
    await wrapper.get('[data-testid="btn-save-schedule"]').trigger('click')

    const payload = wrapper.emitted('save')?.[0]?.[0] as { tz: string }
    expect(payload.tz).toBe(device)
  })

  it('still adds a schedule when the device zone could not be saved', async () => {
    mockGetProfile.mockResolvedValue({ success: true, profile: { timezone: '' } })
    mockUpdateProfile.mockRejectedValue(new Error('offline'))
    const wrapper = mountForm()
    await flushPromises()
    const device = browserTimezone()

    expect(wrapper.get('[data-testid="schedule-timezone"]').text()).toContain(
      'Your profile was not changed'
    )
    await wrapper.get('[data-testid="input-schedule-instruction"]').setValue('Mail me a summary')
    await wrapper.get('[data-testid="btn-save-schedule"]').trigger('click')

    const payload = wrapper.emitted('save')?.[0]?.[0] as { tz: string }
    expect(payload.tz).toBe(device)
  })

  it('asks for the day of the month, which is what the server takes for a monthly schedule', async () => {
    const wrapper = mountForm()
    await flushPromises()
    expect(wrapper.find('[data-testid="select-schedule-month-day"]').exists()).toBe(false)
    await wrapper.get('[data-testid="select-schedule-unit"]').setValue('month')
    await wrapper.get('[data-testid="select-schedule-month-day"]').setValue('15')
    await wrapper.get('[data-testid="input-schedule-instruction"]').setValue('Mail me a summary')
    await wrapper.get('[data-testid="btn-save-schedule"]').trigger('click')

    const payload = wrapper.emitted('save')?.[0]?.[0] as { every: Record<string, string> }
    expect(payload.every).toEqual({ unit: 'month', on: '15', at: '08:00' })
  })

  it('opens a schedule the way it is and keeps what the form does not show', async () => {
    const wrapper = mountForm({
      schedule: {
        id: 'sch-1',
        name: 'Morning news',
        cron: '30 7 * * 4',
        tz: 'America/New_York',
        instruction: 'Collect the news',
        delivery: 'email',
        allowUnattended: true,
        enabled: false,
      },
    })
    await flushPromises()
    const value = (id: string) =>
      (wrapper.get(`[data-testid="${id}"]`).element as HTMLInputElement).value
    expect(value('select-schedule-unit')).toBe('week')
    expect(value('select-schedule-on')).toBe('thursday')
    expect(value('input-schedule-at')).toBe('07:30')
    expect(value('input-schedule-cron')).toBe('')
    expect(wrapper.get('[data-testid="btn-save-schedule"]').text()).toBe('Save')
    expect(wrapper.get('[data-testid="schedule-timezone"]').text()).toContain('America/New_York')

    await wrapper.get('[data-testid="input-schedule-at"]').setValue('09:00')
    await wrapper.get('[data-testid="btn-save-schedule"]').trigger('click')
    expect(wrapper.emitted('save')?.[0]?.[0]).toEqual({
      id: 'sch-1',
      name: 'Morning news',
      every: { unit: 'week', on: 'thursday', at: '09:00' },
      tz: 'America/New_York',
      instruction: 'Collect the news',
      delivery: 'email',
      allowUnattended: true,
      enabled: false,
    })
  })

  it('keeps a cron line that is none of the choices until it is cleared', async () => {
    const wrapper = mountForm({
      schedule: {
        id: 'sch-1',
        cron: '*/15 8-18 * * 1-5',
        tz: 'Europe/Berlin',
        instruction: 'Look',
      },
    })
    expect(wrapper.get('details').attributes('open')).toBeDefined()
    await wrapper.get('[data-testid="btn-save-schedule"]').trigger('click')
    expect(wrapper.emitted('save')?.[0]?.[0]).toMatchObject({ cron: '*/15 8-18 * * 1-5' })
    expect(wrapper.emitted('save')?.[0]?.[0]).not.toHaveProperty('every')

    await wrapper.get('[data-testid="input-schedule-cron"]').setValue('')
    await wrapper.get('[data-testid="btn-save-schedule"]').trigger('click')
    expect(wrapper.emitted('save')?.[1]?.[0]).not.toHaveProperty('cron')
    expect(wrapper.emitted('save')?.[1]?.[0]).toHaveProperty('every')
  })

  it('takes the choices above once one of them is changed', async () => {
    const wrapper = mountForm({
      schedule: { id: 'sch-1', cron: '*/15 * * * *', tz: 'Europe/Berlin', instruction: 'Look' },
    })
    await wrapper.get('[data-testid="select-schedule-unit"]').setValue('day')
    await wrapper.get('[data-testid="btn-save-schedule"]').trigger('click')
    expect(wrapper.emitted('save')?.[0]?.[0]).toMatchObject({ every: { unit: 'day' } })
    expect(wrapper.emitted('save')?.[0]?.[0]).not.toHaveProperty('cron')
  })

  it('says that a month without the chosen day is skipped', async () => {
    const wrapper = mountForm()
    await wrapper.get('[data-testid="select-schedule-unit"]').setValue('month')
    expect(wrapper.find('[data-testid="text-schedule-short-months"]').exists()).toBe(false)
    await wrapper.get('[data-testid="select-schedule-month-day"]').setValue('31')
    expect(wrapper.find('[data-testid="text-schedule-short-months"]').exists()).toBe(true)
  })
})
