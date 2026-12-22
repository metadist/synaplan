import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import MessagesGatewayAdminSettings from '@/components/config/messagesGateway/MessagesGatewayAdminSettings.vue'
import type { MessagesGatewayStatus } from '@/services/api/messagesGatewayApi'

/**
 * The Coding clients settings panel writes one setting per control, so a patch that
 * carries more than the changed key would silently reset a neighbouring
 * setting. It also has to make a setting that cannot take effect obviously
 * inert instead of letting an admin toggle something with no consequence.
 */

const { mockSaveFlags } = vi.hoisted(() => ({
  mockSaveFlags: vi.fn(),
}))

vi.mock('@/services/api/messagesGatewayApi', () => ({
  saveMessagesGatewayFlags: mockSaveFlags,
  saveMessagesGatewayAliases: vi.fn(),
  saveMessagesGatewayUpstream: vi.fn(),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn(), error: vi.fn() }),
}))

const baseStatus = (overrides: Partial<MessagesGatewayStatus> = {}): MessagesGatewayStatus =>
  ({
    enabled: true,
    allow_operator_key: false,
    mcp_tools_enabled: false,
    mcp_tools_with_client_tools: false,
    mcp_max_iterations: 8,
    mcp_servers_configured: 0,
    server_tools: [],
    web_search_mode: 'auto',
    web_search_available: true,
    vision_mode: 'auto',
    vision_available: true,
    vision_image_detail: 'auto',
    vision_max_images: 0,
    context_injection_enabled: false,
    budget_notice_enabled: true,
    session_summary_enabled: true,
    upstream_url: 'https://api.anthropic.com',
    model_aliases: {},
    keys: {},
    budget: {},
    is_admin: true,
    setup: {},
    ...overrides,
  }) as MessagesGatewayStatus

const mountPanel = (status: MessagesGatewayStatus = baseStatus()) =>
  mount(MessagesGatewayAdminSettings, {
    props: { status },
    global: { stubs: { Icon: true } },
  })

describe('MessagesGatewayAdminSettings', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    mockSaveFlags.mockResolvedValue({ success: true, updated: {} })
  })

  it('saves a new folder-search setting on its own', async () => {
    const wrapper = mountPanel(baseStatus({ knowledge_tools: 'desktop' }))
    const select = wrapper.find('[data-testid="select-agents-knowledge-tools"]')

    expect((select.element as HTMLSelectElement).value).toBe('desktop')

    await select.setValue('all')
    await select.trigger('change')
    await flushPromises()

    expect(mockSaveFlags).toHaveBeenCalledWith({ knowledge_tools: 'all' })
  })

  it('saves a new page limit on its own', async () => {
    const wrapper = mountPanel(baseStatus({ web_fetch_max_per_turn: 3 }))
    const input = wrapper.find('[data-testid="input-agents-web-fetch-pages"]')

    expect((input.element as HTMLInputElement).value).toBe('3')
    expect(input.attributes('min')).toBe('0')
    expect(input.attributes('max')).toBe('10')

    await input.setValue(4)
    await input.trigger('change')
    await flushPromises()

    expect(mockSaveFlags).toHaveBeenCalledWith({ web_fetch_max_per_turn: 4 })
  })

  it('disables the page limit unless Synaplan reads pages itself', () => {
    const passthrough = mountPanel(baseStatus({ web_fetch_mode: 'passthrough' }))
    expect(
      passthrough.find('[data-testid="input-agents-web-fetch-pages"]').attributes('disabled')
    ).toBeDefined()

    const auto = mountPanel(baseStatus({ web_fetch_mode: 'auto' }))
    expect(
      auto.find('[data-testid="input-agents-web-fetch-pages"]').attributes('disabled')
    ).toBeUndefined()
  })

  it('sends only the setting that changed', async () => {
    const wrapper = mountPanel()

    await wrapper.find('[data-testid="toggle-agents-mcp-tools"] button').trigger('click')
    await flushPromises()

    expect(mockSaveFlags).toHaveBeenCalledWith({ mcp_tools_enabled: true })
  })

  it('disables the MCP follow-up settings until MCP tools are on', async () => {
    const wrapper = mountPanel()

    expect(
      wrapper
        .find('[data-testid="toggle-agents-mcp-with-client-tools"] button')
        .attributes('disabled')
    ).toBeDefined()
    expect(
      wrapper.find('[data-testid="input-agents-tool-rounds"]').attributes('disabled')
    ).toBeDefined()

    const enabled = mountPanel(baseStatus({ mcp_tools_enabled: true }))
    expect(
      enabled.find('[data-testid="input-agents-tool-rounds"]').attributes('disabled')
    ).toBeUndefined()
  })

  it('offers Synaplan vision only when a vision model is configured', () => {
    const unavailable = mountPanel(baseStatus({ vision_available: false }))
    const option = unavailable.find(
      '[data-testid="select-agents-vision-mode"] option[value=synaplan]'
    )
    expect(option.attributes('disabled')).toBeDefined()

    const available = mountPanel()
    expect(
      available
        .find('[data-testid="select-agents-vision-mode"] option[value=synaplan]')
        .attributes('disabled')
    ).toBeUndefined()
  })

  it('falls back to automatic when the stored mode lost its provider', async () => {
    const wrapper = mountPanel(baseStatus({ vision_mode: 'synaplan', vision_available: false }))
    await flushPromises()

    expect(mockSaveFlags).toHaveBeenCalledWith({ vision_mode: 'auto' })
    expect(
      (wrapper.find('[data-testid="select-agents-vision-mode"]').element as HTMLSelectElement).value
    ).toBe('auto')
  })

  it('keeps the image cost controls usable in every vision mode', () => {
    const wrapper = mountPanel(baseStatus({ vision_mode: 'off' }))

    expect(
      wrapper.find('[data-testid="select-agents-image-detail"]').attributes('disabled')
    ).toBeUndefined()
    expect(
      wrapper.find('[data-testid="input-agents-max-images"]').attributes('disabled')
    ).toBeUndefined()
  })

  it('clamps an out-of-range image cap before saving it', async () => {
    const wrapper = mountPanel()
    const input = wrapper.find('[data-testid="input-agents-max-images"]')

    await input.setValue('4000')
    await input.trigger('change')
    await flushPromises()

    expect(mockSaveFlags).toHaveBeenCalledWith({ vision_max_images: 100 })
    expect((input.element as HTMLInputElement).value).toBe('100')
  })

  it('does not save a number that did not change', async () => {
    const wrapper = mountPanel(baseStatus({ mcp_tools_enabled: true }))
    const input = wrapper.find('[data-testid="input-agents-tool-rounds"]')

    await input.setValue('8')
    await input.trigger('change')
    await flushPromises()

    expect(mockSaveFlags).not.toHaveBeenCalled()
  })

  it('points out that no tool server is connected yet', () => {
    const wrapper = mountPanel()

    expect(wrapper.text()).toContain('No tool server is connected yet')
  })

  it('warns that settings do nothing while the gateway is off', () => {
    const wrapper = mountPanel(baseStatus({ enabled: false }))

    expect(wrapper.find('[data-testid="notice-agents-disabled"]').exists()).toBe(true)
  })

  it('names the tools the gateway runs server-side', () => {
    const wrapper = mountPanel(baseStatus({ server_tools: ['web_search', 'analyze_image'] }))
    const readout = wrapper.find('[data-testid="agents-active-tools"]')

    expect(readout.text()).toContain('Web search')
    expect(readout.text()).toContain('Image analysis')
  })

  it('falls back to the raw name for a tool this page does not know', () => {
    const wrapper = mountPanel(baseStatus({ server_tools: ['some_future_tool'] }))

    expect(wrapper.find('[data-testid="agents-active-tool-some_future_tool"]').text()).toContain(
      'some_future_tool'
    )
  })

  it('says so when the gateway runs nothing of its own', () => {
    const wrapper = mountPanel(baseStatus({ mcp_servers_configured: 2 }))

    // MCP servers exist but the switch is off, so they are not running either.
    expect(wrapper.find('[data-testid="agents-active-tools"]').text()).toContain(
      'runs no tools of its own'
    )
  })

  it('counts the connected tool servers once MCP tools are on', () => {
    const wrapper = mountPanel(baseStatus({ mcp_tools_enabled: true, mcp_servers_configured: 2 }))

    expect(wrapper.find('[data-testid="agents-active-tools"]').text()).toContain(
      '2 connected tool servers'
    )
  })

  describe('settings the environment pins', () => {
    const pinned = {
      enabled: 'FEATURE_MESSAGES_GATEWAY_ENABLED',
      web_search_mode: 'CONFIG_MESSAGES_GATEWAY_WEB_SEARCH_MODE',
      upstream_url: 'CONFIG_MESSAGES_GATEWAY_UPSTREAM_URL',
    }

    const lockOf = (wrapper: ReturnType<typeof mountPanel>, testid: string) =>
      wrapper.find(`[data-testid="${testid}"]`).element.closest('fieldset')

    it('locks a pinned setting and names its variable', () => {
      const wrapper = mountPanel(baseStatus({ pinned }))

      expect(lockOf(wrapper, 'toggle-agents-enabled')?.disabled).toBe(true)
      expect(wrapper.find('[data-testid="note-gateway-pinned-enabled"]').text()).toContain(
        'FEATURE_MESSAGES_GATEWAY_ENABLED'
      )
      expect(lockOf(wrapper, 'select-agents-web-search')?.disabled).toBe(true)
      expect(wrapper.find('[data-testid="note-gateway-pinned-web_search_mode"]').text()).toContain(
        'CONFIG_MESSAGES_GATEWAY_WEB_SEARCH_MODE'
      )
    })

    it('leaves the settings next to a pinned one editable', () => {
      const wrapper = mountPanel(baseStatus({ pinned }))

      expect(lockOf(wrapper, 'toggle-agents-operator-key')?.disabled).toBe(false)
      expect(wrapper.find('[data-testid="note-gateway-pinned-allow_operator_key"]').exists()).toBe(
        false
      )
    })

    it('locks nothing when the status carries no pins', () => {
      const wrapper = mountPanel()

      expect(wrapper.findAll('fieldset').some((lock) => lock.element.disabled)).toBe(false)
      expect(wrapper.find('[data-testid^="note-gateway-pinned-"]').exists()).toBe(false)
    })

    it('does not save a pinned switch', async () => {
      const wrapper = mountPanel(baseStatus({ pinned }))

      await wrapper.find('[data-testid="toggle-agents-enabled"] button').trigger('click')
      await flushPromises()

      expect(mockSaveFlags).not.toHaveBeenCalled()
    })

    it('does not write a display fallback back over a pinned mode', async () => {
      mountPanel(baseStatus({ pinned, web_search_mode: 'synaplan', web_search_available: false }))
      await flushPromises()

      expect(mockSaveFlags).not.toHaveBeenCalled()
    })

    it('locks the pinned upstream address and leaves the alias map editable', () => {
      const wrapper = mountPanel(baseStatus({ pinned }))

      expect(
        wrapper.find('[data-testid="input-agents-upstream"]').attributes('disabled')
      ).toBeDefined()
      expect(
        wrapper.find('[data-testid="btn-agents-save-upstream"]').attributes('disabled')
      ).toBeDefined()
      expect(wrapper.find('[data-testid="note-gateway-pinned-upstream_url"]').text()).toContain(
        'CONFIG_MESSAGES_GATEWAY_UPSTREAM_URL'
      )
      expect(
        wrapper.find('[data-testid="input-agents-aliases"]').attributes('disabled')
      ).toBeUndefined()
      expect(wrapper.find('[data-testid="note-gateway-pinned-model_aliases"]').exists()).toBe(false)
    })
  })
})
