import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { ApiError } from '@/services/api/httpClient'
import type { SalesPartner } from '@/services/api/salesPartnersApi'
import { partner } from './fixtures'

const create = vi.fn()
const update = vi.fn()
const success = vi.fn()

vi.mock('@/services/api/salesPartnersApi', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/salesPartnersApi')>()),
  salesPartnersApi: {
    create: (...args: unknown[]) => create(...args),
    update: (...args: unknown[]) => update(...args),
  },
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success, error: vi.fn() }),
}))

import SalesPartnerFormDialog from '@/components/sales-partners/SalesPartnerFormDialog.vue'

let wrapper: VueWrapper | null = null

async function openDialog(editing: SalesPartner | null) {
  wrapper = mount(SalesPartnerFormDialog, {
    props: { open: false, partner: editing },
    attachTo: document.body,
    global: { stubs: { teleport: true } },
  })
  await wrapper.setProps({ open: true })
  await flushPromises()
  return wrapper
}

async function fill(dialog: VueWrapper, field: string, value: string) {
  await dialog.get(`[data-testid="input-sales-partner-${field}"]`).setValue(value)
}

async function submit(dialog: VueWrapper) {
  await dialog.get('form').trigger('submit')
  await flushPromises()
}

describe('SalesPartnerFormDialog', () => {
  beforeEach(() => {
    for (const mock of [create, update, success]) mock.mockReset()
  })

  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
  })

  it('adds a partner with slug and name, and the optional fields only when filled', async () => {
    create.mockResolvedValue(partner())
    const dialog = await openDialog(null)

    await fill(dialog, 'slug', 'north')
    await fill(dialog, 'name', ' North Resellers ')
    await submit(dialog)

    expect(create).toHaveBeenCalledWith({ slug: 'north', name: 'North Resellers' })
    expect(success).toHaveBeenCalledWith('Partner added.')
    expect(dialog.emitted('saved')).toHaveLength(1)
    expect(dialog.emitted('close')).toHaveLength(1)
  })

  it('sends the distributor and the affiliate reference when given', async () => {
    create.mockResolvedValue(partner())
    const dialog = await openDialog(null)

    await fill(dialog, 'slug', 'north')
    await fill(dialog, 'name', 'North Resellers')
    await fill(dialog, 'distributor', 'dist@example.com')
    await fill(dialog, 'affiliate', 'north-2026')
    await submit(dialog)

    expect(create).toHaveBeenCalledWith({
      slug: 'north',
      name: 'North Resellers',
      distributorEmail: 'dist@example.com',
      affiliateRef: 'north-2026',
    })
  })

  it('refuses a slug the server would refuse before asking it', async () => {
    const dialog = await openDialog(null)

    await fill(dialog, 'slug', 'North Resellers')
    await fill(dialog, 'name', 'North Resellers')
    await submit(dialog)

    expect(create).not.toHaveBeenCalled()
    expect(dialog.get('[data-testid="text-sales-partner-form-error"]').text()).toContain(
      'The short name takes 1 to 32 lower-case letters'
    )
  })

  it('asks for a name', async () => {
    const dialog = await openDialog(null)

    await fill(dialog, 'slug', 'north')
    await submit(dialog)

    expect(create).not.toHaveBeenCalled()
    expect(dialog.get('[data-testid="text-sales-partner-form-error"]').text()).toBe('Enter a name.')
  })

  it('shows the sentence of a refusal code in the form, not the server text', async () => {
    create.mockRejectedValue(new ApiError(409, 'A partner with this slug exists.', 'PARTNER_TAKEN'))
    const dialog = await openDialog(null)

    await fill(dialog, 'slug', 'north')
    await fill(dialog, 'name', 'North Resellers')
    await submit(dialog)

    const error = dialog.get('[data-testid="text-sales-partner-form-error"]')
    expect(error.text()).toBe(
      'Another partner already uses this short name or affiliate reference.'
    )
    expect(dialog.text()).not.toContain('A partner with this slug exists.')
    expect(dialog.emitted('close')).toBeUndefined()
    expect(dialog.emitted('saved')).toBeUndefined()
  })

  it('edits name, distributor and affiliate reference, and keeps the slug', async () => {
    const north = partner({
      affiliateRef: 'north-2026',
      distributor: { id: 2, email: 'dist@example.com', signsInThrough: null },
    })
    update.mockResolvedValue(north)
    const dialog = await openDialog(north)

    expect(dialog.find('[data-testid="input-sales-partner-slug"]').exists()).toBe(false)
    const name = dialog.get<HTMLInputElement>('[data-testid="input-sales-partner-name"]')
    expect(name.element.value).toBe('North Resellers')

    await fill(dialog, 'name', 'North Partners')
    await submit(dialog)

    // Only what changed: an untouched distributor is not looked up again.
    expect(update).toHaveBeenCalledWith(7, { name: 'North Partners' })
    expect(success).toHaveBeenCalledWith('Partner saved.')
    expect(dialog.emitted('saved')).toHaveLength(1)
  })

  it('clears the distributor and the affiliate reference with an empty field', async () => {
    const north = partner({
      affiliateRef: 'north-2026',
      distributor: { id: 2, email: 'dist@example.com', signsInThrough: null },
    })
    update.mockResolvedValue(north)
    const dialog = await openDialog(north)

    await fill(dialog, 'distributor', '')
    await fill(dialog, 'affiliate', '')
    await submit(dialog)

    expect(update).toHaveBeenCalledWith(7, { distributorEmail: null, affiliateRef: null })
  })

  it('closes without a request when nothing changed', async () => {
    const dialog = await openDialog(partner())

    await submit(dialog)

    expect(update).not.toHaveBeenCalled()
    expect(dialog.emitted('saved')).toBeUndefined()
    expect(dialog.emitted('close')).toHaveLength(1)
  })

  it('names a distributor address no account has', async () => {
    update.mockRejectedValue(
      new ApiError(404, 'No account has this address.', 'PARTNER_ACCOUNT_NOT_FOUND')
    )
    const dialog = await openDialog(partner())

    await fill(dialog, 'distributor', 'nobody@example.com')
    await submit(dialog)

    expect(dialog.get('[data-testid="text-sales-partner-form-error"]').text()).toBe(
      'No matching account was found. Check the email address.'
    )
  })
})
