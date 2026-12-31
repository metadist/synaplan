import { beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import ApprovalsInbox from '@/components/config/ApprovalsInbox.vue'
import { useApprovalsStore } from '@/stores/approvals'
import { useAuthStore } from '@/stores/auth'
import { ApiError } from '@/services/api/httpClient'

const {
  mockList,
  mockGetOne,
  mockApprove,
  mockReject,
  mockGetNotify,
  mockSetNotify,
  mockShowError,
} = vi.hoisted(() => ({
  mockList: vi.fn(),
  mockGetOne: vi.fn(),
  mockApprove: vi.fn(),
  mockReject: vi.fn(),
  mockGetNotify: vi.fn(),
  mockSetNotify: vi.fn(),
  mockShowError: vi.fn(),
}))

vi.mock('@/services/api/approvalsApi', () => ({
  approvalsApi: {
    list: mockList,
    get: mockGetOne,
    approve: mockApprove,
    reject: mockReject,
    getNotifyMode: mockGetNotify,
    setNotifyMode: mockSetNotify,
  },
}))

vi.mock('@/composables/useApprovalsFeature', () => ({
  isApprovalsEnabled: () => true,
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn(), error: mockShowError }),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ prompt: vi.fn() }),
}))

describe('ApprovalsInbox', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    mockList.mockReset()
    mockGetOne.mockReset()
    mockList.mockResolvedValue({ pendingCount: 0, approvals: [] })
    mockGetNotify.mockResolvedValue({ mode: 'instant', mailConfigured: true })
  })

  it('shows the empty-state next action when nothing is pending', async () => {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/channels/approvals', component: { template: '<div />' } }],
    })
    await router.push('/channels/approvals')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="approvals-empty"]').text()).toContain(
      'Nothing needs your approval'
    )
  })

  it('shows an error with a retry, not the empty state, when the list fails to load', async () => {
    mockList.mockRejectedValueOnce(new Error('down'))
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()

    expect(wrapper.get('[data-testid="approvals-load-error"]').text()).toContain(
      'The waiting approvals could not be loaded'
    )
    expect(wrapper.find('[data-testid="approvals-empty"]').exists()).toBe(false)

    const waiting = {
      id: 31,
      tool: 'mcp:1:create',
      preview: 'Create ticket in Helpdesk',
      status: 'pending',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
      canDecide: true,
    }
    mockList.mockResolvedValue({ pendingCount: 1, approvals: [waiting] })
    await wrapper.get('[data-testid="btn-approvals-retry"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="approvals-load-error"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="approval-row-31"]').text()).toContain(
      'Create ticket in Helpdesk'
    )
  })

  it('shows the error on the decided tab and keeps the waiting tab as it loaded', async () => {
    mockList.mockImplementation(async (status: string) => {
      if (status === 'decided') throw new Error('down')
      return { pendingCount: 0, approvals: [] }
    })
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.find('[data-testid="approvals-empty"]').exists()).toBe(true)

    await wrapper.get('[data-testid="approvals-tab-decided"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="approvals-load-error"]').text()).toContain(
      'The earlier decisions could not be loaded'
    )
    expect(wrapper.text()).not.toContain('No earlier decisions yet')

    await wrapper.get('[data-testid="approvals-tab-pending"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="approvals-load-error"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="approvals-empty"]').exists()).toBe(true)
  })

  it('names a decided action in words, not by the internal name it was stored with', async () => {
    const row = (id: number, tool: string, preview: string | null) => ({
      id,
      tool,
      preview,
      status: 'executed',
      expiresAt: 1,
      created: 1,
      decidedAt: 2,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
      canDecide: true,
    })
    mockList.mockResolvedValue({
      pendingCount: 0,
      approvals: [
        row(1, 'skill:email_me', 'email_me — to: ada@example.com, subject: Offer — draft'),
        row(2, 'skill:save_to_folder', null),
        row(3, 'code_run', 'File work — language: python'),
        row(4, 'mcp:17:search-flight', 'search-flight — to: Berlin'),
        row(5, 'agent.publish', 'Offer helper'),
        {
          ...row(6, 'skill:email_me', 'email_me — to: ada@example.com, body: Hallo Ada'),
          title: 'E-Mail senden',
          fields: [
            { name: 'to', label: 'An', values: ['ada@example.com'] },
            { name: 'body', label: 'Text', values: ['Hallo Ada,\n\nbis morgen'] },
          ],
        },
        { ...row(7, 'custom:note', null), title: 'A tool', fields: null },
      ],
    })
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    await wrapper.get('[data-testid="approvals-tab-decided"]').trigger('click')
    await flushPromises()

    expect(
      wrapper
        .findAll('[data-testid="approval-decided-action"]')
        .map((row) =>
          row.findAll('p, dt, dd, [data-testid="approval-preview"]').map((line) => line.text())
        )
    ).toEqual([
      ['Send a mail', 'to: ada@example.com, subject: Offer — draft'],
      ['Save to your folder'],
      ['Work on files with code', 'language: python'],
      ['search-flight — to: Berlin'],
      ['Offer helper'],
      ['E-Mail senden', 'An', 'ada@example.com', 'Text', 'Hallo Ada,\n\nbis morgen'],
      ['A tool'],
    ])
  })

  it('opens the decided list when the audit link names an approval', async () => {
    const decided = {
      id: 812,
      tool: 'create_issue',
      preview: 'Create the issue',
      status: 'executed',
      expiresAt: 1,
      created: 1,
      decidedAt: 2,
      decidedByName: 'Ada',
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
    }
    mockList.mockResolvedValue({ pendingCount: 0, approvals: [] })
    mockGetOne.mockResolvedValue(decided)
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=812')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-812"]').text()).toContain('Create the issue')
    expect(wrapper.get('[data-testid="approvals-tab-decided"]').classes()).toContain('btn-primary')
  })

  it('puts a linked approval first even when it is already in the list', async () => {
    const older = {
      id: 1,
      tool: 'other',
      preview: 'Older decision',
      status: 'executed',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
    }
    const linked = {
      id: 812,
      tool: 'create_issue',
      preview: 'From the list',
      status: 'executed',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
    }
    mockList.mockImplementation(async (status: string) => {
      if (status === 'decided') return { pendingCount: 0, approvals: [older, linked] }
      return { pendingCount: 0, approvals: [] }
    })
    mockGetOne.mockResolvedValue({ ...linked, preview: null, status: 'approved' })
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=812')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    const rows = wrapper.findAll('[data-testid^="approval-row-"]')
    expect(rows[0]?.attributes('data-testid')).toBe('approval-row-812')
    expect(rows[0]?.text()).toContain('From the list')
    expect(rows).toHaveLength(2)
  })

  it('loads a new approval when the query changes without remounting', async () => {
    const linked = {
      id: 812,
      tool: 'create_issue',
      preview: 'Create the issue',
      status: 'executed',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
    }
    mockGetOne.mockResolvedValue(linked)
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.find('[data-testid="approval-row-812"]').exists()).toBe(false)
    await router.push('/approvals?approval=812')
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-812"]').text()).toContain('Create the issue')
  })

  it('returns to the pending list when the approval query is cleared', async () => {
    const pending = {
      id: 4,
      tool: 'memory_add',
      preview: 'Still waiting',
      status: 'pending',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
    }
    const decided = {
      id: 812,
      tool: 'create_issue',
      preview: 'Create the issue',
      status: 'executed',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
    }
    mockList.mockImplementation(async (status: string) => {
      if (status === 'pending') return { pendingCount: 1, approvals: [pending] }
      return { pendingCount: 1, approvals: [decided] }
    })
    mockGetOne.mockResolvedValue(decided)
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=812')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="approvals-tab-decided"]').classes()).toContain('btn-primary')
    await router.push('/approvals')
    await flushPromises()
    expect(wrapper.get('[data-testid="approvals-tab-pending"]').classes()).toContain('btn-primary')
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).toContain('Still waiting')
    expect(wrapper.find('[data-testid="approval-row-812"]').exists()).toBe(false)
  })

  it('drops a pending card once that approval is on the decided list', async () => {
    const pending = {
      id: 4,
      tool: 'memory_add',
      preview: 'Still waiting',
      status: 'pending',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: true,
    }
    const decided = {
      ...pending,
      status: 'executed',
      preview: 'Already decided',
      canAlwaysAllow: false,
    }
    let sawDecided = false
    mockList.mockImplementation(async (status: string) => {
      if (status === 'decided') {
        sawDecided = true
        return { pendingCount: 0, approvals: [decided] }
      }
      if (sawDecided) return { pendingCount: 0, approvals: [pending] }
      return { pendingCount: 1, approvals: [pending] }
    })
    mockGetOne.mockResolvedValue(pending)
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=4')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).toContain('Still waiting')
    await wrapper.get('[data-testid="approvals-tab-decided"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).toContain('Already decided')
    await wrapper.get('[data-testid="approvals-tab-pending"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="approval-row-4"]').exists()).toBe(false)
  })

  it('keeps a pending approval that is older than the pending page', async () => {
    const pending = {
      id: 4,
      tool: 'memory_add',
      preview: 'Still waiting',
      status: 'pending',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: true,
    }
    mockGetOne.mockResolvedValue(pending)
    mockList.mockResolvedValue({ pendingCount: 0, approvals: [] })
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=4')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="approvals-tab-pending"]').classes()).toContain('btn-primary')
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).toContain('Still waiting')
  })

  it('drops approve and reject when another session already decided it', async () => {
    const pending = {
      id: 4,
      tool: 'memory_add',
      preview: 'Still waiting',
      status: 'pending',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: true,
    }
    const decided = {
      ...pending,
      status: 'executed',
      preview: 'Already decided',
      canAlwaysAllow: false,
    }
    let reads = 0
    mockGetOne.mockImplementation(async () => {
      reads += 1
      return reads === 1 ? pending : decided
    })
    mockList.mockImplementation(async (status: string) => {
      if (status === 'decided') return { pendingCount: 0, approvals: [decided] }
      return { pendingCount: 0, approvals: [] }
    })
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=4')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="approvals-tab-decided"]').classes()).toContain('btn-primary')
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).toContain('Already decided')
  })

  it('refreshes a pending card when the pending list reloads without it', async () => {
    const pending = {
      id: 4,
      tool: 'memory_add',
      preview: 'Still waiting',
      status: 'pending',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: true,
    }
    const decided = {
      ...pending,
      status: 'executed',
      preview: 'Already decided',
      canAlwaysAllow: false,
    }
    mockGetOne.mockResolvedValue(pending)
    mockList.mockImplementation(async (status: string) => {
      if (status === 'pending') return { pendingCount: 1, approvals: [pending] }
      return { pendingCount: 0, approvals: [] }
    })
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=4')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).toContain('Still waiting')
    mockGetOne.mockResolvedValue(decided)
    mockList.mockImplementation(async (status: string) => {
      if (status === 'decided') return { pendingCount: 0, approvals: [decided] }
      return { pendingCount: 0, approvals: [] }
    })
    await useApprovalsStore().load('pending')
    await flushPromises()
    expect(wrapper.get('[data-testid="approvals-tab-decided"]').classes()).toContain('btn-primary')
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).toContain('Already decided')
  })

  it('replaces an approved card when a later decided refresh has finished', async () => {
    const approved = {
      id: 4,
      tool: 'memory_add',
      preview: 'Approved and waiting',
      status: 'approved',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
    }
    const executed = { ...approved, status: 'executed', preview: 'Now executed' }
    mockGetOne.mockResolvedValue(approved)
    mockList.mockImplementation(async () => ({ pendingCount: 0, approvals: [] }))
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=4')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).toContain('Approved and waiting')
    mockGetOne.mockResolvedValue(executed)
    await wrapper.get('[data-testid="approvals-tab-decided"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).toContain('Now executed')
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).not.toContain(
      'Approved and waiting'
    )
  })

  function deferredApproval() {
    let resolve: (approval: {
      id: number
      tool: string
      preview: string
      status: string
      expiresAt: number
      created: number
      requestedBy: { kind: 'chat' }
      sideEffect: 'write'
      canAlwaysAllow: boolean
    }) => void = () => undefined
    const promise = new Promise<Parameters<typeof resolve>[0]>((done) => {
      resolve = done
    })
    return { promise, resolve }
  }

  it('applies a pending refresh when a decided refresh overlaps it', async () => {
    const pending = {
      id: 4,
      tool: 'memory_add',
      preview: 'Still waiting',
      status: 'pending',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: true,
    }
    const executed = {
      ...pending,
      status: 'executed',
      preview: 'Now executed',
      canAlwaysAllow: false,
    }
    const later = deferredApproval()
    mockGetOne.mockResolvedValueOnce(pending).mockReturnValueOnce(later.promise)
    mockList.mockImplementation(async (status: string) => {
      if (status === 'pending') return { pendingCount: 1, approvals: [pending] }
      return { pendingCount: 0, approvals: [] }
    })
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=4')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    mockList.mockImplementation(async (status: string) => {
      if (status === 'pending') return { pendingCount: 0, approvals: [] }
      return { pendingCount: 0, approvals: [] }
    })
    const reloading = useApprovalsStore().load('pending')
    await flushPromises()
    await useApprovalsStore().load('decided')
    await flushPromises()
    later.resolve(executed)
    await reloading
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).toContain('Now executed')
  })

  it('applies an approved refresh when a pending refresh overlaps it', async () => {
    const approved = {
      id: 4,
      tool: 'memory_add',
      preview: 'Approved and waiting',
      status: 'approved',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
    }
    const executed = { ...approved, status: 'executed', preview: 'Now executed' }
    const later = deferredApproval()
    mockGetOne.mockResolvedValueOnce(approved).mockReturnValueOnce(later.promise)
    mockList.mockImplementation(async () => ({ pendingCount: 0, approvals: [] }))
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=4')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    const reloading = useApprovalsStore().load('decided')
    await flushPromises()
    await useApprovalsStore().load('pending')
    await flushPromises()
    later.resolve(executed)
    await reloading
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).toContain('Now executed')
  })

  it('hides approve and reject when the viewer cannot decide', async () => {
    const pending = {
      id: 4,
      tool: 'memory_add',
      preview: null,
      status: 'pending',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
      canDecide: false,
    }
    mockGetOne.mockResolvedValue(pending)
    mockList.mockResolvedValue({ pendingCount: 0, approvals: [] })
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=4')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).toContain('memory_add')
    expect(wrapper.find('[data-testid="approval-approve"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="approval-reject"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="approval-open-context"]').exists()).toBe(false)
  })

  it('shows the finished approval when the decided list still has the older status', async () => {
    const approved = {
      id: 4,
      tool: 'memory_add',
      preview: 'Approved and waiting',
      status: 'approved',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
      canDecide: true,
    }
    const executed = { ...approved, status: 'executed', preview: 'Now executed' }
    mockGetOne.mockResolvedValue(executed)
    mockList.mockImplementation(async (status: string) => ({
      pendingCount: 0,
      approvals: status === 'decided' ? [approved] : [],
    }))
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=4')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).toContain('Now executed')
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).not.toContain(
      'Approved and waiting'
    )
  })

  it('opens the hub for a call an app asked for through it', async () => {
    const fromHub = {
      id: 9,
      tool: 'mcp:96:create_issue',
      preview: 'create_issue — title: Printer jam',
      status: 'executed',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'hub' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
      canDecide: true,
    }
    mockGetOne.mockResolvedValue(fromHub)
    mockList.mockImplementation(async (status: string) => ({
      pendingCount: 0,
      approvals: status === 'decided' ? [fromHub] : [],
    }))
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/approvals', component: { template: '<div />' } },
        { path: '/apps/hub', component: { template: '<div />' } },
      ],
    })
    await router.push('/approvals?approval=9')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()

    await wrapper.get('[data-testid="approval-open-context"]').trigger('click')
    await flushPromises()

    expect(router.currentRoute.value.path).toBe('/apps/hub')
  })

  it('keeps a finished approval when an older read arrives later', async () => {
    const approved = {
      id: 4,
      tool: 'memory_add',
      preview: 'Approved and waiting',
      status: 'approved',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
      canDecide: true,
    }
    const executed = { ...approved, status: 'executed', preview: 'Now executed' }
    const stale = { ...approved, status: 'pending', preview: 'Still waiting', canDecide: true }
    const later = deferredApproval()
    mockGetOne.mockResolvedValueOnce(approved).mockReturnValueOnce(later.promise)
    let decidedRows: Array<typeof executed> = []
    mockList.mockImplementation(async (status: string) => ({
      pendingCount: 0,
      approvals: status === 'decided' ? decidedRows : [],
    }))
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=4')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    const reloading = useApprovalsStore().load('decided')
    await flushPromises()
    decidedRows = [executed]
    await useApprovalsStore().load('decided')
    await flushPromises()
    later.resolve(stale)
    await reloading
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).toContain('Now executed')
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).not.toContain('Still waiting')
  })

  it('drops the open card when a reload fails', async () => {
    const decided = {
      id: 812,
      tool: 'create_issue',
      preview: 'Create the issue',
      status: 'executed',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
      canDecide: true,
    }
    mockGetOne.mockResolvedValue(decided)
    mockList.mockImplementation(async (status: string) => {
      if (status === 'decided') return { pendingCount: 0, approvals: [decided] }
      return { pendingCount: 0, approvals: [] }
    })
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=812')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-812"]').text()).toContain('Create the issue')
    mockList.mockRejectedValue(new Error('down'))
    await useApprovalsStore().load('decided')
    await flushPromises()
    expect(wrapper.find('[data-testid="approval-row-812"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="approval-open-context"]').exists()).toBe(false)
  })

  it.each(['pending', 'executed'])(
    'shows a linked %s approval although its list does not load, also after a retry',
    async (status) => {
      const linked = {
        id: 812,
        tool: 'create_issue',
        preview: 'Create the issue',
        status,
        expiresAt: 1,
        created: 1,
        requestedBy: { kind: 'chat' as const },
        sideEffect: 'write' as const,
        canAlwaysAllow: false,
        canDecide: true,
      }
      mockGetOne.mockResolvedValue(linked)
      mockList.mockRejectedValue(new Error('down'))
      const router = createRouter({
        history: createMemoryHistory(),
        routes: [{ path: '/approvals', component: { template: '<div />' } }],
      })
      await router.push('/approvals?approval=812')
      const wrapper = mount(ApprovalsInbox, {
        global: { plugins: [router], stubs: { Icon: true } },
      })
      await flushPromises()

      // The list failed, and says so. The approval of the address was read on
      // its own: it can still be read, and decided while it waits.
      expect(wrapper.find('[data-testid="approvals-load-error"]').exists()).toBe(true)
      expect(wrapper.get('[data-testid="approval-row-812"]').text()).toContain('Create the issue')

      await wrapper.get('[data-testid="btn-approvals-retry"]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-testid="approvals-load-error"]').exists()).toBe(true)
      expect(wrapper.get('[data-testid="approval-row-812"]').text()).toContain('Create the issue')
    }
  )

  it('opens the linked approval again on retry, also when the list does not hold it', async () => {
    const decided = {
      id: 812,
      tool: 'create_issue',
      preview: 'Create the issue',
      status: 'executed',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
      canDecide: true,
    }
    mockGetOne.mockResolvedValue(decided)
    // Older than the page of the decided list: only the address names it.
    mockList.mockResolvedValue({ pendingCount: 0, approvals: [] })
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=812')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-812"]').text()).toContain('Create the issue')

    mockList.mockRejectedValueOnce(new Error('down'))
    await useApprovalsStore().load('decided')
    await flushPromises()
    expect(wrapper.find('[data-testid="approval-row-812"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="approvals-load-error"]').exists()).toBe(true)

    await wrapper.get('[data-testid="btn-approvals-retry"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="approvals-load-error"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="approval-row-812"]').text()).toContain('Create the issue')
    expect(mockGetOne).toHaveBeenCalledTimes(2)
  })

  it('tries the list of the open tab again, not the tab of the linked approval', async () => {
    const linked = {
      id: 31,
      tool: 'mcp:1:create',
      preview: 'Create ticket in Helpdesk',
      status: 'pending',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
      canDecide: true,
    }
    const earlier = { ...linked, id: 7, preview: 'Sent the report', status: 'executed' }
    let decidedIsDown = true
    mockGetOne.mockResolvedValue(linked)
    mockList.mockImplementation(async (status: string) => {
      if (status === 'pending') return { pendingCount: 1, approvals: [linked] }
      if (decidedIsDown) throw new Error('down')
      return { pendingCount: 1, approvals: [earlier] }
    })
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=31')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-31"]').text()).toContain('Create ticket')

    await wrapper.get('[data-testid="approvals-tab-decided"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="approvals-load-error"]').exists()).toBe(true)

    decidedIsDown = false
    await wrapper.get('[data-testid="btn-approvals-retry"]').trigger('click')
    await flushPromises()

    // The person stays on the earlier decisions, and they are loaded now.
    expect(wrapper.get('[data-testid="approvals-tab-decided"]').classes()).toContain('btn-primary')
    expect(wrapper.find('[data-testid="approvals-load-error"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="approval-row-7"]').text()).toContain('Sent the report')
    expect(wrapper.find('[data-testid="approval-row-31"]').exists()).toBe(false)

    // The linked approval is back on its own tab.
    await wrapper.get('[data-testid="approvals-tab-pending"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-31"]').text()).toContain('Create ticket')
  })

  it('does not put a waiting card back on retry when another session decided it meanwhile', async () => {
    const linked = {
      id: 31,
      tool: 'mcp:1:create',
      preview: 'Create ticket in Helpdesk',
      status: 'pending',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
      canDecide: true,
    }
    const finished = { ...linked, status: 'executed', preview: 'Created the ticket' }
    let waiting = true
    mockGetOne.mockResolvedValue(linked)
    mockList.mockImplementation(async (status: string) => {
      if (status === 'pending') {
        return waiting
          ? { pendingCount: 1, approvals: [linked] }
          : { pendingCount: 0, approvals: [] }
      }
      return { pendingCount: 0, approvals: waiting ? [] : [finished] }
    })
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=31')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-31"]').text()).toContain('Create ticket')

    mockList.mockRejectedValueOnce(new Error('down'))
    await useApprovalsStore().load('pending')
    await flushPromises()
    expect(wrapper.find('[data-testid="approvals-load-error"]').exists()).toBe(true)

    // The retry reads the approval while it still waits. Another session
    // decides it before the list answers, so the list no longer holds it.
    waiting = false
    mockGetOne.mockResolvedValueOnce(linked).mockResolvedValue(finished)
    await wrapper.get('[data-testid="btn-approvals-retry"]').trigger('click')
    await flushPromises()

    // No card to approve or reject, and the person stays on the tab they retried.
    expect(wrapper.get('[data-testid="approvals-tab-pending"]').classes()).toContain('btn-primary')
    expect(wrapper.find('[data-testid="approval-row-31"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="approvals-load-error"]').exists()).toBe(false)

    await wrapper.get('[data-testid="approvals-tab-decided"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-31"]').text()).toContain('Created the ticket')
  })

  it('drops the linked card, and a read on its way, when the lists are cleared for another account', async () => {
    const linked = {
      id: 812,
      tool: 'create_issue',
      preview: 'Create the issue',
      status: 'executed',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
      canDecide: true,
    }
    mockGetOne.mockResolvedValue(linked)
    // Older than the page of the decided list: only the card holds it.
    mockList.mockResolvedValue({ pendingCount: 0, approvals: [] })
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=812')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-812"]').text()).toContain('Create the issue')

    useApprovalsStore().reset()
    await flushPromises()
    expect(wrapper.find('[data-testid="approval-row-812"]').exists()).toBe(false)

    // The next approval is being read for the account before when the lists are cleared.
    let answer: (approval: typeof linked) => void = () => undefined
    mockGetOne.mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          answer = resolve
        })
    )
    await router.push('/approvals?approval=900')
    await flushPromises()
    useApprovalsStore().reset()
    answer({ ...linked, id: 900 })
    await flushPromises()

    expect(wrapper.find('[data-testid="approval-row-900"]').exists()).toBe(false)
  })

  it('still lists pending approvals when the linked approval cannot be loaded', async () => {
    const pending = {
      id: 4,
      tool: 'memory_add',
      preview: 'Still waiting',
      status: 'pending',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
    }
    mockList.mockImplementation(async (status: string) => {
      if (status === 'pending') return { pendingCount: 1, approvals: [pending] }
      return { pendingCount: 1, approvals: [] }
    })
    mockGetOne.mockRejectedValue(new Error('missing'))
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/approvals', component: { template: '<div />' } }],
    })
    await router.push('/approvals?approval=999')
    const wrapper = mount(ApprovalsInbox, {
      global: { plugins: [router], stubs: { Icon: true } },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="approval-row-4"]').text()).toContain('Still waiting')
    expect(wrapper.find('[data-testid="approvals-empty"]').exists()).toBe(false)
  })

  describe('a linked approval that could not be read', () => {
    const decided = {
      id: 812,
      tool: 'create_issue',
      preview: 'Create the issue',
      status: 'executed',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
      canDecide: true,
    }

    async function openInbox(path: string) {
      const router = createRouter({
        history: createMemoryHistory(),
        routes: [{ path: '/approvals', component: { template: '<div />' } }],
      })
      await router.push(path)
      const wrapper = mount(ApprovalsInbox, {
        global: { plugins: [router], stubs: { Icon: true } },
      })
      await flushPromises()
      return { router, wrapper }
    }

    beforeEach(() => {
      // Older than the page of either list: only the address names it.
      mockList.mockResolvedValue({ pendingCount: 0, approvals: [] })
    })

    it('says so and offers to try again, next to the list that did load', async () => {
      mockGetOne.mockRejectedValueOnce(new Error('down'))
      const { wrapper } = await openInbox('/approvals?approval=812')

      expect(wrapper.get('[data-testid="approvals-load-error"]').text()).toContain(
        'The approval this link names could not be loaded'
      )
      expect(wrapper.find('[data-testid="approvals-empty"]').exists()).toBe(false)

      mockGetOne.mockResolvedValue(decided)
      await wrapper.get('[data-testid="btn-approvals-retry"]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-testid="approvals-load-error"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="approval-row-812"]').text()).toContain('Create the issue')
    })

    it.each([403, 404])('offers no retry when the answer is %i', async (status) => {
      mockGetOne.mockRejectedValue(new ApiError(status, 'not there'))
      const { wrapper } = await openInbox('/approvals?approval=812')

      expect(wrapper.find('[data-testid="approvals-load-error"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="approvals-empty"]').text()).toContain(
        'Nothing needs your approval'
      )
    })

    it('keeps the retry when the list loads again and the approval still does not', async () => {
      mockGetOne.mockResolvedValue(decided)
      const { wrapper } = await openInbox('/approvals?approval=812')
      expect(wrapper.find('[data-testid="approval-row-812"]').exists()).toBe(true)

      mockList.mockRejectedValueOnce(new Error('down'))
      await useApprovalsStore().load('decided')
      await flushPromises()
      expect(wrapper.find('[data-testid="approval-row-812"]').exists()).toBe(false)

      // The list answers again, the approval does not.
      mockGetOne.mockRejectedValueOnce(new Error('down'))
      await wrapper.get('[data-testid="btn-approvals-retry"]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-testid="approval-row-812"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="approvals-load-error"]').text()).toContain(
        'The approval this link names could not be loaded'
      )

      await wrapper.get('[data-testid="btn-approvals-retry"]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-testid="approvals-load-error"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="approval-row-812"]').text()).toContain('Create the issue')
    })

    it('drops the retry when the approval turns out to be gone', async () => {
      mockGetOne.mockRejectedValueOnce(new Error('down'))
      const { wrapper } = await openInbox('/approvals?approval=812')
      expect(wrapper.find('[data-testid="approvals-load-error"]').exists()).toBe(true)

      mockGetOne.mockRejectedValue(new ApiError(404, 'not there'))
      await wrapper.get('[data-testid="btn-approvals-retry"]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-testid="approvals-load-error"]').exists()).toBe(false)
    })

    it('opens the tab of the approval on retry when the address came back to it', async () => {
      mockGetOne.mockResolvedValue(decided)
      const { router, wrapper } = await openInbox('/approvals?approval=812')
      expect(wrapper.find('[data-testid="approval-row-812"]').exists()).toBe(true)

      await router.push('/approvals')
      await flushPromises()
      expect(wrapper.find('[data-testid="approval-row-812"]').exists()).toBe(false)

      // Back on the same approval, and this read fails: the inbox stays on the waiting tab.
      mockGetOne.mockRejectedValueOnce(new Error('down'))
      await router.push('/approvals?approval=812')
      await flushPromises()
      expect(wrapper.find('[data-testid="approvals-load-error"]').exists()).toBe(true)

      await wrapper.get('[data-testid="btn-approvals-retry"]').trigger('click')
      await flushPromises()

      expect(wrapper.get('[data-testid="approval-row-812"]').text()).toContain('Create the issue')
      expect(wrapper.get('[data-testid="approvals-tab-decided"]').classes()).toContain(
        'btn-primary'
      )
    })
  })

  describe('another account under the mounted inbox', () => {
    const theirs = {
      id: 77,
      tool: 'mcp:1:create',
      preview: 'Create ticket in Helpdesk',
      status: 'pending',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'chat' as const },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
      canDecide: true,
    }

    it('loads what waits for that account, and says nothing is waiting only once it knows', async () => {
      const auth = useAuthStore()
      auth.user = { id: 1 } as typeof auth.user
      const router = createRouter({
        history: createMemoryHistory(),
        routes: [{ path: '/approvals', component: { template: '<div />' } }],
      })
      await router.push('/approvals')
      const wrapper = mount(ApprovalsInbox, {
        global: { plugins: [router], stubs: { Icon: true } },
      })
      await flushPromises()
      expect(wrapper.find('[data-testid="approvals-empty"]').exists()).toBe(true)

      let answer: (data: { pendingCount: number; approvals: (typeof theirs)[] }) => void = () =>
        undefined
      mockList.mockImplementationOnce(
        () =>
          new Promise((resolve) => {
            answer = resolve
          })
      )
      auth.user = { id: 2 } as typeof auth.user
      await nextTick()

      expect(wrapper.find('[data-testid="approvals-empty"]').exists()).toBe(false)

      answer({ pendingCount: 1, approvals: [theirs] })
      await flushPromises()

      expect(wrapper.get('[data-testid="approval-row-77"]').text()).toContain(
        'Create ticket in Helpdesk'
      )
    })

    it('says so with a retry when the list of that account does not load', async () => {
      const auth = useAuthStore()
      auth.user = { id: 1 } as typeof auth.user
      const router = createRouter({
        history: createMemoryHistory(),
        routes: [{ path: '/approvals', component: { template: '<div />' } }],
      })
      await router.push('/approvals')
      const wrapper = mount(ApprovalsInbox, {
        global: { plugins: [router], stubs: { Icon: true } },
      })
      await flushPromises()

      mockList.mockRejectedValueOnce(new Error('down'))
      auth.user = { id: 2 } as typeof auth.user
      await flushPromises()

      expect(wrapper.find('[data-testid="approvals-empty"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="btn-approvals-retry"]').exists()).toBe(true)
    })
  })

  describe('requests of one task run', () => {
    const request = (id: number) => ({
      id,
      tool: 'custom:note',
      preview: `Request ${id}`,
      status: 'pending',
      expiresAt: 1,
      created: 1,
      requestedBy: { kind: 'task_run' as const, runId: 3, taskId: 2 },
      sideEffect: 'write' as const,
      canAlwaysAllow: false,
    })

    async function openInbox() {
      mockList.mockResolvedValue({ pendingCount: 2, approvals: [request(1), request(2)] })
      const router = createRouter({
        history: createMemoryHistory(),
        routes: [{ path: '/approvals', component: { template: '<div />' } }],
      })
      await router.push('/approvals')
      const wrapper = mount(ApprovalsInbox, {
        global: { plugins: [router], stubs: { Icon: true } },
      })
      await flushPromises()
      return wrapper
    }

    it('drops a request that ended with the answer to another one', async () => {
      const wrapper = await openInbox()
      mockApprove.mockResolvedValue(request(1))
      mockList.mockResolvedValue({ pendingCount: 0, approvals: [] })

      await wrapper.get('[data-testid="approval-approve"]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-testid="approval-row-2"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="approvals-empty"]').exists()).toBe(true)
    })

    it('drops a request that is no longer open when it is answered, and says why', async () => {
      const wrapper = await openInbox()
      mockApprove.mockRejectedValue(new ApiError(404, 'Not found'))
      mockList.mockResolvedValue({ pendingCount: 1, approvals: [request(2)] })

      await wrapper.get('[data-testid="approval-approve"]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-testid="approval-row-1"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="approval-row-2"]').exists()).toBe(true)
      expect(mockShowError).toHaveBeenLastCalledWith(
        'This request is no longer open. It was already decided, has expired, or its chat was deleted.'
      )
    })

    it('names nobody when a request ended without an answer', async () => {
      const wrapper = await openInbox()
      mockList.mockResolvedValue({
        pendingCount: 0,
        approvals: [{ ...request(2), status: 'expired', decidedAt: 1_790_000_000 }],
      })

      await wrapper.get('[data-testid="approvals-tab-decided"]').trigger('click')
      await flushPromises()

      expect(wrapper.get('[data-testid="approval-decided-line"]').text()).toMatch(/^Expired · \S/)
    })
  })
})
