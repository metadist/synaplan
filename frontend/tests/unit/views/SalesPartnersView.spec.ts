import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { ApiError } from '@/services/api/httpClient'
import { lockedPartner, partner } from '../components/sales-partners/fixtures'

const list = vi.fn()
const update = vi.fn()
const remove = vi.fn()
const confirm = vi.fn()
const success = vi.fn()
const error = vi.fn()

vi.mock('@/services/api/salesPartnersApi', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/salesPartnersApi')>()),
  salesPartnersApi: {
    list: (...args: unknown[]) => list(...args),
    update: (...args: unknown[]) => update(...args),
    remove: (...args: unknown[]) => remove(...args),
  },
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success, error }),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm: (...args: unknown[]) => confirm(...args) }),
}))

import SalesPartnersView from '@/views/SalesPartnersView.vue'

/** How many people panels were made: each selection gets one of its own. */
let panels = 0

const PageHeader = {
  props: ['title', 'subtitle'],
  template: '<header><h1>{{ title }}</h1><slot name="actions" /></header>',
}

const FormDialog = {
  props: ['open', 'partner'],
  emits: ['saved', 'close'],
  template: '<div data-testid="stub-form" :data-open="open" :data-partner="partner?.slug" />',
}

async function mountView() {
  const wrapper = mount(SalesPartnersView, {
    global: {
      stubs: {
        MainLayout: { template: '<div><slot /></div>' },
        RouterLink: { template: '<a><slot /></a>' },
        PageHeader,
        SalesPartnerFormDialog: FormDialog,
        SalesPartnerPeoplePanel: {
          props: ['partner'],
          data: () => ({ serial: ++panels }),
          template:
            '<div data-testid="stub-people" :data-partner="partner.slug" :data-serial="serial" />',
        },
      },
    },
  })
  await flushPromises()
  return wrapper
}

describe('SalesPartnersView', () => {
  beforeEach(() => {
    for (const mock of [list, update, remove, confirm, success, error]) mock.mockReset()
    confirm.mockResolvedValue(true)
    panels = 0
  })

  it('shows a spinner while the list loads', async () => {
    list.mockReturnValue(new Promise(() => {}))
    const wrapper = await mountView()

    expect(wrapper.find('[data-testid="sales-partners-loading"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="table-sales-partners"]').exists()).toBe(false)
  })

  it('says why the list is missing and loads it again on retry', async () => {
    list.mockRejectedValueOnce(new Error('offline'))
    const wrapper = await mountView()

    const failed = wrapper.get('[data-testid="sales-partners-error"]')
    expect(failed.text()).toContain('The sales partners could not be loaded.')

    list.mockResolvedValue({ partners: [partner()], activeDays: 30 })
    await wrapper.get('[data-testid="btn-sales-partners-retry"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="row-sales-partner-7"]').exists()).toBe(true)
  })

  it('offers to add the first partner when there is none', async () => {
    list.mockResolvedValue({ partners: [], activeDays: 30 })
    const wrapper = await mountView()

    expect(wrapper.get('[data-testid="sales-partners-empty"]').text()).toContain(
      'No sales partners yet.'
    )
    // One way to add: the header button comes with the first row.
    expect(wrapper.find('[data-testid="btn-sales-partner-add"]').exists()).toBe(false)

    await wrapper.get('[data-testid="btn-sales-partners-empty-add"]').trigger('click')
    expect(wrapper.get('[data-testid="stub-form"]').attributes('data-open')).toBe('true')
  })

  it('lists a partner with its distributor, sign-in and numbers', async () => {
    list.mockResolvedValue({ partners: [lockedPartner(), partner()], activeDays: 30 })
    const wrapper = await mountView()

    const alpha = wrapper.get('[data-testid="row-sales-partner-1"]')
    expect(alpha.text()).toContain('Alpha Schools')
    expect(alpha.text()).toContain('alpha')
    expect(alpha.get('[data-testid="pill-partner-status"]').text()).toBe('Active')
    expect(alpha.text()).toContain('dist@example.com')
    expect(alpha.get('[data-testid="sales-partner-distributor-sign-in-1"]').text()).toBe(
      'Signs in through alpha'
    )
    const signIn = alpha.get('[data-testid="sales-partner-sign-in"]')
    expect(signIn.text()).toContain('On')
    expect(signIn.text()).toContain('Shown on the sign-in page')
    expect(signIn.text()).toContain('Manager role: partner-admin')

    const north = wrapper.get('[data-testid="row-sales-partner-7"]')
    expect(north.get('[data-testid="sales-partner-sign-in-none"]').text()).toBe('None')
    expect(wrapper.get('[data-testid="sales-partners-active-note"]').text()).toBe(
      'Active customers used their account in the last 30 days.'
    )
  })

  it('keeps a partner from the environment read only and names the variable', async () => {
    list.mockResolvedValue({ partners: [lockedPartner(), partner()], activeDays: 30 })
    const wrapper = await mountView()

    const locked = wrapper.get('[data-testid="row-sales-partner-1"]')
    expect(locked.attributes('data-locked')).toBe('true')
    expect(locked.get('[data-testid="sales-partner-locked-1"]').text()).toBe(
      'Set by the environment variable PARTNERS, so it cannot be changed here.'
    )
    expect(locked.find('[data-testid="btn-sales-partner-people-1"]').exists()).toBe(true)
    for (const action of ['edit', 'toggle', 'remove']) {
      expect(locked.find(`[data-testid="btn-sales-partner-${action}-1"]`).exists()).toBe(false)
    }

    const open = wrapper.get('[data-testid="row-sales-partner-7"]')
    expect(open.attributes('data-locked')).toBeUndefined()
    expect(open.find('[data-testid="sales-partner-locked-7"]').exists()).toBe(false)
    for (const action of ['people', 'edit', 'toggle', 'remove']) {
      expect(open.find(`[data-testid="btn-sales-partner-${action}-7"]`).exists()).toBe(true)
    }
  })

  it('opens the form for a new partner and for the one being edited', async () => {
    list.mockResolvedValue({ partners: [partner()], activeDays: 30 })
    const wrapper = await mountView()
    const form = () => wrapper.get('[data-testid="stub-form"]')

    await wrapper.get('[data-testid="btn-sales-partner-add"]').trigger('click')
    expect(form().attributes('data-open')).toBe('true')
    expect(form().attributes('data-partner')).toBeUndefined()

    await wrapper.get('[data-testid="btn-sales-partner-edit-7"]').trigger('click')
    expect(form().attributes('data-partner')).toBe('north')
  })

  it('opens and closes the people of a partner', async () => {
    list.mockResolvedValue({ partners: [partner()], activeDays: 30 })
    const wrapper = await mountView()

    const people = wrapper.get('[data-testid="btn-sales-partner-people-7"]')
    expect(wrapper.find('[data-testid="stub-people"]').exists()).toBe(false)
    expect(people.attributes('aria-expanded')).toBe('false')

    await people.trigger('click')
    expect(wrapper.get('[data-testid="stub-people"]').attributes('data-partner')).toBe('north')
    expect(people.attributes('aria-expanded')).toBe('true')

    await people.trigger('click')
    expect(wrapper.find('[data-testid="stub-people"]').exists()).toBe(false)
  })

  it('gives each partner a people panel of its own', async () => {
    const beta = partner({ id: 8, slug: 'beta', name: 'Beta Works' })
    list.mockResolvedValue({ partners: [partner(), beta], activeDays: 30 })
    const wrapper = await mountView()

    await wrapper.get('[data-testid="btn-sales-partner-people-7"]').trigger('click')
    expect(wrapper.get('[data-testid="stub-people"]').attributes('data-serial')).toBe('1')

    // What is still pending for the first partner never lands in the second one's panel.
    await wrapper.get('[data-testid="btn-sales-partner-people-8"]').trigger('click')
    const panel = wrapper.get('[data-testid="stub-people"]')
    expect(panel.attributes('data-partner')).toBe('beta')
    expect(panel.attributes('data-serial')).toBe('2')
  })

  it('keeps the newer list when an older refresh answers last', async () => {
    const both = { partners: [partner(), partner({ id: 8, slug: 'beta' })], activeDays: 30 }
    list.mockResolvedValue(both)
    const wrapper = await mountView()

    // Two changes in a row start two refreshes, and the first answers last.
    let answerOlder: (value: typeof both) => void = () => {}
    list
      .mockReturnValueOnce(new Promise((resolve) => (answerOlder = resolve)))
      .mockResolvedValueOnce({ partners: [partner()], activeDays: 30 })
    const form = wrapper.getComponent(FormDialog)
    form.vm.$emit('saved')
    form.vm.$emit('saved')
    await flushPromises()
    expect(wrapper.find('[data-testid="row-sales-partner-8"]').exists()).toBe(false)

    answerOlder(both)
    await flushPromises()

    expect(wrapper.find('[data-testid="row-sales-partner-8"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="row-sales-partner-7"]').exists()).toBe(true)
  })

  it('pauses a partner after a confirmation and resumes it without one', async () => {
    list.mockResolvedValue({ partners: [partner()], activeDays: 30 })
    update.mockResolvedValue(partner({ status: 'paused' }))
    const wrapper = await mountView()

    confirm.mockResolvedValueOnce(false)
    await wrapper.get('[data-testid="btn-sales-partner-toggle-7"]').trigger('click')
    await flushPromises()
    expect(update).not.toHaveBeenCalled()

    list.mockResolvedValue({ partners: [partner({ status: 'paused' })], activeDays: 30 })
    await wrapper.get('[data-testid="btn-sales-partner-toggle-7"]').trigger('click')
    await flushPromises()
    expect(update).toHaveBeenCalledWith(7, { status: 'paused' })
    expect(success).toHaveBeenCalledWith('North Resellers is paused.')
    expect(wrapper.get('[data-testid="pill-partner-status"]').text()).toBe('Paused')

    confirm.mockClear()
    await wrapper.get('[data-testid="btn-sales-partner-toggle-7"]').trigger('click')
    await flushPromises()
    expect(confirm).not.toHaveBeenCalled()
    expect(update).toHaveBeenLastCalledWith(7, { status: 'active' })
  })

  it('removes a partner only after a danger confirmation', async () => {
    list.mockResolvedValue({ partners: [partner()], activeDays: 30 })
    remove.mockResolvedValue(undefined)
    const wrapper = await mountView()

    confirm.mockResolvedValueOnce(false)
    await wrapper.get('[data-testid="btn-sales-partner-remove-7"]').trigger('click')
    await flushPromises()
    expect(remove).not.toHaveBeenCalled()

    list.mockResolvedValue({ partners: [], activeDays: 30 })
    await wrapper.get('[data-testid="btn-sales-partner-remove-7"]').trigger('click')
    await flushPromises()
    expect(confirm).toHaveBeenLastCalledWith(expect.objectContaining({ danger: true }))
    expect(remove).toHaveBeenCalledWith(7)
    expect(success).toHaveBeenCalledWith('North Resellers was removed.')
    expect(wrapper.find('[data-testid="sales-partners-empty"]').exists()).toBe(true)
  })

  it('answers a refused removal with the sentence of its code, not the server text', async () => {
    list.mockResolvedValue({ partners: [partner()], activeDays: 30 })
    remove.mockRejectedValue(
      new ApiError(
        409,
        'The partner has customers. Pause it, or move its customers first.',
        'PARTNER_IN_USE'
      )
    )
    const wrapper = await mountView()

    await wrapper.get('[data-testid="btn-sales-partner-remove-7"]').trigger('click')
    await flushPromises()

    expect(error).toHaveBeenCalledWith(
      'This partner still has customers. Pause it, or move its customers first.'
    )
    expect(wrapper.find('[data-testid="row-sales-partner-7"]').exists()).toBe(true)
  })

  it('falls back to one sentence when a failure carries no known code', async () => {
    list.mockResolvedValue({ partners: [partner({ status: 'paused' })], activeDays: 30 })
    update.mockRejectedValue(new ApiError(500, 'SQLSTATE[HY000] connection refused', 'UNEXPECTED'))
    const wrapper = await mountView()

    await wrapper.get('[data-testid="btn-sales-partner-toggle-7"]').trigger('click')
    await flushPromises()

    expect(error).toHaveBeenCalledWith('That did not work. Please try again.')
  })
})
