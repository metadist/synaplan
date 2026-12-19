import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { ApiError } from '@/services/api/httpClient'
import { partner, person } from './fixtures'

const people = vi.fn()
const putPerson = vi.fn()
const removePerson = vi.fn()
const confirm = vi.fn()
const success = vi.fn()
const error = vi.fn()

vi.mock('@/services/api/salesPartnersApi', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/salesPartnersApi')>()),
  salesPartnersApi: {
    people: (...args: unknown[]) => people(...args),
    putPerson: (...args: unknown[]) => putPerson(...args),
    removePerson: (...args: unknown[]) => removePerson(...args),
  },
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success, error }),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm: (...args: unknown[]) => confirm(...args) }),
}))

import SalesPartnerPeoplePanel from '@/components/sales-partners/SalesPartnerPeoplePanel.vue'

const ada = person()
const amy = person({
  id: 32,
  email: 'amy@example.com',
  name: 'Amy',
  via: 'oidc',
  role: 'manager',
  roleVia: 'claim',
})

function page(users = [ada, amy], total = users.length, current = 1) {
  return { users, total, page: current, perPage: 50 }
}

async function mountPanel(props = { partner: partner() }) {
  const wrapper = mount(SalesPartnerPeoplePanel, {
    props,
    global: { stubs: { RouterLink: { template: '<a><slot /></a>' } } },
  })
  await flushPromises()
  return wrapper
}

describe('SalesPartnerPeoplePanel', () => {
  beforeEach(() => {
    for (const mock of [people, putPerson, removePerson, confirm, success, error]) mock.mockReset()
    confirm.mockResolvedValue(true)
    putPerson.mockResolvedValue(undefined)
    removePerson.mockResolvedValue(undefined)
  })

  it('shows a spinner, then the reason when the people cannot be loaded', async () => {
    people.mockReturnValueOnce(new Promise(() => {}))
    const loading = await mountPanel()
    expect(loading.find('[data-testid="partner-people-loading"]').exists()).toBe(true)

    people.mockRejectedValueOnce(new Error('offline'))
    const failed = await mountPanel()
    expect(failed.get('[data-testid="partner-people-error"]').text()).toContain(
      'The people of this partner could not be loaded.'
    )

    people.mockResolvedValue(page())
    await failed.get('[data-testid="btn-partner-people-retry"]').trigger('click')
    await flushPromises()
    expect(failed.find('[data-testid="table-partner-people"]').exists()).toBe(true)
  })

  it('says so when the partner has no customers yet', async () => {
    people.mockResolvedValue(page([]))
    const wrapper = await mountPanel()

    expect(people).toHaveBeenCalledWith(7, 1)
    expect(wrapper.get('[data-testid="partner-people-empty"]').text()).toContain(
      'This partner has no customers yet.'
    )
  })

  it('lists door, role and who gave the role', async () => {
    people.mockResolvedValue(page())
    const wrapper = await mountPanel()

    expect(wrapper.get('h2').text()).toBe('People of North Resellers')
    const first = wrapper.get('[data-testid="row-partner-person-0"]')
    expect(first.text()).toContain('ada@example.com')
    expect(first.get('[data-door="admin"]').text()).toBe('Administrator')
    expect(first.get('[data-role="customer"]').text()).toBe('Customer')
    expect(first.find('[data-testid="role-source"]').exists()).toBe(false)

    const second = wrapper.get('[data-testid="row-partner-person-1"]')
    expect(second.get('[data-door="oidc"]').text()).toBe('Partner sign-in')
    expect(second.get('[data-role="manager"]').text()).toBe('Manager')
    expect(second.get('[data-testid="role-source"]').text()).toBe("From the partner's sign-in")
  })

  it('does not offer to take out an account of the partner sign-in, and says why', async () => {
    people.mockResolvedValue(page())
    const wrapper = await mountPanel()

    expect(wrapper.find('[data-testid="btn-partner-person-remove-31"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="btn-partner-person-remove-32"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="hint-partner-oidc"]').text()).toContain(
      "came through the partner's own sign-in"
    )
  })

  it('has no sign-in hint when no account came through the sign-in', async () => {
    people.mockResolvedValue(page([ada]))
    const wrapper = await mountPanel()

    expect(wrapper.find('[data-testid="hint-partner-oidc"]').exists()).toBe(false)
  })

  it('makes a customer a manager after a confirmation and tells the page', async () => {
    people.mockResolvedValue(page())
    const wrapper = await mountPanel()
    const button = wrapper.get('[data-testid="btn-partner-person-role-31"]')
    expect(button.text()).toBe('Make manager')

    confirm.mockResolvedValueOnce(false)
    await button.trigger('click')
    await flushPromises()
    expect(putPerson).not.toHaveBeenCalled()

    await button.trigger('click')
    await flushPromises()
    expect(putPerson).toHaveBeenCalledWith(7, 'ada@example.com', 'manager')
    expect(success).toHaveBeenCalledWith('ada@example.com is now a manager.')
    expect(wrapper.emitted('changed')).toHaveLength(1)
    expect(people).toHaveBeenCalledTimes(2)
  })

  it('keeps the list on screen and says so when the refresh after a change fails', async () => {
    people.mockResolvedValueOnce(page())
    people.mockRejectedValueOnce(new Error('offline'))
    const wrapper = await mountPanel()

    await wrapper.get('[data-testid="btn-partner-person-remove-31"]').trigger('click')
    await flushPromises()

    expect(error).toHaveBeenCalledWith('The people of this partner could not be loaded.')
    expect(wrapper.find('[data-testid="table-partner-people"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="partner-people-error"]').exists()).toBe(false)
  })

  it('warns that a role from the sign-in comes back before taking it away', async () => {
    people.mockResolvedValue(page())
    const wrapper = await mountPanel()
    const button = wrapper.get('[data-testid="btn-partner-person-role-32"]')
    expect(button.text()).toBe('Make customer')

    await button.trigger('click')
    await flushPromises()

    expect(confirm).toHaveBeenCalledWith(
      expect.objectContaining({ message: expect.stringContaining('comes back by itself') })
    )
    expect(putPerson).toHaveBeenCalledWith(7, 'amy@example.com', 'customer')
  })

  it('takes a role an administrator gave back without asking', async () => {
    people.mockResolvedValue(page([person({ role: 'manager', roleVia: 'admin' })]))
    const wrapper = await mountPanel()

    await wrapper.get('[data-testid="btn-partner-person-role-31"]').trigger('click')
    await flushPromises()

    expect(confirm).not.toHaveBeenCalled()
    expect(putPerson).toHaveBeenCalledWith(7, 'ada@example.com', 'customer')
    expect(success).toHaveBeenCalledWith('ada@example.com is a customer again.')
  })

  it('takes an account out only after a danger confirmation', async () => {
    people.mockResolvedValue(page())
    const wrapper = await mountPanel()

    confirm.mockResolvedValueOnce(false)
    await wrapper.get('[data-testid="btn-partner-person-remove-31"]').trigger('click')
    await flushPromises()
    expect(removePerson).not.toHaveBeenCalled()

    await wrapper.get('[data-testid="btn-partner-person-remove-31"]').trigger('click')
    await flushPromises()
    expect(confirm).toHaveBeenLastCalledWith(expect.objectContaining({ danger: true }))
    expect(removePerson).toHaveBeenCalledWith(7, 31)
    expect(success).toHaveBeenCalledWith('ada@example.com was taken out.')
    expect(wrapper.emitted('changed')).toHaveLength(1)
  })

  it('answers a refused change with the sentence of its code, not the server text', async () => {
    people.mockResolvedValue(page())
    removePerson.mockRejectedValue(
      new ApiError(409, 'The account signs in through its partner.', 'PARTNER_SET_BY_SIGN_IN')
    )
    const wrapper = await mountPanel()

    await wrapper.get('[data-testid="btn-partner-person-remove-31"]').trigger('click')
    await flushPromises()

    expect(error).toHaveBeenCalledWith(
      'This account signs in through a partner and stays with that partner. It cannot be moved or taken out here.'
    )
    expect(wrapper.emitted('changed')).toBeUndefined()
  })

  it('adds an account by email with the chosen role', async () => {
    people.mockResolvedValue(page([]))
    const wrapper = await mountPanel()
    const add = wrapper.get('[data-testid="btn-partner-person-add"]')
    expect(add.attributes('disabled')).toBeDefined()

    await wrapper.get('[data-testid="input-partner-person-email"]').setValue(' new@example.com ')
    await wrapper.get('[data-testid="select-partner-person-role"]').setValue('manager')
    await wrapper.get('[data-testid="form-partner-add-person"]').trigger('submit')
    await flushPromises()

    expect(putPerson).toHaveBeenCalledWith(7, 'new@example.com', 'manager')
    expect(success).toHaveBeenCalledWith('new@example.com is now with this partner.')
    expect(wrapper.emitted('changed')).toHaveLength(1)
    const email = wrapper.get<HTMLInputElement>('[data-testid="input-partner-person-email"]')
    expect(email.element.value).toBe('')
  })

  it('shows the sentence of a refused add next to the form and keeps the address', async () => {
    people.mockResolvedValue(page([]))
    putPerson.mockRejectedValue(new ApiError(409, 'The partner is paused.', 'PARTNER_PAUSED'))
    const wrapper = await mountPanel({ partner: partner({ status: 'paused' }) })

    expect(wrapper.get('[data-testid="hint-partner-paused"]').text()).toContain(
      'This partner is paused.'
    )
    await wrapper.get('[data-testid="input-partner-person-email"]').setValue('new@example.com')
    await wrapper.get('[data-testid="form-partner-add-person"]').trigger('submit')
    await flushPromises()

    expect(wrapper.get('[data-testid="text-partner-person-error"]').text()).toBe(
      'This partner is paused and takes no new customers. Resume it first.'
    )
    expect(wrapper.text()).not.toContain('The partner is paused.')
    const email = wrapper.get<HTMLInputElement>('[data-testid="input-partner-person-email"]')
    expect(email.element.value).toBe('new@example.com')
    expect(wrapper.emitted('changed')).toBeUndefined()
  })

  it('pages through a long list', async () => {
    people.mockResolvedValue(page([ada], 120))
    const wrapper = await mountPanel()
    expect(wrapper.get('[data-testid="text-partner-people-page"]').text()).toBe('Page 1 of 3')

    people.mockResolvedValue(page([amy], 120, 2))
    await wrapper.get('[data-testid="btn-partner-people-next"]').trigger('click')
    await flushPromises()

    expect(people).toHaveBeenLastCalledWith(7, 2)
    expect(wrapper.get('[data-testid="text-partner-people-page"]').text()).toBe('Page 2 of 3')
  })

  it('shows the last page that holds somebody when the list shrank past the asked page', async () => {
    people.mockResolvedValue(page([ada], 51))
    const wrapper = await mountPanel()

    // Another administrator took an account out: page 2 is past the end now.
    people.mockResolvedValueOnce(page([], 50, 2)).mockResolvedValueOnce(page([ada, amy], 50, 1))
    await wrapper.get('[data-testid="btn-partner-people-next"]').trigger('click')
    await flushPromises()

    expect(people.mock.calls.map(([, at]) => at)).toEqual([1, 2, 1])
    expect(wrapper.find('[data-testid="partner-people-empty"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="table-partner-people"]').text()).toContain('amy@example.com')
  })

  it('loads the first page of another partner when the selection changes', async () => {
    people.mockResolvedValue(page())
    const wrapper = await mountPanel()

    await wrapper.setProps({ partner: partner({ id: 9, name: 'South' }) })
    await flushPromises()

    expect(people).toHaveBeenLastCalledWith(9, 1)
    expect(wrapper.get('h2').text()).toBe('People of South')
  })

  it('closes on request', async () => {
    people.mockResolvedValue(page())
    const wrapper = await mountPanel()

    await wrapper.get('[data-testid="btn-partner-people-close"]').trigger('click')

    expect(wrapper.emitted('close')).toHaveLength(1)
  })
})
