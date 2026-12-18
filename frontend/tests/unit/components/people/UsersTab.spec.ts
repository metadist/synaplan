import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const { getUsers } = vi.hoisted(() => ({ getUsers: vi.fn() }))

vi.mock('@/services/api/adminApi', () => ({
  adminApi: { getUsers },
}))

vi.mock('@/services/api/httpClient', () => ({
  getConfigSync: () => ({ features: {}, auth: {} }),
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ user: { id: 1, level: 'ADMIN' } }),
}))

vi.mock('@/composables/useDateFormat', () => ({
  useDateFormat: () => ({ formatDateTime: () => '', formatRelativeTime: () => '3 hours ago' }),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm: vi.fn() }),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn(), error: vi.fn() }),
}))

vi.mock('@/composables/useEscapeKey', () => ({ useEscapeKey: vi.fn() }))

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn() }),
}))

vi.mock('@iconify/vue', () => ({
  Icon: { template: '<i />' },
}))

import UsersTab from '@/components/people/UsersTab.vue'
import { ASSIGNABLE_LEVELS } from '@/utils/accountLevels'

function mountTab() {
  return mount(UsersTab, {
    global: {
      stubs: {
        PeopleLiteracyBar: true,
        UserLevelGrants: true,
        Teleport: true,
        Transition: false,
      },
    },
  })
}

function account(id: number, lastActive: number | null, lastActiveVia: string | null) {
  return {
    id,
    email: `user${id}@example.com`,
    level: 'NEW',
    type: 'WEB',
    providerId: 'local',
    emailVerified: true,
    created: '20261214120000',
    isAdmin: false,
    locale: 'en',
    grants: [],
    lastActive,
    lastActiveVia,
    origin: 'signup',
    originRef: 'email',
  }
}

beforeEach(() => {
  getUsers.mockReset()
  getUsers.mockResolvedValue({ users: [], total: 0, page: 1, limit: 50 })
})

/**
 * The level an administrator gives a new account is chosen by name.
 *
 * The list holds every assignable level, Legacy Pro among them, and a stored
 * code such as LPRO is not something a person should have to read. The value
 * sent to the server stays the code.
 */
describe('UsersTab — the level of a new account', () => {
  it('offers every assignable level by its name and sends its code', async () => {
    const wrapper = mountTab()
    await flushPromises()
    await wrapper.get('[data-testid="btn-add-user"]').trigger('click')

    const options = wrapper.get('[data-testid="select-add-user-level"]').findAll('option')
    expect(options.map((option) => option.attributes('value'))).toEqual([...ASSIGNABLE_LEVELS])
    expect(options.map((option) => option.text())).toEqual([
      'New',
      'EDU',
      'CORE',
      'PRO',
      'Legacy Pro',
      'Team',
      'Business',
    ])
  })
})

describe('UsersTab — when an account was last active', () => {
  it('shows a time for an active account and never for one that was not', async () => {
    getUsers.mockResolvedValue({
      users: [account(2, 1797256800, 'api'), account(3, null, null)],
      total: 2,
      page: 1,
      limit: 50,
    })

    const wrapper = mountTab()
    await flushPromises()

    expect(wrapper.text()).toContain('Last active')
    const active = wrapper.get('[data-testid="user-last-active"]')
    expect(active.text()).toContain('3 hours ago')
    expect(active.text()).toContain('API')
    expect(wrapper.get('[data-testid="user-last-active-never"]').text()).toBe('Never')
  })

  it('loads the first page again in the order the administrator picks', async () => {
    const wrapper = mountTab()
    await flushPromises()
    expect(getUsers).toHaveBeenLastCalledWith(1, 50, '', 'newest', '')

    const select = wrapper.get('[data-testid="select-user-sort"]')
    expect(select.findAll('option').map((option) => option.attributes('value'))).toEqual([
      'newest',
      'lastActive',
      'inactive',
    ])
    expect(select.findAll('option').map((option) => option.text())).toEqual([
      'Newest accounts',
      'Recently active',
      'Inactive first',
    ])

    await select.setValue('inactive')
    await flushPromises()

    expect(getUsers).toHaveBeenLastCalledWith(1, 50, '', 'inactive', '')
  })
})

describe('UsersTab — where an account came from', () => {
  it('shows the origin instead of the sign-in provider', async () => {
    getUsers.mockResolvedValue({
      users: [{ ...account(4, null, null), origin: 'admin', originRef: '1' }],
      total: 1,
      page: 1,
      limit: 50,
    })

    const wrapper = mountTab()
    await flushPromises()

    expect(wrapper.text()).toContain('Origin')
    expect(wrapper.text()).not.toContain('Provider')
    const pill = wrapper.get('[data-testid="user-origin"]')
    expect(pill.attributes('data-origin')).toBe('admin')
    expect(pill.get('[data-testid="user-origin-door"]').text()).toBe('Added by admin #1')
    expect(pill.get('[data-testid="user-origin-sign-in"]').text()).toBe('Sign-in: local')
  })

  it('loads the first page again for the origin the administrator picks', async () => {
    const wrapper = mountTab()
    await flushPromises()

    const select = wrapper.get('[data-testid="select-user-origin"]')
    expect(select.findAll('option').map((option) => option.attributes('value'))).toEqual([
      '',
      'signup',
      'admin',
      'setup',
      'oidc',
      'partner',
      'provisioned',
      'channel',
      'system',
      'unknown',
    ])

    await select.setValue('oidc')
    await flushPromises()

    expect(getUsers).toHaveBeenLastCalledWith(1, 50, '', 'newest', 'oidc')
  })
})

/**
 * Deleting an account its sign-in manages warns first, and the box to tick
 * names that warning, so a screen reader reads it with the box.
 */
describe('UsersTab — deleting an account the sign-in manages', () => {
  async function openDelete(managed: boolean) {
    getUsers.mockResolvedValue({
      users: [{ ...account(5, null, null), providerId: 'keycloak', managed }],
      total: 1,
      page: 1,
      limit: 50,
    })
    const wrapper = mountTab()
    await flushPromises()
    await wrapper.get('[data-testid="btn-delete-user-5"]').trigger('click')
    return wrapper
  }

  it('names the single sign-on notice from the box to tick', async () => {
    const wrapper = await openDelete(true)

    const notice = wrapper.get('[data-testid="delete-user-managed-notice"]')
    const box = wrapper.get('[data-testid="checkbox-delete-confirm"]')
    expect(notice.attributes('id')).toBeTruthy()
    expect(box.attributes('aria-describedby')).toBe(notice.attributes('id'))
  })

  it('shows no notice and names none for an account without single sign-on', async () => {
    const wrapper = await openDelete(false)

    expect(wrapper.find('[data-testid="delete-user-managed-notice"]').exists()).toBe(false)
    expect(
      wrapper.get('[data-testid="checkbox-delete-confirm"]').attributes('aria-describedby')
    ).toBeUndefined()
  })
})
