import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import SetupAdminStep from '@/components/setup/SetupAdminStep.vue'
import { ApiError } from '@/services/api/httpClient'

const createFirstAdmin = vi.fn()

vi.mock('@/services/api/setupApi', () => ({
  createFirstAdmin: (...args: unknown[]) => createFirstAdmin(...args),
}))

async function fillAndSubmit(
  wrapper: ReturnType<typeof mount>,
  email: string,
  password: string,
  confirmation: string
) {
  await wrapper.get('[data-testid="setup-admin-token"]').setValue(' k7qm-2xrd-9htp-wnb4-e3vc ')
  await wrapper.get('[data-testid="setup-admin-email"]').setValue(email)
  await wrapper.get('[data-testid="setup-admin-password"]').setValue(password)
  await wrapper.get('[data-testid="setup-admin-confirm"]').setValue(confirmation)
  await wrapper.get('form').trigger('submit')
  await flushPromises()
}

describe('SetupAdminStep', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    createFirstAdmin.mockResolvedValue({ success: true })
  })

  it('creates the administrator and hands over to the next step', async () => {
    const wrapper = mount(SetupAdminStep)

    await fillAndSubmit(wrapper, ' admin@example.com ', 'Sup3rSecret', 'Sup3rSecret')

    expect(createFirstAdmin).toHaveBeenCalledWith(
      'admin@example.com',
      'Sup3rSecret',
      'k7qm-2xrd-9htp-wnb4-e3vc'
    )
    expect(wrapper.emitted('created')).toHaveLength(1)
  })

  it('catches a mistyped confirmation before it costs a round trip', async () => {
    const wrapper = mount(SetupAdminStep)

    await fillAndSubmit(wrapper, 'admin@example.com', 'Sup3rSecret', 'Sup3rSecrat')

    expect(createFirstAdmin).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="setup-admin-error"]').exists()).toBe(true)
    expect(wrapper.emitted('created')).toBeUndefined()
  })

  it('rejects a password the server would reject anyway', async () => {
    const wrapper = mount(SetupAdminStep)

    await fillAndSubmit(wrapper, 'admin@example.com', 'alllowercase', 'alllowercase')

    expect(createFirstAdmin).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="setup-admin-error"]').exists()).toBe(true)
  })

  it('surfaces the server error and keeps the form usable', async () => {
    createFirstAdmin.mockRejectedValue(new Error('An administrator already exists'))
    const wrapper = mount(SetupAdminStep)

    await fillAndSubmit(wrapper, 'admin@example.com', 'Sup3rSecret', 'Sup3rSecret')

    expect(wrapper.get('[data-testid="setup-admin-error"]').text()).toContain(
      'An administrator already exists'
    )
    expect(wrapper.get('[data-testid="setup-admin-submit"]').attributes('disabled')).toBeUndefined()
    expect(wrapper.emitted('created')).toBeUndefined()
  })

  it('says where the setup token comes from when the server refuses it', async () => {
    createFirstAdmin.mockRejectedValue(
      new ApiError(403, 'Setup token is not valid', 'SETUP_TOKEN_INVALID')
    )
    const wrapper = mount(SetupAdminStep)

    await fillAndSubmit(wrapper, 'admin@example.com', 'Sup3rSecret', 'Sup3rSecret')

    expect(wrapper.get('[data-testid="setup-admin-error"]').text()).toContain('server log')
    expect(wrapper.get('[data-testid="setup-admin-token-command"]').text()).toContain(
      'app:setup:token'
    )
    expect(wrapper.emitted('stale')).toBeUndefined()
  })

  /**
   * A second tab, or a second container in a rollout, submitting while this one
   * is being served. Retriable, and the backend's own wording is English-only,
   * so the visitor has to be told in their language that waiting is the answer.
   */
  it('points at SETUP_TOKEN when the deployment supplies the token', async () => {
    createFirstAdmin.mockRejectedValue(
      new ApiError(403, 'Setup token is not valid', 'SETUP_TOKEN_INVALID')
    )
    const wrapper = mount(SetupAdminStep, { props: { tokenSource: 'environment' } })

    expect(wrapper.get('[data-testid="setup-admin-token-hint"]').text()).toContain(
      'environment variables'
    )
    expect(wrapper.get('[data-testid="setup-admin-token-command"]').text()).toBe('SETUP_TOKEN')
    expect(wrapper.get('[data-testid="setup-admin-token"]').attributes('placeholder')).toBe(
      undefined
    )

    await fillAndSubmit(wrapper, 'admin@example.com', 'Sup3rSecret', 'Sup3rSecret')

    const error = wrapper.get('[data-testid="setup-admin-error"]').text()
    expect(error).toContain('SETUP_TOKEN')
    expect(error).not.toContain('server log')
  })

  /**
   * Coolify fills SETUP_TOKEN with a reference and shows the generated value
   * under its own name. Naming SETUP_TOKEN there sends the operator to copy
   * the reference, which the server refuses.
   */
  it('names the variable the hosting panel shows the value under', async () => {
    createFirstAdmin.mockRejectedValue(
      new ApiError(403, 'Setup token is not valid', 'SETUP_TOKEN_INVALID')
    )
    const wrapper = mount(SetupAdminStep, {
      props: { tokenSource: 'environment', tokenVariable: 'SERVICE_PASSWORD_SETUPTOKEN' },
    })

    expect(wrapper.get('[data-testid="setup-admin-token-command"]').text()).toBe(
      'SERVICE_PASSWORD_SETUPTOKEN'
    )

    await fillAndSubmit(wrapper, 'admin@example.com', 'Sup3rSecret', 'Sup3rSecret')

    expect(wrapper.get('[data-testid="setup-admin-error"]').text()).toContain(
      'the value of SERVICE_PASSWORD_SETUPTOKEN again'
    )
  })

  it('explains a concurrent setup attempt instead of repeating the server prose', async () => {
    createFirstAdmin.mockRejectedValue(
      new ApiError(409, 'Setup is already in progress', 'SETUP_IN_PROGRESS')
    )
    const wrapper = mount(SetupAdminStep)

    await fillAndSubmit(wrapper, 'admin@example.com', 'Sup3rSecret', 'Sup3rSecret')

    const text = wrapper.get('[data-testid="setup-admin-error"]').text()
    expect(text).toContain('Wait a moment')
    expect(text).not.toContain('Setup is already in progress')
    expect(wrapper.emitted('stale')).toBeUndefined()
  })

  /**
   * The wizard is looking at a state the server has moved past. Asking the
   * parent to reload swaps this form for the "already set up, sign in" card —
   * the backend's own answer points at a console command, which is no use to
   * somebody sitting in a browser.
   */
  it('asks the parent to reload when the installation is already set up', async () => {
    createFirstAdmin.mockRejectedValue(
      new ApiError(
        409,
        'This instance already has accounts. Sign in, or reset an administrator password with `php bin/console app:admin:reset-password`.',
        'SETUP_ALREADY_COMPLETED'
      )
    )
    const wrapper = mount(SetupAdminStep)

    await fillAndSubmit(wrapper, 'admin@example.com', 'Sup3rSecret', 'Sup3rSecret')

    const text = wrapper.get('[data-testid="setup-admin-error"]').text()
    expect(text).toContain('Sign in instead')
    expect(text).not.toContain('bin/console')
    expect(wrapper.emitted('stale')).toHaveLength(1)
  })
})
