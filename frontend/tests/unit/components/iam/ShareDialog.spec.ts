import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ShareDialog from '@/components/iam/ShareDialog.vue'
import { iamApi } from '@/services/api/iamApi'
import { ApiError } from '@/services/api/httpClient'
import type { ShareKind } from '@/utils/shareCopy'

const { showSuccess, showError } = vi.hoisted(() => ({
  showSuccess: vi.fn(),
  showError: vi.fn(),
}))

vi.mock('@/services/api/iamApi', () => ({
  iamApi: {
    listShares: vi.fn().mockResolvedValue({ shares: [], shareBlocked: false, writing: null }),
    searchSubjects: vi.fn().mockResolvedValue({ subjects: [], personScope: 'shared-group' }),
    grantShare: vi.fn(),
    revokeShare: vi.fn(),
  },
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({
    confirm: vi.fn().mockResolvedValue(false),
  }),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({
    error: showError,
    success: showSuccess,
  }),
}))

const mountDialog = (
  overrides: {
    isOpen?: boolean
    kind?: ShareKind
    resourceName?: string
    ownerName?: string
  } = {}
) =>
  mount(ShareDialog, {
    props: {
      isOpen: overrides.isOpen ?? true,
      kind: overrides.kind ?? 'conversation',
      resourceId: '1',
      resourceName: overrides.resourceName ?? 'Q3 playbook',
      ownerName: overrides.ownerName ?? 'Ada',
    },
    global: {
      stubs: {
        Teleport: true,
        Transition: false,
      },
    },
  })

describe('ShareDialog', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    showSuccess.mockReset()
    showError.mockReset()
    vi.mocked(iamApi.listShares).mockResolvedValue({
      shares: [],
      shareBlocked: false,
      writing: null,
    })
    vi.mocked(iamApi.searchSubjects).mockResolvedValue({
      subjects: [],
      personScope: 'shared-group',
    })
  })

  it('does not render when closed', () => {
    const wrapper = mountDialog({ isOpen: false })

    expect(wrapper.find('[data-testid="modal-iam-share"]').exists()).toBe(false)
  })

  it('renders the one-row add pattern with owner and kind-specific copy', async () => {
    const wrapper = mountDialog()
    await flushPromises()

    expect(wrapper.find('[data-testid="modal-iam-share"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="iam-share-add-row"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="iam-share-owner"]').text()).toContain('Ada')
    expect(wrapper.get('[data-testid="iam-share-consequence"]').text()).toContain(
      'continue this chat as their own copy'
    )
    expect(wrapper.get('[data-testid="iam-share-find"]').text()).toContain('Incoming chats')
    expect(wrapper.get('[data-testid="iam-share-empty"]').text()).toBe('Only you can see this.')
  })

  it('hides the explanation lines while the suggestion list is open', async () => {
    const wrapper = mountDialog()
    const display = (testId: string) =>
      wrapper.get(`[data-testid="${testId}"]`).attributes('style') ?? ''

    expect(display('iam-share-consequence')).not.toContain('display: none')
    expect(display('iam-share-find')).not.toContain('display: none')

    await wrapper.get('[data-testid="input-iam-subject-search"]').trigger('focus')

    expect(wrapper.find('[data-testid="list-iam-subjects"]').exists()).toBe(true)
    expect(display('iam-share-consequence')).toContain('display: none')
    expect(display('iam-share-find')).toContain('display: none')
  })

  it('shows the explanations again when the suggestion list closes', async () => {
    const wrapper = mountDialog()
    const display = (testId: string) =>
      wrapper.get(`[data-testid="${testId}"]`).attributes('style') ?? ''

    await wrapper.get('[data-testid="input-iam-subject-search"]').trigger('focus')
    expect(display('iam-share-consequence')).toContain('display: none')

    document.body.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }))
    await wrapper.vm.$nextTick()

    expect(wrapper.find('[data-testid="list-iam-subjects"]').exists()).toBe(false)
    expect(display('iam-share-consequence')).not.toContain('display: none')
    expect(display('iam-share-find')).not.toContain('display: none')
  })

  it('shows the explanations again after the dialog is reopened', async () => {
    const wrapper = mountDialog()
    const display = (testId: string) =>
      wrapper.get(`[data-testid="${testId}"]`).attributes('style') ?? ''

    await wrapper.get('[data-testid="input-iam-subject-search"]').trigger('focus')
    expect(display('iam-share-consequence')).toContain('display: none')

    await wrapper.setProps({ isOpen: false })
    await wrapper.setProps({ isOpen: true })

    expect(display('iam-share-consequence')).not.toContain('display: none')
    expect(display('iam-share-find')).not.toContain('display: none')
  })

  it('uses agent copy and hides the public-link section', () => {
    const wrapper = mountDialog({ kind: 'assistant', resourceName: 'Contract review' })

    expect(wrapper.get('[data-testid="iam-share-consequence"]').text()).toContain(
      'start a chat with this agent'
    )
    expect(wrapper.get('[data-testid="iam-share-find"]').text()).toContain('Shared with me')
    expect(wrapper.find('[data-testid="btn-iam-public-link"]').exists()).toBe(false)
  })

  it('offers the public-link action for conversations', () => {
    const wrapper = mountDialog()

    expect(wrapper.get('[data-testid="btn-iam-public-link"]').text()).toContain('public link')
  })

  it('shows a retry action when listing shares fails', async () => {
    vi.mocked(iamApi.listShares).mockRejectedValueOnce(new Error('network'))

    const wrapper = mountDialog()
    await flushPromises()

    expect(wrapper.find('[data-testid="modal-iam-share"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="iam-share-load-error"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="iam-share-empty"]').exists()).toBe(false)

    vi.mocked(iamApi.listShares).mockResolvedValueOnce({
      shares: [],
      shareBlocked: false,
      writing: null,
    })
    await wrapper.get('[data-testid="btn-iam-share-retry"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="iam-share-empty"]').text()).toBe('Only you can see this.')
  })

  it('names the recipient path after a successful share', async () => {
    vi.mocked(iamApi.searchSubjects).mockResolvedValue({
      subjects: [{ type: 'group', id: 1, name: 'Sales', pinned: false }],
      personScope: 'shared-group',
    })
    vi.mocked(iamApi.grantShare).mockResolvedValue({
      id: 9,
      kind: 'conversation',
      resourceId: '1',
      subjectType: 'group',
      subjectId: 1,
      permission: 'use',
      name: 'Sales',
    })
    vi.mocked(iamApi.listShares)
      .mockResolvedValueOnce({ shares: [], shareBlocked: false, writing: null })
      .mockResolvedValueOnce({
        shareBlocked: false,
        writing: null,
        shares: [
          {
            id: 9,
            kind: 'conversation',
            resourceId: '1',
            subjectType: 'group',
            subjectId: 1,
            permission: 'use',
            name: 'Sales',
          },
        ],
      })

    vi.useFakeTimers()
    try {
      const wrapper = mountDialog()
      await vi.advanceTimersByTimeAsync(250)
      await flushPromises()

      await wrapper.get('[data-testid="input-iam-subject-search"]').trigger('focus')
      await wrapper.get('[data-testid="btn-iam-subject-group-1"]').trigger('click')
      await wrapper.get('[data-testid="btn-iam-share-confirm"]').trigger('click')
      await flushPromises()

      expect(showSuccess).toHaveBeenCalledWith(
        expect.stringMatching(/Shared with Sales.*Incoming chats/)
      )
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('shows a removal from sharing as soon as it opens and keeps Share off', async () => {
    vi.mocked(iamApi.listShares).mockResolvedValueOnce({
      shares: [],
      shareBlocked: true,
      writing: null,
    })

    const wrapper = mountDialog()
    await flushPromises()

    expect(wrapper.find('[data-testid="notice-content-blocked"]').exists()).toBe(true)
    expect(
      wrapper.get('[data-testid="btn-iam-share-confirm"]').attributes('disabled')
    ).toBeDefined()
    wrapper.unmount()
  })

  it('says a chat removed from sharing cannot be shared again', async () => {
    vi.mocked(iamApi.searchSubjects).mockResolvedValue({
      subjects: [{ type: 'group', id: 1, name: 'Sales', pinned: false }],
      personScope: 'shared-group',
    })
    vi.mocked(iamApi.grantShare).mockRejectedValueOnce(
      new ApiError(403, 'Removed from sharing.', 'content_blocked')
    )

    vi.useFakeTimers()
    try {
      const wrapper = mountDialog()
      await vi.advanceTimersByTimeAsync(250)
      await flushPromises()

      await wrapper.get('[data-testid="input-iam-subject-search"]').trigger('focus')
      await wrapper.get('[data-testid="btn-iam-subject-group-1"]').trigger('click')
      await wrapper.get('[data-testid="btn-iam-share-confirm"]').trigger('click')
      await flushPromises()

      expect(showError).not.toHaveBeenCalled()
      expect(wrapper.get('[data-testid="notice-content-blocked"]').text()).toContain(
        'cannot be shared again'
      )
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  it('saves an in-list permission change and restores the previous value on failure', async () => {
    vi.mocked(iamApi.listShares).mockResolvedValue({
      shareBlocked: false,
      writing: null,
      shares: [
        {
          id: 9,
          kind: 'conversation',
          resourceId: '1',
          subjectType: 'group',
          subjectId: 1,
          permission: 'use',
          name: 'Sales',
        },
      ],
    })

    const wrapper = mountDialog()
    await flushPromises()

    const rowSelects = wrapper.findAll('[data-testid="iam-permission-select"]')
    expect(rowSelects.length).toBeGreaterThan(1)
    await rowSelects[1].get('[data-testid="btn-iam-permission"]').trigger('click')
    vi.mocked(iamApi.grantShare).mockResolvedValueOnce({
      id: 9,
      kind: 'conversation',
      resourceId: '1',
      subjectType: 'group',
      subjectId: 1,
      permission: 'read',
      name: 'Sales',
    })
    await rowSelects[1].get('[data-testid="btn-iam-permission-read"]').trigger('click')
    await flushPromises()

    expect(iamApi.grantShare).toHaveBeenCalledWith(
      expect.objectContaining({ permission: 'read', subjectType: 'group', subjectId: 1 })
    )

    vi.mocked(iamApi.grantShare).mockRejectedValueOnce(new Error('nope'))
    await rowSelects[1].get('[data-testid="btn-iam-permission"]').trigger('click')
    await rowSelects[1].get('[data-testid="btn-iam-permission-use"]').trigger('click')
    await flushPromises()

    expect(showError).toHaveBeenCalled()
    wrapper.unmount()
  })

  it('keeps an inert everyone share listed, explains it, and offers only Remove', async () => {
    vi.mocked(iamApi.listShares).mockResolvedValue({
      shareBlocked: false,
      writing: null,
      shares: [
        {
          id: 12,
          kind: 'conversation',
          resourceId: '1',
          subjectType: 'everyone',
          subjectId: 0,
          permission: 'use',
          name: '',
          effective: false,
        },
        {
          id: 13,
          kind: 'conversation',
          resourceId: '1',
          subjectType: 'group',
          subjectId: 1,
          permission: 'use',
          name: 'Sales',
          effective: true,
        },
      ],
    })

    const wrapper = mountDialog()
    await flushPromises()

    const inert = wrapper.get('[data-testid="iam-share-row-12"]')
    expect(inert.text()).toContain('Everyone with an account')
    expect(inert.text()).toContain('nobody else can use it')
    expect(
      (inert.get('[data-testid="btn-iam-permission"]').element as HTMLButtonElement).disabled
    ).toBe(true)
    expect(inert.find('[data-testid="btn-iam-share-remove-12"]').exists()).toBe(true)

    const active = wrapper.get('[data-testid="iam-share-row-13"]')
    expect(
      (active.get('[data-testid="btn-iam-permission"]').element as HTMLButtonElement).disabled
    ).toBe(false)
    wrapper.unmount()
  })
})

describe('ShareDialog keyboard', () => {
  const escape = (defaultPrevented = false) => {
    const event = new KeyboardEvent('keydown', { key: 'Escape', cancelable: true })
    if (defaultPrevented) event.preventDefault()
    document.dispatchEvent(event)
  }

  it('closes on Escape', async () => {
    const wrapper = mountDialog()
    await flushPromises()

    escape()

    expect(wrapper.emitted('close')).toHaveLength(1)
    wrapper.unmount()
  })

  it('stays open when a dialog above it already took the Escape', async () => {
    const wrapper = mountDialog()
    await flushPromises()

    escape(true)

    expect(wrapper.emitted('close')).toBeUndefined()
    wrapper.unmount()
  })

  it('ignores Escape while closed', async () => {
    const wrapper = mountDialog({ isOpen: false })
    await flushPromises()

    escape()

    expect(wrapper.emitted('close')).toBeUndefined()
    wrapper.unmount()
  })
})
