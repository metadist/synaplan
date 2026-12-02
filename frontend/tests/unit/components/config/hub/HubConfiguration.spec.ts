import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import HubConfiguration from '@/components/config/hub/HubConfiguration.vue'
import tools from '@/i18n/locales/en/tools.json'
import type { HubService, HubTool } from '@/services/api/hubApi'

const { sharing, share, listTools, push, success, error, flags } = vi.hoisted(() => ({
  sharing: vi.fn(),
  share: vi.fn(),
  listTools: vi.fn(),
  push: vi.fn(),
  success: vi.fn(),
  error: vi.fn(),
  flags: { hub: true },
}))

vi.mock('@/services/api/hubApi', () => ({
  hubApi: { sharing, share, tools: listTools },
}))
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ push, success, error }),
}))
vi.mock('@/composables/useHubFeature', () => ({
  isHubEnabled: () => flags.hub,
}))
vi.mock('@/utils/publicApiEndpoints', () => ({
  publicApiOrigin: () => 'https://synaplan.example',
}))

const service = (over: Partial<HubService> = {}): HubService => ({
  kind: 'mcp',
  id: 96,
  name: 'Jira',
  enabled: true,
  shareable: true,
  level: 'off',
  tools: 12,
  note: null,
  ...over,
})

const hubTool = (over: Partial<HubTool> = {}): HubTool => ({
  name: 'mcp__96__search',
  title: 'Jira · search',
  description: 'Find issues',
  inputSchema: { type: 'object' },
  sideEffect: 'read',
  permission: 'auto',
  service: { kind: 'mcp', id: 96, name: 'Jira' },
  annotations: { readOnlyHint: true },
  ...over,
})

const mountIt = async () => {
  const i18n = createI18n({ legacy: false, locale: 'en', messages: { en: tools } })
  const wrapper = mount(HubConfiguration, {
    global: {
      plugins: [i18n],
      stubs: {
        RouterLink: { props: ['to'], template: '<a :href="String(to)"><slot /></a>' },
        PageHeader: { props: ['title', 'subtitle'], template: '<header>{{ title }}</header>' },
      },
    },
  })
  await flushPromises()
  return wrapper
}

describe('HubConfiguration', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    flags.hub = true
    listTools.mockResolvedValue([])
  })

  it('says what each level lets an app do, and that the built-in server stays in the browser', async () => {
    sharing.mockResolvedValue([
      service({ level: 'read' }),
      service({ id: 95, name: 'OpenCloud', shareable: false, note: 'browser_only', tools: null }),
    ])
    const wrapper = await mountIt()

    expect(wrapper.get('[data-testid="hub-consequence-mcp-96"]').text()).toBe(
      'Apps can look things up. Tools that change something stay closed.'
    )
    const builtIn = wrapper.get('[data-testid="hub-service-mcp-95"]')
    expect(builtIn.text()).toContain('Only in the browser')
    expect(wrapper.get('[data-testid="hub-level-mcp-95"]').attributes('disabled')).toBeDefined()
  })

  it('saves a level at once and Undo puts the earlier one back', async () => {
    sharing.mockResolvedValue([service()])
    share.mockImplementation(async (_kind, _id, level) => service({ level }))
    listTools.mockResolvedValueOnce([]).mockResolvedValue([hubTool()])
    const wrapper = await mountIt()

    await wrapper.get('[data-testid="hub-level-mcp-96"]').setValue('all')
    await flushPromises()

    expect(share).toHaveBeenCalledWith('mcp', 96, 'all')
    expect(push).toHaveBeenCalledWith(
      expect.objectContaining({ type: 'success', message: 'Jira: Read and write' })
    )
    expect(wrapper.get('[data-testid="hub-preview-tool-mcp__96__search"]').text()).toContain(
      'Read · Runs without asking'
    )

    push.mock.calls[0][0].action.onClick()
    await flushPromises()
    expect(share).toHaveBeenLastCalledWith('mcp', 96, 'off')
    expect(success).toHaveBeenCalledWith('Jira: Off')
  })

  it('keeps each service locked until its own save is done, and sends one write per service at a time', async () => {
    sharing.mockResolvedValue([service(), service({ id: 97, name: 'Wiki' })])
    const pending: Record<number, (saved: HubService) => void> = {}
    share.mockImplementation(
      (_kind, id: number) =>
        new Promise<HubService>((resolve) => {
          pending[id] = resolve
        })
    )
    const wrapper = await mountIt()
    const jira = () => wrapper.get('[data-testid="hub-level-mcp-96"]')
    const wiki = () => wrapper.get('[data-testid="hub-level-mcp-97"]')

    await jira().setValue('read')
    await wiki().setValue('all')
    expect(jira().attributes('disabled')).toBeDefined()
    expect(wiki().attributes('disabled')).toBeDefined()

    pending[97](service({ id: 97, name: 'Wiki', level: 'all' }))
    await flushPromises()
    expect(wiki().attributes('disabled')).toBeUndefined()
    expect(jira().attributes('disabled')).toBeDefined()

    push.mock.calls[0][0].action.onClick()
    push.mock.calls[0][0].action.onClick()
    await flushPromises()
    expect(share).toHaveBeenCalledTimes(3)

    pending[96](service({ level: 'read' }))
    await flushPromises()
    expect(jira().attributes('disabled')).toBeUndefined()
  })

  it('shows the preview of the latest change when an earlier one answers later', async () => {
    sharing.mockResolvedValue([service(), service({ id: 97, name: 'Wiki' })])
    share.mockImplementation(async (_kind, id: number, level) =>
      service({ id, name: 97 === id ? 'Wiki' : 'Jira', level })
    )
    const answers: Array<(tools: HubTool[]) => void> = []
    listTools
      .mockResolvedValueOnce([])
      .mockImplementation(() => new Promise<HubTool[]>((resolve) => answers.push(resolve)))
    const wrapper = await mountIt()

    await wrapper.get('[data-testid="hub-level-mcp-96"]').setValue('all')
    await flushPromises()
    await wrapper.get('[data-testid="hub-level-mcp-97"]').setValue('all')
    await flushPromises()
    answers[1]([
      hubTool({ name: 'mcp__97__search', service: { kind: 'mcp', id: 97, name: 'Wiki' } }),
    ])
    await flushPromises()
    answers[0]([hubTool()])
    await flushPromises()

    expect(wrapper.find('[data-testid="hub-preview-tool-mcp__97__search"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="hub-preview-tool-mcp__96__search"]').exists()).toBe(false)
  })

  it('names what did not happen when a change fails', async () => {
    sharing.mockResolvedValue([service({ level: 'read' })])
    share.mockRejectedValue(new Error('down'))
    const wrapper = await mountIt()

    await wrapper.get('[data-testid="hub-level-mcp-96"]').setValue('all')
    await flushPromises()

    expect(error).toHaveBeenCalledWith(
      'The change was not saved. Jira stays at Read only. Try again.'
    )
    expect(push).not.toHaveBeenCalled()
  })

  it('leads to a tool server when there is nothing to share, and offers a retry when loading fails', async () => {
    sharing.mockResolvedValue([])
    const empty = await mountIt()
    expect(empty.get('[data-testid="hub-sharing-empty"]').text()).toContain(
      'You have not connected a service yet.'
    )

    sharing.mockRejectedValue(new Error('down'))
    const failed = await mountIt()
    expect(failed.get('[data-testid="hub-load-failed"]').text()).toBe(
      'The hub could not be loaded. Nothing was changed.'
    )
    sharing.mockResolvedValue([service()])
    await failed.get('[data-testid="btn-hub-retry"]').trigger('click')
    await flushPromises()
    expect(failed.find('[data-testid="hub-service-mcp-96"]').exists()).toBe(true)
  })

  it('shows the addresses a client needs', async () => {
    sharing.mockResolvedValue([service()])
    const wrapper = await mountIt()

    expect(wrapper.get('[data-testid="text-hub-url-tools"]').text()).toBe(
      'GET https://synaplan.example/api/v1/hub/tools'
    )
    expect(wrapper.get('[data-testid="text-hub-url-mcp"]').text()).toBe(
      'MCP https://synaplan.example/mcp'
    )
    expect(wrapper.get('[data-testid="link-hub-api-keys"]').attributes('href')).toBe('/apps/api')
  })

  it('is absent while the hub is switched off', async () => {
    flags.hub = false
    const wrapper = await mountIt()

    expect(wrapper.find('[data-testid="page-hub"]').exists()).toBe(false)
    expect(sharing).not.toHaveBeenCalled()
  })
})
