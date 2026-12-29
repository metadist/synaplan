import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import { ref } from 'vue'
import files from '@/i18n/locales/en/files.json'
import { ApiError } from '@/services/api/httpClient'

const svc = vi.hoisted(() => ({
  listFiles: vi.fn(),
  getFileGroups: vi.fn(),
  getFacets: vi.fn(),
  uploadFiles: vi.fn(),
  describeVectorizeSortFile: vi.fn(),
}))
const notify = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn(), info: vi.fn() }))

vi.mock('@/services/filesService', () => ({
  default: svc,
  UploadFailedError: class UploadFailedError extends Error {
    constructor(
      public code: string,
      message: string,
      public status?: number
    ) {
      super(message)
    }
  },
}))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => notify }))
vi.mock('@/composables/usePartnerPlan', async (original) => ({
  ...(await original<typeof import('@/composables/usePartnerPlan')>()),
  canBuyPlan: () => true,
}))
vi.mock('@/composables/useNotionFilePush', () => ({
  useNotionFilePush: () => ({
    available: ref(false),
    busyId: ref(null),
    load: vi.fn(),
    pushFile: vi.fn(),
  }),
}))
vi.mock('@/composables/useIamFeature', () => ({ isIamSharingEnabled: () => false }))
vi.mock('@iconify/vue', () => ({ Icon: { template: '<i />' } }))

import { UploadFailedError } from '@/services/filesService'
import FilesView from '@/views/FilesView.vue'

const { limit, file: perFile } = files.files.refusal
const one = (sentence: string) => sentence.split(' | ')[0]
/** The server's own words, which nobody may see. */
const ENGLISH = 'Rate limit exceeded for FILE_ANALYSIS. Used: 10/10'
const LIMIT_TOAST_MS = 10000

const file = {
  id: 41,
  filename: 'photo.jpg',
  path: 'u/photo.jpg',
  file_type: 'jpg',
  file_size: 12,
  mime: 'image/jpeg',
  status: 'uploaded',
  text_preview: '',
  uploaded_at: 1_700_000_000,
  uploaded_date: '2023-11-14',
  message_id: null,
}

async function mountView(): Promise<VueWrapper> {
  document.body.innerHTML = '<div id="app"></div>'
  setActivePinia(createPinia())
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { template: '<div />' } },
      { path: '/files', component: FilesView },
      { path: '/subscription', name: 'subscription', component: { template: '<div />' } },
    ],
  })
  await router.push('/files')
  const wrapper = mount(FilesView, {
    attachTo: document.getElementById('app') as HTMLElement,
    global: {
      plugins: [router],
      stubs: {
        MainLayout: { template: '<div><slot /></div>' },
        FilesTabs: true,
        FilesIntegrationsBanner: true,
        StorageQuotaWidget: {
          template: '<i data-testid="stub-upgrade" @click="$emit(\'upgrade\')" />',
          emits: ['upgrade'],
          methods: { refresh: () => undefined },
        },
        FileContentModal: true,
        FileShareDialog: true,
        ShareDialog: true,
        FolderMoveMenu: true,
        AiCreatedShortcut: true,
        AiCreatedSearchHint: true,
      },
    },
  })
  await flushPromises()
  return wrapper
}

const picked = (...names: string[]) => names.map((name) => new File(['x'], name))

async function pressUpload(wrapper: VueWrapper, names: string[]): Promise<void> {
  const input = wrapper.get<HTMLInputElement>('[data-testid="input-files"]')
  Object.defineProperty(input.element, 'files', { value: picked(...names), configurable: true })
  await input.trigger('change')
  await wrapper.get('[data-testid="btn-upload"]').trigger('click')
  await flushPromises()
}

async function dropOnFolder(wrapper: VueWrapper, names: string[]): Promise<void> {
  await wrapper
    .get('[data-testid="folder-card-Contracts"]')
    .trigger('drop', { dataTransfer: { files: picked(...names) } })
  await flushPromises()
}

describe('FilesView refusals', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    localStorage.clear()
    svc.listFiles.mockResolvedValue({
      success: true,
      files: [file],
      pagination: { page: 1, limit: 25, total: 1, pages: 1 },
    })
    svc.getFileGroups.mockResolvedValue([{ name: 'Contracts', count: 1 }])
    svc.getFacets.mockResolvedValue({ source: {}, vector_state: {}, incoming: 0, total: 1 })
  })

  it('leads from the upgrade button of the storage widget to the plans', async () => {
    const wrapper = await mountView()
    await wrapper.get('[data-testid="stub-upgrade"]').trigger('click')
    await flushPromises()

    expect(wrapper.vm.$router.currentRoute.value.name).toBe('subscription')
    expect(notify.info).not.toHaveBeenCalled()
  })

  const names = ['a.pdf', 'b.pdf']
  const sentence = perFile.limit.ask.replace('{name}', 'a.pdf, b.pdf')

  const answer = (
    stored: string[],
    errors: { filename: string; code?: string; error?: string }[]
  ) => ({
    success: errors.length === 0,
    files: stored.map((filename, id) => ({ id, filename })),
    errors,
    total_time_ms: 1,
    process_level: 'vectorize',
  })
  const sentFiles = (call: number) =>
    (svc.uploadFiles.mock.calls[call][0].files as File[]).map(({ name }) => name)

  it.each([
    ['the button', pressUpload],
    ['a folder', dropOnFolder],
  ])('says a used-up limit once for all files: %s', async (_case, upload) => {
    svc.uploadFiles.mockResolvedValueOnce(
      answer(
        [],
        names.map((filename) => ({ filename, error: ENGLISH, code: 'rate_limited' }))
      )
    )
    await upload(await mountView(), names)

    expect(notify.error.mock.calls).toEqual([[sentence, LIMIT_TOAST_MS]])
    expect(notify.success).not.toHaveBeenCalled()
  })

  it('says what arrived and what was refused, and stores no file a second time', async () => {
    svc.uploadFiles.mockResolvedValueOnce(
      answer(['a.pdf'], [{ filename: 'tool.exe', code: 'type_refused' }])
    )
    const wrapper = await mountView()
    const listed = svc.listFiles.mock.calls.length
    await pressUpload(wrapper, ['a.pdf', 'tool.exe'])

    expect(notify.success.mock.calls).toEqual([
      [one(files.files.uploadedCount).replace('{count}', '1')],
    ])
    expect(notify.error.mock.calls).toEqual([[perFile.type_refused.replace('{name}', 'tool.exe')]])
    expect(svc.listFiles.mock.calls.length).toBeGreaterThan(listed)

    svc.uploadFiles.mockResolvedValueOnce(
      answer([], [{ filename: 'tool.exe', code: 'type_refused' }])
    )
    await wrapper.get('[data-testid="btn-upload"]').trigger('click')
    await flushPromises()

    expect(sentFiles(0)).toEqual(['a.pdf', 'tool.exe'])
    expect(sentFiles(1)).toEqual(['tool.exe'])
  })

  it('says what arrived in a folder although another file was refused', async () => {
    svc.uploadFiles.mockResolvedValueOnce(
      answer(['a.pdf'], [{ filename: 'empty.txt', code: 'empty' }])
    )
    const wrapper = await mountView()
    const listed = svc.listFiles.mock.calls.length
    await dropOnFolder(wrapper, ['a.pdf', 'empty.txt'])

    expect(notify.success.mock.calls).toEqual([
      [one(files.files.droppedToFolder).replace('{count}', '1').replace('{folder}', 'Contracts')],
    ])
    expect(notify.error.mock.calls).toEqual([[one(perFile.empty).replace('{name}', 'empty.txt')]])
    expect(svc.listFiles.mock.calls.length).toBeGreaterThan(listed)
  })

  it.each([
    ['the button', pressUpload],
    ['a folder', dropOnFolder],
  ])(
    'says a broken transfer in its own words and shows what arrived: %s',
    async (_case, upload) => {
      svc.uploadFiles.mockRejectedValueOnce(new UploadFailedError('network', ENGLISH, 0))
      const wrapper = await mountView()
      const listed = svc.listFiles.mock.calls.length
      await upload(wrapper, names)

      expect(notify.error.mock.calls).toEqual([
        [files.fileSelection.uploadFailed.network.replace('{filename}', 'a.pdf, b.pdf')],
      ])
      expect(svc.listFiles.mock.calls.length).toBeGreaterThan(listed)
    }
  )

  it('says why a file was not made searchable, without the words of the server', async () => {
    const wrapper = await mountView()
    svc.describeVectorizeSortFile.mockRejectedValueOnce(new ApiError(429, ENGLISH, 'rate_limited'))
    await wrapper.get('[data-testid="btn-describe"]').trigger('click')
    await flushPromises()
    expect(notify.error.mock.calls).toEqual([[limit.ask, LIMIT_TOAST_MS]])

    notify.error.mockClear()
    svc.describeVectorizeSortFile.mockRejectedValueOnce(new ApiError(500, ENGLISH))
    await wrapper.get('[data-testid="btn-describe"]').trigger('click')
    await flushPromises()
    expect(notify.error.mock.calls).toEqual([[files.files.describeSortFailed]])
  })
})
