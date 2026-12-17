import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import AdminModerationPanel from '@/components/admin/AdminModerationPanel.vue'
import { adminModerationApi, type ModerationReport } from '@/services/api/moderationApi'
import { ApiError } from '@/services/api/httpClient'

const { success, error, confirm, prompt } = vi.hoisted(() => ({
  success: vi.fn(),
  error: vi.fn(),
  confirm: vi.fn(),
  prompt: vi.fn(),
}))

vi.mock('@/services/api/moderationApi', () => ({
  adminModerationApi: {
    listReports: vi.fn(),
    decide: vi.fn(),
    restore: vi.fn(),
    updateUserStatus: vi.fn(),
  },
}))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => ({ success, error }) }))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm, prompt }) }))

const report = (over: Partial<ModerationReport> = {}): ModerationReport =>
  ({
    id: 1,
    kind: 'shared_content',
    contentType: 'chat',
    contentId: 9,
    chatId: 9,
    reason: 'harassment',
    details: 'Insults me',
    snapshot: 'Shared chat text',
    status: 'open',
    action: null,
    decisionNote: null,
    notifiedAt: null,
    blocked: false,
    reporterId: 2,
    reporterEmail: 'reporter@example.com',
    reportedUserId: 3,
    reportedUserEmail: 'owner@example.com',
    reportedUserStatus: 'active',
    created: '2026-12-16 10:00:00',
    reviewedBy: null,
    reviewedAt: null,
    ...over,
  }) as ModerationReport

const mountPanel = async (reports: ModerationReport[]) => {
  vi.mocked(adminModerationApi.listReports).mockResolvedValue({
    success: true,
    reports,
    total: reports.length,
  } as never)
  const wrapper = mount(AdminModerationPanel)
  await flushPromises()
  return wrapper
}

describe('AdminModerationPanel', () => {
  beforeEach(() => {
    vi.mocked(adminModerationApi.listReports).mockReset()
    vi.mocked(adminModerationApi.decide).mockReset()
    vi.mocked(adminModerationApi.restore).mockReset()
    success.mockReset()
    error.mockReset()
    confirm.mockReset()
    prompt.mockReset()
  })

  it('shows what was reported and who reported it', async () => {
    const wrapper = await mountPanel([report()])

    expect(wrapper.get('[data-testid="report-kind-1"]').text()).toBe('Shared content')
    expect(wrapper.get('[data-testid="report-snapshot-1"]').text()).toBe('Shared chat text')
    expect(wrapper.text()).toContain('reporter@example.com')
    expect(wrapper.text()).toContain('owner@example.com')
  })

  it('offers removal and account actions only for shared content', async () => {
    const wrapper = await mountPanel([
      report(),
      report({ id: 2, kind: 'ai_output', reportedUserId: null, reportedUserEmail: null }),
    ])

    expect(wrapper.find('[data-testid="btn-remove-1"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="btn-account-suspended-1"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="btn-remove-2"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="btn-review-2"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="btn-account-suspended-2"]').exists()).toBe(false)
  })

  it('removes with the note the operator wrote', async () => {
    prompt.mockResolvedValue('  Insults in the shared chat  ')
    vi.mocked(adminModerationApi.decide).mockResolvedValue(
      report({ status: 'actioned', blocked: true })
    )
    const wrapper = await mountPanel([report()])

    await wrapper.get('[data-testid="btn-remove-1"]').trigger('click')
    await flushPromises()

    expect(adminModerationApi.decide).toHaveBeenCalledWith(
      1,
      'remove',
      'Insults in the shared chat'
    )
    expect(success).toHaveBeenCalledWith('Content removed from sharing')
    expect(adminModerationApi.listReports).toHaveBeenCalledTimes(2)
  })

  it('does nothing when the operator cancels', async () => {
    prompt.mockResolvedValue(null)
    const wrapper = await mountPanel([report()])

    await wrapper.get('[data-testid="btn-dismiss-1"]').trigger('click')
    await flushPromises()

    expect(adminModerationApi.decide).not.toHaveBeenCalled()
  })

  it('marks AI feedback reviewed without asking for a note', async () => {
    vi.mocked(adminModerationApi.decide).mockResolvedValue(
      report({ id: 2, kind: 'ai_output', status: 'reviewed' })
    )
    const wrapper = await mountPanel([report({ id: 2, kind: 'ai_output', reportedUserId: null })])

    await wrapper.get('[data-testid="btn-review-2"]').trigger('click')
    await flushPromises()

    expect(prompt).not.toHaveBeenCalled()
    expect(adminModerationApi.decide).toHaveBeenCalledWith(2, 'review', null)
  })

  it('says dismissing AI feedback emails nobody', async () => {
    prompt.mockResolvedValue(null)
    const wrapper = await mountPanel([report({ id: 2, kind: 'ai_output', reportedUserId: null })])

    await wrapper.get('[data-testid="btn-dismiss-2"]').trigger('click')
    await flushPromises()

    expect(prompt).toHaveBeenCalledWith(
      expect.objectContaining({
        message: expect.stringContaining('Nothing is emailed'),
        placeholder: 'Optional note. It stays on the report.',
      })
    )
  })

  it('restores removed content after confirmation', async () => {
    confirm.mockResolvedValue(true)
    vi.mocked(adminModerationApi.restore).mockResolvedValue(
      report({ status: 'actioned', blocked: false })
    )
    const wrapper = await mountPanel([report({ status: 'actioned', blocked: true })])

    expect(wrapper.find('[data-testid="report-blocked-1"]').exists()).toBe(true)
    await wrapper.get('[data-testid="btn-restore-1"]').trigger('click')
    await flushPromises()

    expect(adminModerationApi.restore).toHaveBeenCalledWith(1)
    expect(success).toHaveBeenCalledWith('Sharing restored')
  })

  it('asks once and suspends an account its sign-in manages with the confirmation', async () => {
    vi.mocked(adminModerationApi.updateUserStatus)
      .mockReset()
      .mockRejectedValueOnce(new ApiError(409, 'managed', 'MANAGED_ACCOUNT'))
      .mockResolvedValueOnce({ id: 3, email: 'owner@example.com', accountStatus: 'suspended' })
    confirm.mockResolvedValue(true)
    const wrapper = await mountPanel([report()])

    await wrapper.get('[data-testid="btn-account-suspended-1"]').trigger('click')
    await flushPromises()

    expect(confirm).toHaveBeenCalledTimes(2)
    expect(confirm.mock.calls[1][0]).toMatchObject({
      acknowledge: 'I understand. Change it anyway.',
    })
    expect(vi.mocked(adminModerationApi.updateUserStatus).mock.calls).toEqual([
      [3, 'suspended', undefined],
      [3, 'suspended', 3],
    ])
    expect(success).toHaveBeenCalledWith('Account status updated')
  })

  it('steps back a page when deciding empties the last one', async () => {
    prompt.mockResolvedValue('')
    vi.mocked(adminModerationApi.decide).mockResolvedValue(report({ id: 26, status: 'dismissed' }))
    const firstPage = Array.from({ length: 25 }, (_, i) => report({ id: i + 1 }))
    vi.mocked(adminModerationApi.listReports)
      .mockResolvedValueOnce({ success: true, reports: firstPage, total: 26 } as never)
      .mockResolvedValueOnce({ success: true, reports: [report({ id: 26 })], total: 26 } as never)
      .mockResolvedValueOnce({ success: true, reports: [], total: 25 } as never)
      .mockResolvedValueOnce({ success: true, reports: firstPage, total: 25 } as never)
    const wrapper = mount(AdminModerationPanel)
    await flushPromises()
    await wrapper.get('[data-testid="btn-page-next"]').trigger('click')
    await flushPromises()

    await wrapper.get('[data-testid="btn-dismiss-26"]').trigger('click')
    await flushPromises()

    expect(adminModerationApi.listReports).toHaveBeenLastCalledWith('open', 1, 25)
    expect(wrapper.find('[data-testid="empty-state"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="report-snapshot-1"]').exists()).toBe(true)
  })

  it('shows the server reason when a decision fails', async () => {
    prompt.mockResolvedValue('')
    vi.mocked(adminModerationApi.decide).mockRejectedValue(new Error('Report is already closed'))
    const wrapper = await mountPanel([report()])

    await wrapper.get('[data-testid="btn-dismiss-1"]').trigger('click')
    await flushPromises()

    expect(adminModerationApi.decide).toHaveBeenCalledWith(1, 'dismiss', null)
    expect(error).toHaveBeenCalledWith('Report is already closed')
  })
})
