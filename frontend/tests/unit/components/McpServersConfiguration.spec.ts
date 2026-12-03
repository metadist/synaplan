import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import McpServersConfiguration from '@/components/config/McpServersConfiguration.vue'

/**
 * The "task usage" panel closes the worst MCP onboarding gap: a connected
 * server does NOTHING until at least one routing topic opts in via its
 * `tool_mcp` prompt metadata. The panel must (a) warn when servers are
 * connected but unused, and (b) let the user flip the per-task opt-in right
 * on the connections page.
 */

const mockServer = {
  id: 3,
  name: 'Knowledge Base One',
  url: 'https://web.synaplan.com/mcp',
  auth_header: 'X-API-Key',
  has_auth_token: true,
  enabled: true,
}

const defaultPrompt = (overrides: Record<string, unknown> = {}) => ({
  id: 1,
  topic: 'general',
  name: 'General Chat',
  shortDescription: 'Default chat topic',
  prompt: 'You are a helpful assistant.',
  language: 'en',
  isDefault: true,
  isUserOverride: false,
  selectionRules: null,
  metadata: { aiModel: 0, tool_files: true },
  ...overrides,
})

const {
  mockList,
  mockGetPrompts,
  mockCreatePrompt,
  mockUpdatePrompt,
  mockUpdateConfigValue,
  mockGetConfigValues,
  mockDisconnectOAuth,
  mockConfirm,
  mockPush,
  mockCreate,
  mockUpdate,
  mockStartOAuth,
  authState,
} = vi.hoisted(() => ({
  mockCreate: vi.fn(),
  mockUpdate: vi.fn(),
  mockStartOAuth: vi.fn(),
  mockList: vi.fn(),
  mockGetPrompts: vi.fn(),
  mockCreatePrompt: vi.fn(),
  mockUpdatePrompt: vi.fn(),
  mockUpdateConfigValue: vi.fn(),
  mockGetConfigValues: vi.fn(),
  mockDisconnectOAuth: vi.fn(),
  mockConfirm: vi.fn(),
  mockPush: vi.fn(),
  authState: { isAdmin: false },
}))

vi.mock('@/services/api/mcpServersApi', () => ({
  mcpServersApi: {
    list: mockList,
    create: mockCreate,
    update: mockUpdate,
    remove: vi.fn(),
    test: vi.fn(),
    tools: vi.fn(),
    startOAuth: mockStartOAuth,
    disconnectOAuth: mockDisconnectOAuth,
  },
}))

vi.mock('vue-router', () => ({
  RouterLink: { template: '<a><slot /></a>' },
  useRoute: () => ({ query: {} }),
  useRouter: () => ({ replace: vi.fn(), push: mockPush }),
}))

vi.mock('@/services/api/promptsApi', () => ({
  promptsApi: {
    getPrompts: mockGetPrompts,
    createPrompt: mockCreatePrompt,
    updatePrompt: mockUpdatePrompt,
  },
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn(), error: vi.fn() }),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm: mockConfirm }),
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => authState,
}))

vi.mock('@/services/api/adminConfigApi', () => ({
  updateConfigValue: mockUpdateConfigValue,
  getConfigValues: mockGetConfigValues,
}))

const mountOptions = {
  global: {
    stubs: {
      Icon: true,
      RouterLink: { template: '<a><slot /></a>' },
    },
  },
}

// Opening the editor scrolls it into view. The environment does not have to
// provide Element.scrollIntoView, and every test in this file that opens the
// form (Edit and Add) hits that path.
const scrollIntoView = vi.fn()
const previousScrollIntoView = Element.prototype.scrollIntoView

beforeEach(() => {
  Element.prototype.scrollIntoView = scrollIntoView
  scrollIntoView.mockClear()
})

afterEach(() => {
  Element.prototype.scrollIntoView = previousScrollIntoView
})

describe('McpServersConfiguration — task usage panel', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    authState.isAdmin = false
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: false,
      servers: [mockServer],
    })
    mockGetPrompts.mockResolvedValue([defaultPrompt()])
    mockUpdateConfigValue.mockResolvedValue({ success: true })
  })

  it('warns when servers are connected but no task allows MCP data sources', async () => {
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    expect(wrapper.find('[data-testid="section-mcp-usage"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="mcp-usage-warning"]').exists()).toBe(true)
  })

  it('hides the warning once a task has MCP data sources enabled', async () => {
    mockGetPrompts.mockResolvedValue([defaultPrompt({ metadata: { aiModel: 0, tool_mcp: true } })])

    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    expect(wrapper.find('[data-testid="mcp-usage-warning"]').exists()).toBe(false)
    const toggle = wrapper.find('[data-testid="toggle-mcp-topic-general"]')
    expect((toggle.element as HTMLInputElement).checked).toBe(true)
  })

  it('scrolls the edit form into view and focuses its first field', async () => {
    const focus = vi.spyOn(HTMLElement.prototype, 'focus').mockImplementation(() => {})
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    await wrapper.find('[data-testid="btn-mcp-edit-3"]').trigger('click')
    await flushPromises()

    const name = wrapper.get('[data-testid="input-mcp-name"]').element
    expect(wrapper.find('[data-testid="section-mcp-editor"]').exists()).toBe(true)
    expect(focus.mock.instances).toContain(name)
    expect(focus).toHaveBeenCalledWith({ preventScroll: true })
    expect(scrollIntoView).toHaveBeenCalledWith({ behavior: 'smooth', block: 'start' })
    expect(focus.mock.invocationCallOrder[0]).toBeLessThan(
      scrollIntoView.mock.invocationCallOrder[0]
    )
    focus.mockRestore()
  })

  it('hides the whole panel when no servers are connected', async () => {
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: false,
      servers: [],
    })

    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    expect(wrapper.find('[data-testid="section-mcp-usage"]').exists()).toBe(false)
  })

  it('excludes widget assistants (w_*) from the task list', async () => {
    mockGetPrompts.mockResolvedValue([
      defaultPrompt(),
      defaultPrompt({ id: 22, topic: 'w_66ed0d2f9691af', name: 'Widget assistant' }),
    ])

    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    expect(wrapper.find('[data-testid="mcp-usage-general"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="mcp-usage-w_66ed0d2f9691af"]').exists()).toBe(false)
  })

  it('creates a personal override when a plain user enables MCP on a system default', async () => {
    mockCreatePrompt.mockResolvedValue(
      defaultPrompt({
        id: 40,
        isDefault: false,
        metadata: { aiModel: 0, tool_files: true, tool_mcp: true },
      })
    )

    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    await wrapper.find('[data-testid="toggle-mcp-topic-general"]').trigger('change')
    await flushPromises()

    expect(mockCreatePrompt).toHaveBeenCalledWith(
      expect.objectContaining({
        topic: 'general',
        metadata: expect.objectContaining({ tool_mcp: true }),
      })
    )
    expect(mockUpdatePrompt).not.toHaveBeenCalled()
    // The warning disappears once the opt-in landed.
    expect(wrapper.find('[data-testid="mcp-usage-warning"]').exists()).toBe(false)
  })

  it('updates in place when the prompt is a user override', async () => {
    mockGetPrompts.mockResolvedValue([
      defaultPrompt({ isUserOverride: true, metadata: { aiModel: 0, tool_mcp: true } }),
    ])
    mockUpdatePrompt.mockResolvedValue(
      defaultPrompt({ isUserOverride: true, metadata: { aiModel: 0, tool_mcp: false } })
    )

    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    await wrapper.find('[data-testid="toggle-mcp-topic-general"]').trigger('change')
    await flushPromises()

    expect(mockUpdatePrompt).toHaveBeenCalledWith(
      1,
      expect.objectContaining({
        metadata: expect.objectContaining({ tool_mcp: false }),
      })
    )
    expect(mockCreatePrompt).not.toHaveBeenCalled()
  })
})

describe('McpServersConfiguration — platform MCP switch', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    authState.isAdmin = true
    mockList.mockResolvedValue({
      clientEnabled: false,
      oauthConnectorsEnabled: false,
      servers: [],
    })
    mockGetPrompts.mockResolvedValue([])
    mockUpdateConfigValue.mockResolvedValue({ success: true })
    mockGetConfigValues.mockResolvedValue({
      PLATFORM_LINKS_OIDC_CLOUD_MCP_URL: {
        value: '',
        isSet: false,
        isMasked: false,
      },
    })
  })

  it('explains that calls are off and lets an admin turn them on', async () => {
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    expect(wrapper.find('[data-testid="mcp-client-status"]').text()).toContain('MCP calls are off')
    expect(wrapper.find('[data-testid="link-mcp-system-config"]').exists()).toBe(true)
    const enable = wrapper.find('[data-testid="btn-mcp-enable-client"]')
    expect(enable.exists()).toBe(true)

    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: false,
      servers: [],
    })
    await enable.trigger('click')
    await flushPromises()

    expect(mockUpdateConfigValue).toHaveBeenCalledWith('MCP_CLIENT_ENABLED', 'true')
    expect(wrapper.find('[data-testid="toggle-mcp-client"]').exists()).toBe(true)
  })

  it('shows the environment address and does not offer an input', async () => {
    mockGetConfigValues.mockResolvedValue({
      PLATFORM_LINKS_OIDC_CLOUD_MCP_URL: {
        value: '',
        isSet: false,
        isMasked: false,
        envOverride: true,
        effectiveValue: 'http://opencloud-mcp:8090/mcp',
      },
    })
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    expect(wrapper.find('[data-testid="mcp-cloud-url-env"]').text()).toContain(
      'PLATFORM_LINKS_OIDC_CLOUD_MCP_URL'
    )
    expect(wrapper.find('[data-testid="mcp-cloud-url-value"]').text()).toBe(
      'http://opencloud-mcp:8090/mcp'
    )
    expect(wrapper.find('[data-testid="mcp-cloud-url-input"]').exists()).toBe(false)
  })

  it('saves an address an administrator types when the environment does not pin one', async () => {
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    await wrapper.find('[data-testid="mcp-cloud-url-input"]').setValue('http://10.1.2.3:8090/mcp')
    await wrapper.find('[data-testid="mcp-cloud-url-form"]').trigger('submit')
    await flushPromises()

    expect(mockUpdateConfigValue).toHaveBeenCalledWith(
      'PLATFORM_LINKS_OIDC_CLOUD_MCP_URL',
      'http://10.1.2.3:8090/mcp'
    )
  })

  it('tells a non-admin to ask an administrator, without a switch', async () => {
    authState.isAdmin = false
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    expect(wrapper.find('[data-testid="btn-mcp-enable-client"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="toggle-mcp-client"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="mcp-client-status"]').text()).toContain(
      'An administrator needs to turn this on'
    )
  })
})

describe('McpServersConfiguration — add-server templates', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    authState.isAdmin = false
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: false,
      servers: [],
    })
    mockGetPrompts.mockResolvedValue([])
  })

  it('shows a template catalog on the empty page, with Custom selected', async () => {
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    expect(wrapper.find('[data-testid="mcp-empty"]').exists()).toBe(true)
    const custom = wrapper.find('[data-testid="btn-mcp-template-custom"]')
    const github = wrapper.find('[data-testid="btn-mcp-template-github"]')
    expect(custom.exists()).toBe(true)
    expect(github.exists()).toBe(true)
    expect(custom.attributes('aria-checked')).toBe('true')
    expect(github.attributes('aria-checked')).toBe('false')
  })

  it('opens the form from a template and prefills only that template', async () => {
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    await wrapper.find('[data-testid="btn-mcp-template-github"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="section-mcp-editor"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="mcp-empty"]').exists()).toBe(false)
    const name = wrapper.find('[data-testid="input-mcp-name"]').element as HTMLInputElement
    expect(name.value).toBe('GitHub')
    expect(wrapper.find('[data-testid="btn-mcp-template-github"]').attributes('aria-checked')).toBe(
      'true'
    )
  })

  it('clears the named template when it is clicked again', async () => {
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    await wrapper.find('[data-testid="btn-mcp-add"]').trigger('click')
    await wrapper.find('[data-testid="btn-mcp-template-github"]').trigger('click')
    await flushPromises()

    const name = () => wrapper.find('[data-testid="input-mcp-name"]').element as HTMLInputElement
    expect(name().value).toBe('GitHub')

    await wrapper.find('[data-testid="btn-mcp-template-github"]').trigger('click')
    await flushPromises()

    expect(name().value).toBe('')
    expect(wrapper.find('[data-testid="btn-mcp-template-custom"]').attributes('aria-checked')).toBe(
      'true'
    )
    expect(wrapper.find('[data-testid="btn-mcp-template-github"]').attributes('aria-checked')).toBe(
      'false'
    )
  })

  it('hides Notion and Higgsfield until OAuth connectors are enabled', async () => {
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    expect(wrapper.find('[data-testid="btn-mcp-template-notion"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="btn-mcp-template-higgsfield"]').exists()).toBe(false)
  })

  it('opens the Notion app instead of a second MCP form', async () => {
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: true,
      servers: [],
    })

    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    expect(wrapper.find('[data-testid="btn-mcp-template-notion"]').exists()).toBe(true)
    await wrapper.find('[data-testid="btn-mcp-template-notion"]').trigger('click')
    await flushPromises()

    expect(mockPush).toHaveBeenCalledWith('/apps/notion')
    expect(wrapper.find('[data-testid="input-mcp-url"]').exists()).toBe(false)
  })

  it('prefills and locks the Higgsfield URL when OAuth connectors are on', async () => {
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: true,
      servers: [],
    })

    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    await wrapper.find('[data-testid="btn-mcp-template-higgsfield"]').trigger('click')
    await flushPromises()

    const url = wrapper.find('[data-testid="input-mcp-url"]').element as HTMLInputElement
    expect(url.value).toBe('https://mcp.higgsfield.ai/mcp')
    expect(url.readOnly).toBe(true)
    expect(wrapper.find('[data-testid="input-mcp-auth-token"]').exists()).toBe(false)
  })
})

describe('McpServersConfiguration — OAuth status chips', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    authState.isAdmin = false
    mockGetPrompts.mockResolvedValue([])
  })

  it('shows Connect for a saved OAuth server that is not signed in', async () => {
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: true,
      servers: [
        {
          ...mockServer,
          auth_mode: 'oauth',
          oauth_status: 'not_connected',
          has_auth_token: false,
        },
      ],
    })

    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    expect(wrapper.find('[data-testid="mcp-oauth-status-3"]').text()).toContain('Not connected')
    expect(wrapper.find('[data-testid="btn-mcp-oauth-3"]').text()).toContain('Connect')
  })

  it('shows Reconnect when the grant needs a new sign-in', async () => {
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: true,
      servers: [
        {
          ...mockServer,
          auth_mode: 'oauth',
          oauth_status: 'reauth_required',
        },
      ],
    })

    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    expect(wrapper.find('[data-testid="mcp-oauth-status-3"]').text()).toContain('Action needed')
    expect(wrapper.find('[data-testid="btn-mcp-oauth-3"]').text()).toContain('Reconnect')
  })
})

describe('McpServersConfiguration — OAuth disconnect', () => {
  const oauthServer = (status: string) => ({
    ...mockServer,
    auth_mode: 'oauth',
    oauth_status: status,
    has_auth_token: false,
  })

  beforeEach(() => {
    vi.clearAllMocks()
    authState.isAdmin = false
    mockGetPrompts.mockResolvedValue([])
    mockDisconnectOAuth.mockResolvedValue(undefined)
  })

  it('clears the stored sign-in after confirmation and reloads', async () => {
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: true,
      servers: [oauthServer('connected')],
    })
    mockConfirm.mockResolvedValue(true)

    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    const button = wrapper.find('[data-testid="btn-mcp-oauth-disconnect-3"]')
    expect(button.exists()).toBe(true)

    await button.trigger('click')
    await flushPromises()

    expect(mockConfirm).toHaveBeenCalledWith(expect.objectContaining({ danger: true }))
    expect(mockDisconnectOAuth).toHaveBeenCalledWith(3)
    // list() is called on mount and again after the disconnect.
    expect(mockList).toHaveBeenCalledTimes(2)
  })

  it('does nothing when the confirmation is declined', async () => {
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: true,
      servers: [oauthServer('connected')],
    })
    mockConfirm.mockResolvedValue(false)

    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    await wrapper.find('[data-testid="btn-mcp-oauth-disconnect-3"]').trigger('click')
    await flushPromises()

    expect(mockDisconnectOAuth).not.toHaveBeenCalled()
  })

  it('hides Disconnect when there is no stored sign-in', async () => {
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: true,
      servers: [oauthServer('not_connected')],
    })

    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    expect(wrapper.find('[data-testid="btn-mcp-oauth-disconnect-3"]').exists()).toBe(false)
  })

  it('still offers Disconnect when the admin flag is off (safety hatch)', async () => {
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: false,
      servers: [oauthServer('connected')],
    })

    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    // Connect is gated on the flag, Disconnect is not.
    expect(wrapper.find('[data-testid="btn-mcp-oauth-3"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="btn-mcp-oauth-disconnect-3"]').exists()).toBe(true)
  })
})

describe('McpServersConfiguration — address and saved key', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: false,
      servers: [mockServer],
    })
    mockGetPrompts.mockResolvedValue([])
  })

  const editUrl = async (url: string) => {
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()
    await wrapper.find('[data-testid="btn-mcp-edit-3"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-testid="input-mcp-url"]').setValue(url)
    return wrapper
  }

  it('says the saved key goes when the host changes', async () => {
    const wrapper = await editUrl('https://other.example.com/mcp')

    expect(wrapper.find('[data-testid="mcp-address-drops-key"]').text()).toContain(
      'removes the saved auth header value'
    )
  })

  it('stays quiet for a new path on the same host', async () => {
    const wrapper = await editUrl('https://web.synaplan.com/v2/mcp')

    expect(wrapper.find('[data-testid="mcp-address-drops-key"]').exists()).toBe(false)
  })

  it('stays quiet when there is no saved key', async () => {
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: false,
      servers: [{ ...mockServer, has_auth_token: false }],
    })
    const wrapper = await editUrl('https://other.example.com/mcp')

    expect(wrapper.find('[data-testid="mcp-address-drops-key"]').exists()).toBe(false)
  })
})

describe('McpServersConfiguration — sign in to your own server (#2823)', () => {
  const signInRow = {
    ...mockServer,
    id: 7,
    name: 'Company wiki',
    url: 'https://wiki.example.com/mcp',
    auth_header: '',
    has_auth_token: false,
    auth_mode: 'oauth',
    oauth_status: 'connected',
    oauth_sign_in_host: 'auth.example.com',
  }

  beforeEach(() => {
    vi.clearAllMocks()
    mockGetPrompts.mockResolvedValue([])
  })

  it('lets Custom choose sign-in, keeps the address editable and signs in on save', async () => {
    mockList.mockResolvedValue({ clientEnabled: true, oauthConnectorsEnabled: true, servers: [] })
    mockCreate.mockResolvedValue({ ...signInRow, oauth_status: 'not_connected' })
    mockStartOAuth.mockRejectedValue(new Error('stop before leaving the page'))
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    await wrapper.get('[data-testid="btn-mcp-add"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-testid="input-mcp-name"]').setValue('Company wiki')
    await wrapper.get('[data-testid="input-mcp-url"]').setValue('https://wiki.example.com/mcp')
    await wrapper.get('[data-testid="radio-mcp-auth-oauth"]').setValue(true)

    expect(wrapper.find('[data-testid="input-mcp-auth-token"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="input-mcp-url"]').attributes('readonly')).toBeUndefined()
    expect(wrapper.get('[data-testid="btn-mcp-save"]').text()).toBe('Save and sign in')

    await wrapper.get('[data-testid="btn-mcp-save"]').trigger('click')
    await flushPromises()

    const payload = mockCreate.mock.calls[0][0]
    expect(payload.auth_mode).toBe('oauth')
    expect(payload).not.toHaveProperty('auth_token')
    expect(mockStartOAuth).toHaveBeenCalledWith(7)
  })

  it('shows where a sign-in server signs people in', async () => {
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: true,
      servers: [signInRow],
    })
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    expect(wrapper.get('[data-testid="mcp-sign-in-host-7"]').text()).toBe(
      'Signs in at auth.example.com'
    )
  })

  it('still lets a sign-in server be edited after an administrator turned sign-in off', async () => {
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: false,
      servers: [signInRow],
    })
    mockUpdate.mockResolvedValue({ ...signInRow, name: 'Wiki' })
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    await wrapper.get('[data-testid="btn-mcp-edit-7"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="mcp-auth-locked"]').exists()).toBe(true)
    await wrapper.get('[data-testid="input-mcp-name"]').setValue('Wiki')
    await wrapper.get('[data-testid="btn-mcp-save"]').trigger('click')
    await flushPromises()

    expect(mockUpdate.mock.calls[0][1]).not.toHaveProperty('auth_mode')
    expect(mockStartOAuth).not.toHaveBeenCalled()
  })

  it('saves a rename of a signed-in server without a new sign-in', async () => {
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: true,
      servers: [signInRow],
    })
    mockUpdate.mockResolvedValue({ ...signInRow, name: 'Wiki' })
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    await wrapper.get('[data-testid="btn-mcp-edit-7"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-testid="input-mcp-name"]').setValue('Wiki')
    expect(wrapper.get('[data-testid="btn-mcp-save"]').text()).toBe('Save')
    await wrapper.get('[data-testid="btn-mcp-save"]').trigger('click')
    await flushPromises()

    expect(mockUpdate).toHaveBeenCalled()
    expect(mockStartOAuth).not.toHaveBeenCalled()
  })

  it('says a new address signs the server out', async () => {
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: true,
      servers: [signInRow],
    })
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    await wrapper.get('[data-testid="btn-mcp-edit-7"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-testid="input-mcp-url"]').setValue('https://wiki.example.com/v2/mcp')

    expect(wrapper.find('[data-testid="mcp-address-drops-sign-in"]').exists()).toBe(true)
  })
})

describe('McpServersConfiguration — declining the sign-in host', () => {
  it('reloads the list so the row shows what is stored now', async () => {
    vi.clearAllMocks()
    const signInRow = { ...mockServer, auth_mode: 'oauth', oauth_status: 'connected' }
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: true,
      servers: [signInRow],
    })
    mockGetPrompts.mockResolvedValue([])
    mockStartOAuth.mockResolvedValue('https://auth.other.example/authorize')
    mockConfirm.mockResolvedValue(false)
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()
    expect(mockList).toHaveBeenCalledTimes(1)

    await wrapper.get('[data-testid="btn-mcp-oauth-3"]').trigger('click')
    await flushPromises()

    expect(mockConfirm).toHaveBeenCalled()
    expect(mockList).toHaveBeenCalledTimes(2)
  })
})

describe('McpServersConfiguration, the built-in server of the paired cloud', () => {
  const builtIn = {
    id: 9,
    name: 'OpenCloud',
    url: 'https://cloud.example.com',
    auth_header: '',
    has_auth_token: false,
    auth_mode: 'oidc',
    enabled: true,
  }

  beforeEach(() => {
    vi.clearAllMocks()
    authState.isAdmin = false
    mockGetPrompts.mockResolvedValue([])
    mockList.mockResolvedValue({
      clientEnabled: true,
      oauthConnectorsEnabled: true,
      servers: [builtIn],
    })
  })

  it('offers no edit, delete or sign-in, only on and off', async () => {
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    expect(wrapper.find('[data-testid="mcp-built-in-9"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="btn-mcp-edit-9"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="btn-mcp-delete-9"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="btn-mcp-oauth-9"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="btn-mcp-test-9"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="btn-mcp-permissions-9"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="btn-mcp-toggle-9"]').exists()).toBe(true)
  })

  it('turns the server off with nothing but the enabled flag', async () => {
    mockUpdate.mockResolvedValue({ ...builtIn, enabled: false })
    const wrapper = mount(McpServersConfiguration, mountOptions)
    await flushPromises()

    await wrapper.get('[data-testid="btn-mcp-toggle-9"]').trigger('click')
    await flushPromises()

    expect(mockUpdate).toHaveBeenCalledWith(9, { enabled: false })
    expect(mockList).toHaveBeenCalledTimes(2)
  })
})
