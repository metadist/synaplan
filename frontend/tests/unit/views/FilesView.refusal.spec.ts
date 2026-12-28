import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import { ref } from 'vue'
import files from '@/i18n/locales/en/files.json'
import { ApiError } from '@/services/api/httpClient'
import type { RefusedFile } from '@/composables/useFileRefusal'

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
  UploadBlockedError: class UploadBlockedError extends Error {
    constructor(public refused: RefusedFile[]) {
      super('Upload not allowed')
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

import { UploadBlockedError } from '@/services/filesService'
import FilesView from '@/views/FilesView.vue'

const { limit, file: perFile } = files.files.refusal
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
        StorageQuotaWidget: { template: '<div />', methods: { refresh: () => undefined } },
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

  const names = ['a.pdf', 'b.pdf']
  const sentence = perFile.limit.ask.replace('{name}', 'a.pdf, b.pdf')

  it.each([
    ['the button', pressUpload],
    ['a folder', dropOnFolder],
  ])('says a limit the check found once for all files: %s', async (_case, upload) => {
    svc.uploadFiles.mockRejectedValueOnce(
      new UploadBlockedError(names.map((filename) => ({ filename, code: 'rate_limited' })))
    )
    await upload(await mountView(), names)

    expect(notify.error.mock.calls).toEqual([[sentence, LIMIT_TOAST_MS]])
  })

  it.each([
    ['the button', pressUpload],
    ['a folder', dropOnFolder],
  ])('says a limit used up during the upload the same way: %s', async (_case, upload) => {
    svc.uploadFiles.mockResolvedValueOnce({
      success: false,
      files: [],
      errors: names.map((filename) => ({ filename, error: ENGLISH, code: 'rate_limited' })),
      total_time_ms: 1,
      process_level: 'vectorize',
    })
    await upload(await mountView(), names)

    expect(notify.error.mock.calls).toEqual([[sentence, LIMIT_TOAST_MS]])
  })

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
