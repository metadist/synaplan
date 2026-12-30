import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import FileSelectionModal from '@/components/FileSelectionModal.vue'
import files from '@/i18n/locales/en/files.json'
import filesService, { UploadFailedError, type FileItem } from '@/services/filesService'

const notify = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => notify }))

const { limit, storage } = files.files.refusal.file
const ENGLISH = 'Rate limit exceeded for FILE_ANALYSIS. Used: 10/10'
const LIMIT_TOAST_MS = 10000

const upload = vi.spyOn(filesService, 'uploadFiles')
const process = vi.spyOn(filesService, 'processFile')

/** What the list of the picker shows. */
const listed: { files: Partial<FileItem>[] } = { files: [] }

const PickerStub = {
  template: '<div />',
  data: () => ({ files: listed.files }),
  methods: { reload: () => Promise.resolve(), resetToMine: () => Promise.resolve() },
}

function mountModal(): VueWrapper {
  return mount(FileSelectionModal, {
    props: { visible: true },
    global: {
      stubs: {
        Teleport: true,
        Icon: true,
        FilePickerBrowser: PickerStub,
        FileContentModal: true,
        ConfirmDialog: true,
      },
    },
  })
}

async function pick(wrapper: VueWrapper, names: string[]): Promise<void> {
  const input = wrapper.get<HTMLInputElement>('[data-testid="input-file-selection-upload"]')
  const value = names.map((name) => new File(['x'], name))
  Object.defineProperty(input.element, 'files', { value, configurable: true })
  await input.trigger('change')
  await flushPromises()
}

const refused = (filename: string, code: string, error?: string) => ({
  success: false,
  files: [],
  errors: [{ filename, code, error }],
  total_time_ms: 1,
  process_level: 'store',
})

const stored = (id: number, filename: string) => ({
  success: true,
  files: [
    {
      id,
      filename,
      size: 1,
      mime: 'application/pdf',
      path: '',
      group_key: '',
      processing_time_ms: 1,
    },
  ],
  errors: [],
  total_time_ms: 1,
  process_level: 'store',
})

describe('FileSelectionModal refusals', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    upload.mockReset()
    process.mockReset()
    setActivePinia(createPinia())
  })

  it('says one sentence for each reason, whichever step refused the file', async () => {
    upload
      .mockResolvedValueOnce(refused('a.pdf', 'storage_full'))
      .mockResolvedValueOnce(refused('b.pdf', 'storage_full', ENGLISH))
      .mockResolvedValueOnce(refused('c.zip', 'type_refused'))
    await pick(mountModal(), ['a.pdf', 'b.pdf', 'c.zip'])

    expect(notify.error.mock.calls).toEqual([
      [storage.ask.replace('{name}', 'a.pdf, b.pdf'), LIMIT_TOAST_MS],
      ['c.zip: this kind of file cannot be added.'],
    ])
    expect(notify.success).not.toHaveBeenCalled()
  })

  it('says a limit that stops the reading after the upload once', async () => {
    upload.mockResolvedValueOnce(stored(1, 'a.pdf')).mockResolvedValueOnce(stored(2, 'b.pdf'))
    process.mockResolvedValue({
      success: false,
      status: 'uploaded',
      error: ENGLISH,
      code: 'rate_limited',
    })
    await pick(mountModal(), ['a.pdf', 'b.pdf'])

    expect(notify.success).toHaveBeenCalledTimes(1)
    expect(process.mock.calls).toEqual([[1], [2]])
    expect(notify.error.mock.calls).toEqual([
      [limit.ask.replace('{name}', 'a.pdf, b.pdf'), LIMIT_TOAST_MS],
    ])
  })

  it('says that a file was added but not read when the reading fails without a reason', async () => {
    upload.mockResolvedValueOnce(stored(1, 'a.pdf')).mockResolvedValueOnce(stored(2, 'b.pdf'))
    process
      .mockResolvedValueOnce({ success: false, status: 'error', error: ENGLISH })
      .mockResolvedValueOnce({ success: true, status: 'vectorized' })
    await pick(mountModal(), ['a.pdf', 'b.pdf'])

    expect(notify.error.mock.calls).toEqual([
      [files.fileSelection.readFailed.replace('{name}', 'a.pdf')],
    ])
  })

  it('says how a large file ended that a worker went on with', async () => {
    vi.useFakeTimers()
    try {
      listed.files = [{ id: 1, filename: 'a.ics', status: 'vectorizing' }]
      upload.mockResolvedValueOnce(stored(1, 'a.ics'))
      process.mockResolvedValueOnce({ success: true, status: 'vectorizing' })
      await pick(mountModal(), ['a.ics'])
      await vi.advanceTimersByTimeAsync(4000)
      expect(notify.error).not.toHaveBeenCalled()

      Object.assign(listed.files[0], { status: 'extracted', failure: 'not_saved' })
      await vi.advanceTimersByTimeAsync(6000)
      expect(notify.error.mock.calls).toEqual([[`a.ics: ${files.files.failure.not_saved}`]])
    } finally {
      vi.useRealTimers()
      listed.files = []
    }
  })

  it('never shows the words of the server or of the browser', async () => {
    upload
      .mockRejectedValueOnce(new UploadFailedError('server_error', ENGLISH, 500))
      .mockRejectedValueOnce(new TypeError(ENGLISH))
      .mockResolvedValueOnce(stored(3, 'c.pdf'))
    process.mockRejectedValueOnce(new Error(ENGLISH))
    await pick(mountModal(), ['a.pdf', 'b.pdf', 'c.pdf'])

    const { uploadFailed, readFailed } = files.fileSelection
    expect(notify.error.mock.calls).toEqual([
      [uploadFailed.server_error.replace('{filename}', 'a.pdf').replace('{status}', '500')],
      [files.files.refusal.file.failed.split(' | ')[0].replace('{name}', 'b.pdf')],
      [readFailed.replace('{name}', 'c.pdf')],
    ])
  })
})
