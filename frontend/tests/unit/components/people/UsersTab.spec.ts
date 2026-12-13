import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

/**
 * The level an administrator gives a new account is chosen by name.
 *
 * The list holds every assignable level, Legacy Pro among them, and a stored
 * code such as LPRO is not something a person should have to read. The value
 * sent to the server stays the code.
 */

vi.mock('@/services/api/adminApi', () => ({
  adminApi: { getUsers: vi.fn().mockResolvedValue({ users: [], total: 0 }) },
}))

vi.mock('@/services/api/httpClient', () => ({
  getConfigSync: () => ({ features: {}, auth: {} }),
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ user: { id: 1, level: 'ADMIN' } }),
}))

vi.mock('@/composables/useDateFormat', () => ({
  useDateFormat: () => ({ formatDateTime: () => '' }),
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

describe('UsersTab — the level of a new account', () => {
  it('offers every assignable level by its name and sends its code', async () => {
    const wrapper = mount(UsersTab, {
      global: {
        stubs: {
          PeopleLiteracyBar: true,
          UserLevelGrants: true,
          Teleport: true,
          Transition: false,
        },
      },
    })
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
