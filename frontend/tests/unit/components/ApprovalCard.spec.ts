import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import ApprovalCard from '@/components/chat/ApprovalCard.vue'
import type { Approval } from '@/services/api/approvalsApi'

const mockPrompt = vi.fn()
const mockPush = vi.fn()

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: (...args: unknown[]) => mockPush(...args) }),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ prompt: (...args: unknown[]) => mockPrompt(...args) }),
}))

function approval(overrides: Partial<Approval> = {}): Approval {
  return {
    id: 3,
    tool: 'mcp:1:create_ticket',
    sideEffect: 'write',
    preview: 'Create ticket in Helpdesk',
    status: 'pending',
    expiresAt: Math.floor(Date.now() / 1000) + 3600,
    created: Math.floor(Date.now() / 1000),
    requestedBy: { kind: 'chat', chatId: 12, messageId: 99 },
    canAlwaysAllow: true,
    canDecide: true,
    ...overrides,
  }
}

const mountCard = (value: Approval, canAlwaysAllow = true, showOpenContext = false) =>
  mount(ApprovalCard, {
    props: { approval: value, canAlwaysAllow, showOpenContext },
    global: { stubs: { MessageText: { template: '<div />', props: ['content'] } } },
  })

describe('ApprovalCard', () => {
  it('shows Approve, Reject, Always allow and that the write has not happened yet', () => {
    const wrapper = mountCard(approval())
    expect(wrapper.text()).toContain('This has not happened yet')
    expect(wrapper.text()).toContain('Create ticket in Helpdesk')
    expect(wrapper.get('[data-testid="approval-approve"]').text()).toBe('Approve')
    expect(wrapper.get('[data-testid="approval-reject"]').text()).toBe('Reject')
    expect(wrapper.get('[data-testid="approval-always-allow"]').text()).toContain('Always allow')
    expect(wrapper.find('[data-testid="approval-open-context"]').exists()).toBe(false)
  })

  it('names a built-in action in words and drops its raw name from the details', () => {
    const wrapper = mountCard(
      approval({
        tool: 'skill:save_to_folder',
        preview: 'save_to_folder — files: report.pdf, film.mp4, destination: nextcloud',
      })
    )
    expect(wrapper.get('[data-testid="approval-title"]').text()).toBe('Save to your folder')
    expect(wrapper.get('[data-testid="approval-preview"]').text()).toBe(
      'files: report.pdf, film.mp4, destination: nextcloud'
    )
  })

  it('shows no second line when the preview only repeats the action name', () => {
    const wrapper = mountCard(approval({ tool: 'skill:save_to_folder', preview: 'save_to_folder' }))
    expect(wrapper.get('[data-testid="approval-title"]').text()).toBe('Save to your folder')
    expect(wrapper.find('[data-testid="approval-preview"]').exists()).toBe(false)
  })

  it('keeps the full preview for a built-in action it has no words for', () => {
    const wrapper = mountCard(
      approval({ tool: 'skill:unknown_thing', preview: 'unknown_thing — a: 1' })
    )
    expect(wrapper.find('[data-testid="approval-title"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="approval-preview"]').text()).toBe('unknown_thing — a: 1')
  })

  it('keeps the line breaks of a script the person is asked to approve', () => {
    const preview = 'File work — language: python, code: for n in range(3):\n    print(n)'
    const shown = mountCard(approval({ tool: 'code_run', preview })).get(
      '[data-testid="approval-preview"]'
    )
    expect(shown.text()).toContain('for n in range(3):\n    print(n)')
    expect(shown.get('span').classes()).toContain('whitespace-pre-wrap')
  })

  it('lists everything the call was given, by the names the server sends', () => {
    const wrapper = mountCard(
      approval({
        tool: 'skill:email_me',
        preview: 'email_me — to: ada@example.com, body: [x](https://example.org), files: ',
        title: 'E-Mail senden',
        fields: [
          { name: 'to', label: 'An', values: ['ada@example.com', 'ben@example.org'] },
          { name: 'body', label: 'Text', values: ['**Hi**\n[x](https://example.org) <b>y</b>'] },
        ],
      })
    )
    expect(wrapper.get('[data-testid="approval-title"]').text()).toBe('E-Mail senden')
    expect(wrapper.findAll('dt').map((name) => name.text())).toEqual(['An', 'Text'])
    expect(wrapper.findAll('dd').map((value) => value.text())).toEqual([
      'ada@example.com',
      'ben@example.org',
      '**Hi**\n[x](https://example.org) <b>y</b>',
    ])
    expect(wrapper.find('dl a, dl b, dl strong').exists()).toBe(false)
    expect(wrapper.find('[data-testid="approval-preview"]').exists()).toBe(false)
  })

  it('says that a field of another tool is empty instead of dropping it', () => {
    const wrapper = mountCard(
      approval({ title: 'update_ticket', fields: [{ name: 'body', label: 'body', values: [] }] })
    )
    expect(wrapper.get('[data-testid="approval-field-body"]').text()).toBe('bodyEmpty')
  })

  it('keeps the place of an empty item', () => {
    const wrapper = mountCard(
      approval({
        title: 'append',
        fields: [{ name: 'rows.0', label: 'rows 1', values: ['Ada', '', '42'] }],
      })
    )
    expect(
      wrapper.findAll('[data-testid="approval-field-rows.0"] dd').map((v) => v.text())
    ).toEqual(['Ada', 'Empty', '42'])
  })

  it.each([
    ['many lines', Array.from({ length: 9 }, (_, line) => `Line ${line}`).join('\n'), 'Line 7'],
    ['many characters', `${'x'.repeat(499)}😀end`, '😀'],
  ])('says that a text with %s goes on, and shows all of it', async (_case, text, last) => {
    const wrapper = mountCard(
      approval({ title: 'Mail', fields: [{ name: 'body', label: 'Text', values: [text] }] })
    )
    const value = () => wrapper.get('dd > span').element.textContent
    expect(value()?.endsWith(last)).toBe(true)
    expect(wrapper.find('[data-testid="approval-value-cut"]').exists()).toBe(true)

    const button = wrapper.get('[data-testid="btn-approval-value-whole"]')
    expect(button.text()).toBe('Show the whole text')
    await button.trigger('click')
    expect(value()).toBe(text)
    expect(wrapper.find('[data-testid="approval-value-cut"]').exists()).toBe(false)
    expect(button.attributes('aria-expanded')).toBe('true')
  })

  it('shows the headers of a request, which an argument may fill', () => {
    const wrapper = mountCard(
      approval({
        tool: 'custom:crm',
        resolvedRequest: {
          method: 'GET',
          url: 'https://example.test/tickets',
          headers: { 'X-Customer': 'Acme', Authorization: '[redacted]' },
          body: null,
        },
      })
    )
    expect(
      wrapper.findAll('[data-testid="approval-request-header"]').map((line) => line.text())
    ).toEqual(['X-Customer: Acme', 'Authorization: [redacted]'])
  })

  it('lists the values of a request that is too long to show whole', () => {
    const resolvedRequest = {
      method: 'POST',
      url: 'https://example.test/tickets',
      headers: {},
      body: '{"title":"Pri',
      bodyCut: false,
    }
    const fields = [{ name: 'title', label: 'title', values: ['Printer'] }]
    const whole = mountCard(approval({ tool: 'custom:crm', title: 'CRM', fields, resolvedRequest }))
    expect(whole.find('[data-testid="approval-request-cut"]').exists()).toBe(false)
    expect(whole.find('[data-testid="approval-fields"]').exists()).toBe(false)

    const cut = mountCard(
      approval({
        tool: 'custom:crm',
        title: 'CRM',
        fields,
        resolvedRequest: { ...resolvedRequest, bodyCut: true },
      })
    )
    expect(cut.get('[data-testid="approval-request-cut"]').text()).toBe(
      'The request is longer than shown here. Every value it is filled with is listed below.'
    )
    expect(cut.get('[data-testid="approval-field-title"]').text()).toContain('Printer')
  })

  it('names file work in the words of the Skills page', () => {
    const wrapper = mountCard(
      approval({
        tool: 'code_run',
        preview: 'File work — language: python, code: print("a — b")',
      })
    )
    expect(wrapper.get('[data-testid="approval-title"]').text()).toBe('Work on files with code')
    expect(wrapper.get('[data-testid="approval-preview"]').text()).toBe(
      'language: python, code: print("a — b")'
    )
  })

  it('says always allow covers the whole connection for an MCP tool', () => {
    const mcp = mountCard(approval())
    expect(mcp.get('[data-testid="approval-always-allow"]').text()).toBe(
      'Always allow on this connection'
    )
  })

  it('says always allow on any other tool covers chats, and that agents still ask', () => {
    const wrapper = mountCard(approval({ tool: 'custom:crm' }))
    expect(wrapper.get('[data-testid="approval-always-allow"]').text()).toBe(
      'Always allow in chats'
    )
    expect(wrapper.get('[data-testid="approval-always-allow-hint"]').text()).toContain(
      'Chats with an agent still ask'
    )
  })

  it('has no always allow where the server does not offer it', () => {
    const wrapper = mountCard(approval({ tool: 'custom:crm', canAlwaysAllow: false }))
    expect(wrapper.find('[data-testid="approval-always-allow"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="approval-always-allow-hint"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="approval-approve"]').exists()).toBe(true)
  })

  it('says always allow on a skill holds in chats and tasks, and where to change it', () => {
    const wrapper = mountCard(
      approval({ tool: 'skill:save_to_folder', alwaysAllowScope: 'skill', connection: null })
    )
    expect(wrapper.get('[data-testid="approval-always-allow"]').text()).toBe(
      'Always allow in chats and tasks'
    )
    expect(wrapper.get('[data-testid="approval-always-allow-hint"]').text()).toBe(
      'You can change this choice on the Skills page.'
    )
  })

  it('shows no line about the Skills page when the card offers no always allow', () => {
    const kept = mountCard(
      approval({ tool: 'skill:save_to_folder', alwaysAllowScope: 'skill', canAlwaysAllow: false })
    )
    expect(kept.find('[data-testid="approval-always-allow"]').exists()).toBe(false)
    expect(kept.find('[data-testid="approval-always-allow-hint"]').exists()).toBe(false)

    const other = mountCard(approval())
    expect(other.find('[data-testid="approval-always-allow-hint"]').exists()).toBe(false)
  })

  it('uses the singular expiry branch for one hour', () => {
    const wrapper = mountCard(approval({ expiresAt: Math.floor(Date.now() / 1000) + 3600 + 30 }))
    expect(wrapper.get('[data-testid="approval-expires"]').text()).toBe('Expires in 1 hour')
  })

  it('uses the plural expiry branch for many hours', () => {
    const wrapper = mountCard(
      approval({ expiresAt: Math.floor(Date.now() / 1000) + 72 * 3600 + 30 })
    )
    expect(wrapper.get('[data-testid="approval-expires"]').text()).toBe('Expires in 72 hours')
  })

  it('emits openContext from the in-card source link', async () => {
    const wrapper = mountCard(approval(), true, true)
    await wrapper.get('[data-testid="approval-open-context"]').trigger('click')
    expect(wrapper.emitted('openContext')?.[0]).toEqual([3])
  })

  it('hides Approve for destructive built-in tools', () => {
    const wrapper = mountCard(
      approval({ tool: 'email.send', sideEffect: 'destructive', canAlwaysAllow: false })
    )
    expect(wrapper.find('[data-testid="approval-approve"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="approval-always-allow"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="approval-reject"]').exists()).toBe(true)
  })

  it('lets the person approve a destructive MCP tool they set to ask', () => {
    const wrapper = mountCard(approval({ sideEffect: 'destructive', canAlwaysAllow: false }))
    expect(wrapper.find('[data-testid="approval-approve"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="approval-always-allow"]').exists()).toBe(false)
  })

  it('names the connection and opens its permissions', async () => {
    const wrapper = mountCard(
      approval({
        connection: { id: 1, name: 'Notion', permissions_path: '/apps/notion?tab=permissions' },
      })
    )
    expect(wrapper.get('[data-testid="approval-connection"]').text()).toBe('On Notion')
    await wrapper.get('[data-testid="approval-change-permission"]').trigger('click')
    expect(mockPush).toHaveBeenCalledWith('/apps/notion?tab=permissions')
  })

  it('shows no connection line or permission button without a connection', () => {
    const wrapper = mountCard(approval())
    expect(wrapper.find('[data-testid="approval-connection"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="approval-change-permission"]').exists()).toBe(false)
  })

  it('emits rejected with the prompt reason', async () => {
    mockPrompt.mockResolvedValueOnce('not this one')
    const wrapper = mountCard(approval())
    await wrapper.get('[data-testid="approval-reject"]').trigger('click')
    expect(wrapper.emitted('rejected')?.[0]).toEqual([3, 'not this one'])
  })

  it('lets another admin share an assistant and hides that choice from the author', () => {
    const reviewer = mountCard(
      approval({
        tool: 'agent.publish',
        preview: 'Offer writer',
        canDecide: true,
        canAlwaysAllow: true,
      })
    )
    expect(reviewer.get('[data-testid="approval-share-assistant"]').text()).toContain(
      'Share Offer writer with everyone'
    )
    expect(reviewer.get('[data-testid="approval-approve"]').text()).toBe('Approve')
    expect(reviewer.get('[data-testid="approval-reject"]').text()).toBe('Send back')
    expect(reviewer.find('[data-testid="approval-expires"]').exists()).toBe(false)
    expect(reviewer.find('[data-testid="approval-always-allow"]').exists()).toBe(false)

    const author = mountCard(
      approval({
        tool: 'agent.publish',
        preview: 'Offer writer',
        canDecide: false,
        canAlwaysAllow: false,
      })
    )
    expect(author.get('[data-testid="approval-share-assistant"]').text()).toContain(
      'Offer writer is not shared yet'
    )
    expect(author.get('[data-testid="approval-waiting-other-admin"]').text()).toContain(
      'cannot approve your own'
    )
    expect(author.find('[data-testid="approval-approve"]').exists()).toBe(false)
    expect(author.find('[data-testid="approval-reject"]').exists()).toBe(false)
  })
})
