import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import UserLevelGrants from '@/components/people/UserLevelGrants.vue'
import { i18n } from '@/i18n'
import type { AdminUser } from '@/services/api/adminApi'

const { updateUserLevel, removeAdminGrant, confirm } = vi.hoisted(() => ({
  updateUserLevel: vi.fn(),
  removeAdminGrant: vi.fn(),
  confirm: vi.fn(),
}))

vi.mock('@/services/api/adminApi', () => ({
  adminApi: { updateUserLevel, removeAdminGrant },
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm }),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn(), warning: vi.fn(), error: vi.fn() }),
}))

/**
 * The level of an account its sign-in manages changes only after the
 * administrator ticked the box in the same dialog; the request then names
 * the account. A local account is asked as before.
 */
describe('UserLevelGrants', () => {
  function user(managed: boolean): AdminUser {
    return {
      id: 12,
      email: 'person@example.com',
      level: 'NEW',
      type: 'WEB',
      providerId: managed ? 'keycloak' : 'local',
      managed,
      emailVerified: true,
      created: '2026-12-17 10:00:00',
      isAdmin: false,
      locale: 'en',
      grants: [],
    } as unknown as AdminUser
  }

  async function changeTo(target: AdminUser, level: string): Promise<void> {
    const wrapper = mount(UserLevelGrants, { props: { user: target, currentUserId: 1 } })
    await wrapper.get('[data-testid="select-user-level-12"]').setValue(level)
    await flushPromises()
  }

  beforeEach(() => {
    updateUserLevel.mockReset().mockResolvedValue({
      success: true,
      user: { id: 12, email: 'person@example.com', level: 'PRO', grants: [] },
      notice: null,
    })
    confirm.mockReset().mockResolvedValue(true)
  })

  afterEach(() => {
    i18n.global.locale.value = 'en'
  })

  it('asks with the box for a managed account and sends the confirmation', async () => {
    await changeTo(user(true), 'PRO')

    expect(confirm.mock.calls[0][0]).toMatchObject({
      acknowledge: 'I understand. Change it anyway.',
    })
    expect(updateUserLevel).toHaveBeenCalledWith(12, 'PRO', 12)
  })

  it('asks a local account as before and sends no confirmation', async () => {
    await changeTo(user(false), 'PRO')

    expect(confirm.mock.calls[0][0].acknowledge).toBeUndefined()
    expect(updateUserLevel).toHaveBeenCalledWith(12, 'PRO', undefined)
  })

  it('sends nothing when the administrator cancels', async () => {
    confirm.mockResolvedValue(false)

    await changeTo(user(true), 'PRO')

    expect(updateUserLevel).not.toHaveBeenCalled()
  })

  // The source words are declined for a sentence ("über einen Administrator"),
  // so the row must use them in one.
  it.each([
    ['en', 'admin', 'Business through an administrator'],
    ['de', 'admin', 'Business über einen Administrator'],
    ['es', 'directory', 'Business mediante el directorio'],
    // The grant does not record which store sold the level, so no text names one.
    ['en', 'iap', 'Business through an app store'],
    ['de', 'iap', 'Business über einen App-Store'],
    ['es', 'iap', 'Business mediante una tienda de aplicaciones'],
    ['fr', 'iap', "Business via une boutique d'applications"],
    ['tr', 'iap', 'bir uygulama mağazası üzerinden Business'],
  ])('says in %s that a level comes from %s', (locale, source, line) => {
    const target = {
      ...user(false),
      level: 'BUSINESS',
      grants: [{ source, level: 'BUSINESS', reference: null }],
    } as unknown as AdminUser
    i18n.global.locale.value = locale as typeof i18n.global.locale.value

    const wrapper = mount(UserLevelGrants, { props: { user: target, currentUserId: 1 } })

    expect(wrapper.get(`[data-testid="text-level-grant-${source}-12"]`).text()).toBe(line)
  })

  it.each([
    ['its email', 'person@example.com', 'person@example.com'],
    ['its number without an email', null, '#12'],
  ])('names the account by %s before an admin grant is removed', async (_, email, name) => {
    confirm.mockResolvedValue(false)
    const target = {
      ...user(false),
      email,
      level: 'BUSINESS',
      grants: [{ source: 'admin', level: 'BUSINESS', reference: null }],
    } as unknown as AdminUser

    const wrapper = mount(UserLevelGrants, { props: { user: target, currentUserId: 1 } })
    await wrapper.get('[data-testid="btn-remove-admin-grant-12"]').trigger('click')
    await flushPromises()

    expect(confirm.mock.calls[0][0].message).toBe(
      `The admin grant of Business for ${name} is removed. The account then keeps the highest grant that remains.`
    )
    expect(removeAdminGrant).not.toHaveBeenCalled()
  })
})
