import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import FileShareDialog from '@/components/files/FileShareDialog.vue'
import { ApiError } from '@/services/api/httpClient'
import { getShareInfo, shareFile, unshareFile } from '@/services/filesService'

const { confirm } = vi.hoisted(() => ({ confirm: vi.fn() }))

vi.mock('@/services/filesService', () => ({
  getShareInfo: vi.fn(),
  shareFile: vi.fn(),
  unshareFile: vi.fn(),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm }),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ error: vi.fn(), success: vi.fn() }),
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ apiBaseUrl: 'https://api.example.com/' }),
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

let wrapper: VueWrapper
let opener: HTMLButtonElement

/** Mounts the dialog closed, focuses the opener, then opens it, as a row button does. */
const openFromButton = async () => {
  wrapper = mount(FileShareDialog, {
    attachTo: document.body,
    props: { isOpen: false, fileId: 7, filename: 'offer.pdf' },
    global: { stubs: { Teleport: true, Transition: false } },
  })
  opener.focus()
  await wrapper.setProps({ isOpen: true })
  await flushPromises()
}

const press = (key: string, init: KeyboardEventInit = {}) => {
  const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...init })
  ;(document.activeElement ?? document.body).dispatchEvent(event)
  return event
}

const testId = (id: string) => `[data-testid="${id}"]`

describe('FileShareDialog keyboard', () => {
  beforeEach(() => {
    confirm.mockReset().mockResolvedValue(false)
    vi.mocked(getShareInfo).mockReset().mockResolvedValue(NONE)
    vi.mocked(shareFile).mockReset()
    vi.mocked(unshareFile).mockReset()
    opener = document.createElement('button')
    document.body.appendChild(opener)
  })

  afterEach(() => {
    wrapper.unmount()
    opener.remove()
  })

  it('moves focus into the dialog when it opens', async () => {
    await openFromButton()

    expect(document.activeElement).toBe(wrapper.get(testId('btn-file-share-close')).element)
  })

  it('closes on Escape while focus is outside the panel', async () => {
    await openFromButton()
    opener.focus()

    press('Escape')

    expect(wrapper.emitted('close')).toHaveLength(1)
  })

  it('gives focus back to the button that opened it', async () => {
    await openFromButton()

    await wrapper.setProps({ isOpen: false })
    await flushPromises()

    expect(document.activeElement).toBe(opener)
  })

  it('keeps Tab and Shift+Tab inside the panel', async () => {
    await openFromButton()
    const first = wrapper.get(testId('btn-file-share-close')).element
    const last = wrapper.get(testId('btn-file-share-create')).element

    const back = press('Tab', { shiftKey: true })
    expect(back.defaultPrevented).toBe(true)
    expect(document.activeElement).toBe(last)

    const forward = press('Tab')
    expect(forward.defaultPrevented).toBe(true)
    expect(document.activeElement).toBe(first)
  })

  it('pulls Tab back into the panel from the page behind it', async () => {
    await openFromButton()
    opener.focus()

    press('Tab')

    expect(document.activeElement).toBe(wrapper.get(testId('btn-file-share-close')).element)
  })

  it('leaves the keyboard to the revoke confirmation while it is open', async () => {
    vi.mocked(getShareInfo).mockResolvedValue(LIVE)
    let answer: (ok: boolean) => void = () => {}
    confirm.mockReturnValue(new Promise<boolean>((resolve) => (answer = resolve)))
    await openFromButton()

    await wrapper.get(testId('btn-file-share-revoke')).trigger('click')
    opener.focus()
    const tab = press('Tab')
    press('Escape')

    expect(tab.defaultPrevented).toBe(false)
    expect(document.activeElement).toBe(opener)
    expect(wrapper.emitted('close')).toBeUndefined()

    answer(false)
    await flushPromises()
    press('Escape')

    expect(wrapper.emitted('close')).toHaveLength(1)
  })

  it('ignores an Escape that another layer already handled', async () => {
    await openFromButton()
    const handled = (event: KeyboardEvent) => event.preventDefault()
    document.addEventListener('keydown', handled, true)

    press('Escape')
    document.removeEventListener('keydown', handled, true)

    expect(wrapper.emitted('close')).toBeUndefined()
  })

  it('puts focus on the new link after it is created', async () => {
    vi.mocked(shareFile).mockResolvedValue({ ...LIVE, success: true })
    await openFromButton()

    await wrapper.get(testId('btn-file-share-create')).trigger('click')
    await flushPromises()

    expect(document.activeElement).toBe(wrapper.get(testId('file-share-url')).element)
  })

  it('keeps focus in the dialog when the file turns out to be removed from sharing', async () => {
    vi.mocked(shareFile).mockRejectedValue(
      new ApiError(403, 'This file was removed from sharing.', 'content_blocked')
    )
    await openFromButton()

    wrapper.get<HTMLButtonElement>(testId('btn-file-share-create')).element.focus()
    await wrapper.get(testId('btn-file-share-create')).trigger('click')
    await flushPromises()

    expect(document.activeElement).toBe(wrapper.get(testId('btn-file-share-close')).element)
  })

  it('puts focus on the create form after the link is revoked', async () => {
    vi.mocked(getShareInfo).mockResolvedValue(LIVE)
    vi.mocked(unshareFile).mockResolvedValue({ success: true, message: '' })
    confirm.mockResolvedValue(true)
    await openFromButton()

    await wrapper.get(testId('btn-file-share-revoke')).trigger('click')
    await flushPromises()

    expect(document.activeElement).toBe(wrapper.get(testId('file-share-days')).element)
  })
})
