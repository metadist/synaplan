import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'
import { ApiError } from '@/services/api/httpClient'
import { useManagedAccountConfirm } from '@/composables/useManagedAccountConfirm'

const confirm = vi.fn()

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm }),
}))

/**
 * A change to an account its sign-in manages carries the confirmation. When
 * the server refuses a change the page did not know was to such an account,
 * the administrator is asked once, and the change is sent again.
 */
describe('useManagedAccountConfirm', () => {
  function managedAccount() {
    let api: ReturnType<typeof useManagedAccountConfirm> | undefined
    mount(
      defineComponent({
        setup() {
          api = useManagedAccountConfirm()
          return () => h('div')
        },
      })
    )
    if (!api) throw new Error('not mounted')
    return api
  }

  const refusal = () => new ApiError(409, 'managed', 'MANAGED_ACCOUNT')

  beforeEach(() => {
    confirm.mockReset()
  })

  it('adds the warning and the box only for a managed account', () => {
    const { gate } = managedAccount()

    expect(gate(false)).toEqual({})
    expect(gate(undefined)).toEqual({})
    expect(gate(true).acknowledge).toBe('I understand. Change it anyway.')
    expect(gate(true).notice).toContain('the next sign-in may overwrite this change')
  })

  it('sends the confirmation of an account the admin confirmed', async () => {
    const change = vi.fn().mockResolvedValue('done')

    await expect(managedAccount().run(7, true, change)).resolves.toBe('done')
    expect(change).toHaveBeenCalledOnce()
    expect(change).toHaveBeenCalledWith(7)
    expect(confirm).not.toHaveBeenCalled()
  })

  it('sends none for a local account', async () => {
    const change = vi.fn().mockResolvedValue('done')

    await managedAccount().run(7, false, change)

    expect(change).toHaveBeenCalledWith(undefined)
  })

  it('asks once and sends again when the server says the account is managed', async () => {
    const change = vi.fn().mockRejectedValueOnce(refusal()).mockResolvedValueOnce('done')
    confirm.mockResolvedValue(true)

    await expect(managedAccount().run(7, false, change)).resolves.toBe('done')

    expect(confirm).toHaveBeenCalledOnce()
    expect(confirm.mock.calls[0][0]).toMatchObject({
      title: 'Change a single sign-on account?',
      acknowledge: 'I understand. Change it anyway.',
    })
    expect(change.mock.calls).toEqual([[undefined], [7]])
  })

  it("warns with the action's own notice when it is not an edit", async () => {
    const change = vi.fn().mockRejectedValueOnce(refusal()).mockResolvedValueOnce('deleted')
    confirm.mockResolvedValue(true)

    await managedAccount().run(7, false, change, 'Deleting it here does not remove it there.')

    expect(confirm.mock.calls[0][0]).toMatchObject({
      notice: 'Deleting it here does not remove it there.',
      acknowledge: 'I understand. Change it anyway.',
    })
  })

  it('sends nothing more when the admin cancels', async () => {
    const change = vi.fn().mockRejectedValueOnce(refusal())
    confirm.mockResolvedValue(false)

    await expect(managedAccount().run(7, false, change)).resolves.toBeNull()
    expect(change).toHaveBeenCalledOnce()
  })

  it('passes every other error on, and does not ask twice', async () => {
    const other = new ApiError(500, 'boom', 'internal')
    await expect(managedAccount().run(7, false, vi.fn().mockRejectedValue(other))).rejects.toBe(
      other
    )

    const stillRefused = refusal()
    await expect(
      managedAccount().run(7, true, vi.fn().mockRejectedValue(stillRefused))
    ).rejects.toBe(stillRefused)
    expect(confirm).not.toHaveBeenCalled()
  })
})
