import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import ConnectionsConfiguration from '@/components/config/ConnectionsConfiguration.vue'
import type { ConnectionItem } from '@/services/api/connectionsApi'

const {
  mockList,
  mockTest,
  mockUpdate,
  mockRemove,
  mockStatus,
  mockAuthorizeUrl,
  mockDropboxStatus,
  mockDropboxAuthorizeUrl,
  mockSuccess,
  mockError,
  mockConfirm,
  mockReplace,
  isAdmin,
  route,
} = vi.hoisted(() => ({
  mockList: vi.fn(),
  mockTest: vi.fn(),
  mockUpdate: vi.fn(),
  mockRemove: vi.fn(),
  mockStatus: vi.fn(),
  mockAuthorizeUrl: vi.fn(),
  mockDropboxStatus: vi.fn(),
  mockDropboxAuthorizeUrl: vi.fn(),
  mockSuccess: vi.fn(),
  mockError: vi.fn(),
  mockConfirm: vi.fn(),
  mockReplace: vi.fn(),
  isAdmin: { value: false },
  route: { query: {} as Record<string, string> },
}))

const mockOpenConsent = vi.hoisted(() => vi.fn())
vi.mock('@/services/api/connectorConsent', () => ({ openConsent: mockOpenConsent }))
vi.mock('@/services/api/connectionsApi', () => ({
  connectionsApi: { list: mockList, test: mockTest, update: mockUpdate, remove: mockRemove },
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm: mockConfirm }),
}))

vi.mock('@/services/api/m365Api', () => ({
  m365Api: { status: mockStatus, authorizeUrl: mockAuthorizeUrl },
}))

vi.mock('@/services/api/dropboxApi', () => ({
  dropboxApi: { status: mockDropboxStatus, authorizeUrl: mockDropboxAuthorizeUrl },
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: mockSuccess, error: mockError }),
}))

vi.mock('vue-router', () => ({
  useRoute: () => route,
  useRouter: () => ({ push: vi.fn(), replace: mockReplace }),
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ isAdmin: isAdmin.value }),
}))

function connection(overrides: Partial<ConnectionItem> = {}): ConnectionItem {
  return {
    id: '4',
    source: 'registry',
    type: 'm365',
    name: 'ada@contoso.com',
    status: 'connected',
    last_checked: null,
    has_secret: true,
    ...overrides,
  }
}

const mountPage = async (provider: 'm365' | 'dropbox' | 'dav' = 'm365') => {
  const wrapper = mount(ConnectionsConfiguration, {
    props: { provider },
    global: {
      stubs: {
        Icon: true,
        // Keeps `to` inspectable: the admin hint is only useful if it lands on
        // the Microsoft 365 section, not on the default settings tab.
        RouterLink: {
          props: ['to'],
          template: '<a :data-to="JSON.stringify(to)"><slot /></a>',
        },
      },
    },
  })
  await flushPromises()
  return wrapper
}

describe('ConnectionsConfiguration', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockList.mockResolvedValue([])
    mockStatus.mockResolvedValue({ available: false, redirectUri: '' })
    mockDropboxStatus.mockResolvedValue({ available: false, redirectUri: '' })
    isAdmin.value = false
    route.query = {}
    mockOpenConsent.mockResolvedValue(true)
  })

  it('shows only the provider of its app page, even with an empty list', async () => {
    const wrapper = await mountPage()
    expect(wrapper.get('[data-testid="connections-empty"]').text()).toContain('Nothing connected')
    expect(wrapper.find('[data-testid="provider-m365"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="provider-dropbox"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Mailbox (IMAP)')
  })

  it('lists only the connections of its provider', async () => {
    mockList.mockResolvedValue([
      connection({ id: '1', type: 'm365', name: 'ada@contoso.com' }),
      connection({ id: '2', type: 'dropbox', name: 'ada@example.com' }),
    ])
    const wrapper = await mountPage('dropbox')
    expect(wrapper.text()).toContain('ada@example.com')
    expect(wrapper.text()).not.toContain('ada@contoso.com')
  })

  it('explains why Microsoft 365 cannot be connected yet, and points admins at the setting', async () => {
    const wrapper = await mountPage()
    expect(wrapper.find('[data-testid="btn-connect-m365"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="provider-m365"]').text()).toContain('Not available yet')
    expect(wrapper.get('[data-testid="provider-m365"]').text()).toContain(
      'Ask an administrator to enable it.'
    )

    isAdmin.value = true
    const adminWrapper = await mountPage()
    const m365Card = adminWrapper.get('[data-testid="provider-m365"]')
    expect(m365Card.text()).toContain('Set it up in system settings.')
    expect(JSON.parse(m365Card.get('a').attributes('data-to') ?? '{}')).toEqual({
      path: '/admin/config',
      query: { tab: 'channels', section: 'm365' },
    })
  })

  it('sends the user to Microsoft when the connector is configured', async () => {
    mockStatus.mockResolvedValue({ available: true, redirectUri: 'https://app/callback' })
    mockAuthorizeUrl.mockResolvedValue('https://login.microsoftonline.com/authorize')

    const wrapper = await mountPage()
    await wrapper.get('[data-testid="btn-connect-m365"]').trigger('click')
    await flushPromises()

    expect(mockOpenConsent).toHaveBeenCalledWith('https://login.microsoftonline.com/authorize')
  })

  it('reports the tester’s own reason instead of a generic failure', async () => {
    mockList.mockResolvedValue([connection()])
    mockTest.mockResolvedValue({
      connection: connection({ status: 'reauth_required' }),
      succeeded: false,
      error: 'Microsoft rejected the saved sign-in.',
      account: null,
    })

    const wrapper = await mountPage()
    await wrapper.get('[data-testid="btn-test-connection"]').trigger('click')
    await flushPromises()

    expect(mockError).toHaveBeenCalledWith('Microsoft rejected the saved sign-in.')
    expect(wrapper.text()).toContain('Reconnect')
  })

  it('names the signed-in account when a test succeeds', async () => {
    mockList.mockResolvedValue([connection()])
    mockTest.mockResolvedValue({
      connection: connection(),
      succeeded: true,
      error: null,
      account: 'ada@contoso.com',
    })

    const wrapper = await mountPage()
    await wrapper.get('[data-testid="btn-test-connection"]').trigger('click')
    await flushPromises()

    expect(mockSuccess).toHaveBeenCalledWith(
      expect.stringContaining('signed in as ada@contoso.com')
    )
  })

  it('lets the user edit and remove a registry connection', async () => {
    const dav = connection({
      id: '1',
      type: 'webdav',
      name: 'nextcloud folder',
      config: {
        base_url: 'http://nextcloud/remote.php/dav/files/admin',
        username: 'admin',
        folder: 'Synaplan',
      },
    })
    mockList.mockResolvedValue([dav])
    mockConfirm.mockResolvedValue(true)
    mockRemove.mockResolvedValue(undefined)

    const wrapper = await mountPage('dav')
    expect(wrapper.find('[data-testid="btn-edit-connection"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="btn-delete-connection"]').exists()).toBe(true)

    await wrapper.get('[data-testid="btn-delete-connection"]').trigger('click')
    await flushPromises()

    expect(mockConfirm).toHaveBeenCalled()
    expect(mockRemove).toHaveBeenCalledWith('1')
    expect(wrapper.find('[data-testid="connection-row"]').exists()).toBe(false)
  })

  it('saves a renamed Nextcloud folder without requiring a new app password', async () => {
    const dav = connection({
      id: '1',
      type: 'webdav',
      name: 'nextcloud folder',
      config: {
        base_url: 'http://nextcloud/remote.php/dav/files/admin',
        username: 'admin',
        folder: 'Synaplan',
      },
    })
    mockList.mockResolvedValue([dav])
    mockUpdate.mockResolvedValue({ ...dav, name: 'Work files' })
    mockTest.mockResolvedValue({
      connection: { ...dav, name: 'Work files', status: 'connected' },
      succeeded: true,
      error: null,
      account: 'admin',
    })

    const wrapper = await mountPage('dav')
    await wrapper.get('[data-testid="btn-edit-connection"]').trigger('click')
    await wrapper.get('[data-testid="connection-edit-name"]').setValue('Work files')
    await wrapper.get('[data-testid="connection-edit-form"]').trigger('submit')
    await flushPromises()

    expect(mockUpdate).toHaveBeenCalledWith('1', {
      name: 'Work files',
      config: {
        base_url: 'http://nextcloud/remote.php/dav/files/admin',
        username: 'admin',
        folder: 'Synaplan',
      },
    })
    expect(mockTest).toHaveBeenCalledWith('1')
  })

  describe('editing a cloud connection', () => {
    const NEXTCLOUD = 'https://cloud.example.com/remote.php/dav/files/ada'
    const OPENCLOUD = 'https://cloud.example.com/remote.php/webdav'
    const OTHER = 'https://dav.example.com/storage/ada'
    const CALENDAR = 'https://cloud.example.com/remote.php/dav/calendars/ada/work'

    type Stored = { type?: string; base_url: string; channel?: string; username?: string }

    const openForm = async ({ type = 'webdav', ...config }: Stored) => {
      const dav = connection({
        id: '1',
        type,
        name: 'Cloud',
        config: { username: 'ada', ...config },
      })
      mockList.mockResolvedValue([dav])
      mockUpdate.mockResolvedValue(dav)
      mockTest.mockResolvedValue({ connection: dav, succeeded: true, error: null, account: 'ada' })

      const wrapper = await mountPage('dav')
      await wrapper.get('[data-testid="btn-edit-connection"]').trigger('click')
      return wrapper
    }

    /** Edits one stored connection and returns the config the save sends. */
    const saveEdited = async (
      stored: Stored,
      fields: Record<string, string>
    ): Promise<Record<string, unknown>> => {
      const wrapper = await openForm(stored)
      for (const [field, value] of Object.entries(fields)) {
        await wrapper.get(`[data-testid="connection-edit-${field}"]`).setValue(value)
      }
      await wrapper.get('[data-testid="connection-edit-form"]').trigger('submit')
      await flushPromises()

      return mockUpdate.mock.calls[0][1].config
    }

    it.each([
      ['OpenCloud', { base_url: OPENCLOUD, channel: 'opencloud' }],
      ['another WebDAV server', { base_url: OTHER, channel: 'folder' }],
      ['OpenCloud without a stored channel', { base_url: OPENCLOUD }],
      ['another WebDAV server without a stored channel', { base_url: OTHER }],
      [
        'Nextcloud with a login that is not the user in the address',
        { base_url: NEXTCLOUD, channel: 'folder', username: 'ada@example.com' },
      ],
      ['a calendar', { type: 'caldav', base_url: CALENDAR, channel: 'calendar' }],
    ])('keeps address and login of %s on a rename', async (_label, stored) => {
      const config = await saveEdited(stored, { name: 'Work files' })

      expect(config.base_url).toBe(stored.base_url)
      expect(config.username).toBe('username' in stored ? stored.username : 'ada')
    })

    it.each([
      [
        'Nextcloud',
        { base_url: NEXTCLOUD, channel: 'nextcloud' },
        { server: 'https://new.example.com/' },
        'https://new.example.com/remote.php/dav/files/ada',
      ],
      [
        'OpenCloud',
        { base_url: OPENCLOUD, channel: 'opencloud-2' },
        { server: 'https://new.example.com/' },
        'https://new.example.com/remote.php/webdav',
      ],
      [
        'another WebDAV server',
        { base_url: OTHER, channel: 'folder' },
        { server: 'https://new.example.com/storage/ada' },
        'https://new.example.com/storage/ada',
      ],
      [
        'a calendar',
        {
          type: 'caldav',
          base_url: CALENDAR,
          channel: 'calendar',
          username: 'ada@example.com',
        },
        { server: 'https://new.example.com', calendar: 'home' },
        'https://new.example.com/remote.php/dav/calendars/ada/home',
      ],
    ])('keeps the address form of %s on a new server', async (_label, stored, fields, expected) => {
      expect((await saveEdited(stored, fields)).base_url).toBe(expected)
    })

    it.each([
      ['Nextcloud', NEXTCLOUD, 'nextcloud', 'https://cloud.example.com/remote.php/dav/files/grace'],
      ['OpenCloud', OPENCLOUD, 'opencloud', OPENCLOUD],
      ['another WebDAV server', OTHER, 'folder', OTHER],
      ['a Nextcloud address typed in full', NEXTCLOUD, 'folder-2', NEXTCLOUD],
    ])('changes the user of %s', async (_label, base_url, channel, expected) => {
      const config = await saveEdited({ base_url, channel }, { username: 'grace' })

      expect(config.username).toBe('grace')
      expect(config.base_url).toBe(expected)
    })

    it.each([
      ['Nextcloud', NEXTCLOUD, 'nextcloud', 'https://cloud.example.com', 'Server address'],
      ['OpenCloud', OPENCLOUD, 'opencloud', 'https://cloud.example.com', 'Server address'],
      ['a typed address', NEXTCLOUD, 'folder', NEXTCLOUD, 'WebDAV address (full URL)'],
      [
        'an address an earlier edit damaged',
        `${OPENCLOUD}/remote.php/dav/files/ada`,
        'opencloud',
        `${OPENCLOUD}/remote.php/dav/files/ada`,
        'WebDAV address (full URL)',
      ],
    ])('shows %s the way it was entered', async (_label, base_url, channel, shown, label) => {
      const wrapper = await openForm({ base_url, channel })
      const field = wrapper.get('[data-testid="connection-edit-server"]')

      expect((field.element as HTMLInputElement).value).toBe(shown)
      expect(field.element.closest('label')?.textContent).toContain(label)
    })

    it('lets the user correct an address an earlier edit damaged', async () => {
      const config = await saveEdited(
        { base_url: `${OPENCLOUD}/remote.php/dav/files/ada`, channel: 'opencloud' },
        { server: OPENCLOUD }
      )

      expect(config.base_url).toBe(OPENCLOUD)
    })

    it('saves the calendar it shows when the stored address names none', async () => {
      const config = await saveEdited(
        { type: 'caldav', base_url: 'https://cloud.example.com/remote.php/dav/calendars/ada/' },
        {}
      )

      expect(config.base_url).toBe(
        'https://cloud.example.com/remote.php/dav/calendars/ada/personal'
      )
    })
  })

  it('turns the callback result into a message and clears it from the URL', async () => {
    route.query = { m365: 'error', reason: 'access_denied' }
    await mountPage()

    expect(mockError).toHaveBeenCalledWith(expect.stringContaining('cancelled'))
    expect(mockReplace).toHaveBeenCalledWith({ query: {} })
  })

  it('names a personal Microsoft account instead of calling it a cancellation', async () => {
    route.query = { m365: 'error', reason: 'personal_account' }
    await mountPage()

    expect(mockError).toHaveBeenCalledWith(expect.stringContaining('personal account'))
  })

  it('names missing admin consent instead of calling it a cancellation', async () => {
    route.query = { m365: 'error', reason: 'admin_consent' }
    await mountPage()

    expect(mockError).toHaveBeenCalledWith(expect.stringContaining('administrator'))
  })

  it('states Microsoft account preconditions before the user leaves the page', async () => {
    mockStatus.mockResolvedValue({ available: true, redirectUri: 'https://app/callback' })
    const wrapper = await mountPage()

    expect(wrapper.get('[data-testid="m365-preconditions"]').text()).toContain(
      'Use a work or school account'
    )
  })

  it('explains why Dropbox cannot be connected yet, and points admins at the setting', async () => {
    const wrapper = await mountPage('dropbox')
    expect(wrapper.find('[data-testid="btn-connect-dropbox"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="provider-dropbox"]').text()).toContain('Not available yet')

    isAdmin.value = true
    const adminWrapper = await mountPage('dropbox')
    const card = adminWrapper.get('[data-testid="provider-dropbox"]')
    expect(JSON.parse(card.get('a').attributes('data-to') ?? '{}')).toEqual({
      path: '/admin/config',
      query: { tab: 'channels', section: 'dropbox' },
    })
  })

  it('sends the user to Dropbox when the connector is configured', async () => {
    mockDropboxStatus.mockResolvedValue({ available: true, redirectUri: 'https://app/callback' })
    mockDropboxAuthorizeUrl.mockResolvedValue('https://www.dropbox.com/oauth2/authorize')

    const wrapper = await mountPage('dropbox')
    await wrapper.get('[data-testid="btn-connect-dropbox"]').trigger('click')
    await flushPromises()

    expect(mockOpenConsent).toHaveBeenCalledWith('https://www.dropbox.com/oauth2/authorize')
  })

  it('shows the connected Dropbox account on the provider card', async () => {
    mockDropboxStatus.mockResolvedValue({ available: true, redirectUri: 'https://app/callback' })
    mockList.mockResolvedValue([
      connection({ id: '9', type: 'dropbox', name: 'ada@example.com', status: 'connected' }),
    ])

    const wrapper = await mountPage('dropbox')
    expect(wrapper.get('[data-testid="dropbox-connected-hint"]').text()).toContain(
      'ada@example.com'
    )
    expect(wrapper.get('[data-testid="btn-connect-dropbox"]').text()).toContain(
      'Connect another account'
    )
  })

  it('turns the Dropbox callback result into a message and clears it from the URL', async () => {
    route.query = { dropbox: 'connected' }
    await mountPage('dropbox')

    expect(mockSuccess).toHaveBeenCalledWith(expect.stringContaining('Dropbox is connected'))
    expect(mockReplace).toHaveBeenCalledWith({ query: {} })
  })
})
