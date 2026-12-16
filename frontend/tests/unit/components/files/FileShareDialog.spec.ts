import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import FileShareDialog from '@/components/files/FileShareDialog.vue'
import { getShareInfo, shareFile, unshareFile } from '@/services/filesService'
import { ApiError } from '@/services/api/httpClient'

const { showSuccess, showError, confirm } = vi.hoisted(() => ({
  showSuccess: vi.fn(),
  showError: vi.fn(),
  confirm: vi.fn(),
}))

vi.mock('@/services/filesService', () => ({
  getShareInfo: vi.fn(),
  shareFile: vi.fn(),
  unshareFile: vi.fn(),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm }),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ error: showError, success: showSuccess }),
}))

const config = vi.hoisted(() => ({ apiBaseUrl: 'https://api.example.com/' }))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => config,
}))

const NONE = {
  is_public: false,
  share_url: null,
  share_token: null,
  expires_at: null,
  is_expired: false,
}

const LIVE = {
  is_public: true,
  share_url: '/api/v1/public/files/abc',
  share_token: 'abc',
  expires_at: 1_800_000_000,
  is_expired: false,
}

const mountDialog = () =>
  mount(FileShareDialog, {
    props: { isOpen: true, fileId: 7, filename: 'offer.pdf' },
    global: { stubs: { Teleport: true, Transition: false } },
  })

describe('FileShareDialog', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    config.apiBaseUrl = 'https://api.example.com/'
    vi.mocked(getShareInfo).mockReset()
    vi.mocked(shareFile).mockReset()
    vi.mocked(unshareFile).mockReset()
    showSuccess.mockReset()
    showError.mockReset()
    confirm.mockReset()
  })

  it('offers to create a link when the file has none', async () => {
    vi.mocked(getShareInfo).mockResolvedValue(NONE)
    vi.mocked(shareFile).mockResolvedValue({ ...LIVE, success: true })
    const wrapper = mountDialog()
    await flushPromises()

    await wrapper.get('[data-testid="file-share-days"]').setValue('30')
    await wrapper.get('[data-testid="btn-file-share-create"]').trigger('click')
    await flushPromises()

    expect(shareFile).toHaveBeenCalledWith(7, 30)
    expect((wrapper.get('[data-testid="file-share-url"]').element as HTMLInputElement).value).toBe(
      'https://api.example.com/api/v1/public/files/abc'
    )
    expect(wrapper.emitted('changed')).toHaveLength(1)
  })

  it('gives the page origin to a link on a relative API base', async () => {
    config.apiBaseUrl = ''
    vi.mocked(getShareInfo).mockResolvedValue(LIVE)
    const wrapper = mountDialog()
    await flushPromises()

    expect((wrapper.get('[data-testid="file-share-url"]').element as HTMLInputElement).value).toBe(
      `${window.location.origin}/api/v1/public/files/abc`
    )
  })

  it('treats an expired link as no link', async () => {
    vi.mocked(getShareInfo).mockResolvedValue({ ...LIVE, is_expired: true })
    const wrapper = mountDialog()
    await flushPromises()

    expect(wrapper.find('[data-testid="file-share-none"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="file-share-active"]').exists()).toBe(false)
  })

  it('revokes only after the person confirms', async () => {
    vi.mocked(getShareInfo).mockResolvedValue(LIVE)
    vi.mocked(unshareFile).mockResolvedValue({ success: true, message: '' })
    const wrapper = mountDialog()
    await flushPromises()

    confirm.mockResolvedValueOnce(false)
    await wrapper.get('[data-testid="btn-file-share-revoke"]').trigger('click')
    await flushPromises()
    expect(unshareFile).not.toHaveBeenCalled()

    confirm.mockResolvedValueOnce(true)
    await wrapper.get('[data-testid="btn-file-share-revoke"]').trigger('click')
    await flushPromises()
    expect(unshareFile).toHaveBeenCalledWith(7)
    expect(wrapper.find('[data-testid="file-share-none"]').exists()).toBe(true)
  })

  it('says so when the link cannot be loaded', async () => {
    vi.mocked(getShareInfo).mockRejectedValue(new Error('offline'))
    const wrapper = mountDialog()
    await flushPromises()

    expect(wrapper.find('[data-testid="file-share-error"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="btn-file-share-create"]').exists()).toBe(false)
  })

  it('explains a file removed from sharing and keeps the create button off', async () => {
    vi.mocked(getShareInfo).mockResolvedValue(NONE)
    vi.mocked(shareFile).mockRejectedValue(
      new ApiError(403, 'This file was removed from sharing.', 'content_blocked')
    )
    const wrapper = mountDialog()
    await flushPromises()

    await wrapper.get('[data-testid="btn-file-share-create"]').trigger('click')
    await flushPromises()

    expect(showError).not.toHaveBeenCalled()
    expect(wrapper.get('[data-testid="notice-content-blocked"]').text()).toContain(
      'cannot be shared again'
    )
    expect(
      wrapper.get('[data-testid="btn-file-share-create"]').attributes('disabled')
    ).toBeDefined()
  })

  it('shows the removal as soon as it opens, before anyone tries', async () => {
    vi.mocked(getShareInfo).mockResolvedValue({ ...NONE, share_blocked: true })
    const wrapper = mountDialog()
    await flushPromises()

    expect(wrapper.find('[data-testid="notice-content-blocked"]').exists()).toBe(true)
    expect(
      wrapper.get('[data-testid="btn-file-share-create"]').attributes('disabled')
    ).toBeDefined()
    expect(shareFile).not.toHaveBeenCalled()
  })
})
