import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import { ref } from 'vue'

const svc = vi.hoisted(() => ({
  listFiles: vi.fn(),
  getFileGroups: vi.fn(),
  getFacets: vi.fn(),
  deleteFile: vi.fn(),
  deleteMultipleFiles: vi.fn(),
}))
const notify = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn(), info: vi.fn() }))

vi.mock('@/services/filesService', () => ({
  default: svc,
  UploadBlockedError: class UploadBlockedError extends Error {},
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => notify,
}))

vi.mock('@/composables/useNotionFilePush', () => ({
  useNotionFilePush: () => ({
    available: ref(false),
    busyId: ref(null),
    load: vi.fn(),
    pushFile: vi.fn(),
  }),
}))

vi.mock('@/composables/useIamFeature', () => ({
  isIamSharingEnabled: () => false,
}))

vi.mock('@iconify/vue', () => ({
  Icon: { template: '<i />' },
}))

import FilesView from '@/views/FilesView.vue'

const file = {
  id: 41,
  filename: 'notes.txt',
  path: 'u/notes.txt',
  file_type: 'txt',
  file_size: 12,
  mime: 'text/plain',
  status: 'vectorized',
  text_preview: '',
  uploaded_at: 1_700_000_000,
  uploaded_date: '2023-11-14',
  message_id: null,
}

/** A request that stays in flight until the test settles it. */
function pending<T>(): { promise: Promise<T>; resolve: (value: T) => void } {
  let resolve!: (value: T) => void
  const promise = new Promise<T>((r) => {
    resolve = r
  })
  return { promise, resolve }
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

function byTestId(testid: string): HTMLElement {
  const el = document.querySelector<HTMLElement>(`[data-testid="${testid}"]`)
  if (!el) {
    throw new Error(`missing ${testid}`)
  }
  return el
}

describe('FilesView delete guard', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    svc.listFiles.mockResolvedValue({
      success: true,
      files: [file],
      pagination: { page: 1, limit: 25, total: 1, pages: 1 },
    })
    svc.getFileGroups.mockResolvedValue([])
    svc.getFacets.mockResolvedValue({ source: {}, vector_state: {}, incoming: 0, total: 1 })
  })

  it('sends one delete when Delete is clicked twice while the first runs', async () => {
    await mountView()
    const request = pending<{ success: boolean; message: string }>()
    svc.deleteFile.mockReturnValueOnce(request.promise)

    byTestId('btn-delete').click()
    await flushPromises()
    const accept = byTestId('btn-confirm-accept')
    accept.click()
    accept.click()
    // A cancel while the delete runs cannot take it back; the dialog stays.
    byTestId('btn-confirm-cancel').click()
    await flushPromises()

    expect(svc.deleteFile).toHaveBeenCalledTimes(1)
    expect(svc.deleteFile).toHaveBeenCalledWith(41)
    expect(document.querySelector('[data-testid="btn-confirm-accept"]')).not.toBeNull()

    request.resolve({ success: true, message: 'ok' })
    await flushPromises()

    expect(notify.success).toHaveBeenCalledTimes(1)
    expect(notify.error).not.toHaveBeenCalled()
  })

  it('sends one bulk delete when its Delete is clicked twice while the first runs', async () => {
    const wrapper = await mountView()
    const request = pending<{ fileId: number; success: boolean }[]>()
    svc.deleteMultipleFiles.mockReturnValueOnce(request.promise)

    await wrapper.find('[data-testid="item-file"] input[type="checkbox"]').setValue(true)
    byTestId('btn-delete-selected').click()
    await flushPromises()
    const accept = byTestId('btn-delete-selected-confirm')
    accept.click()
    accept.click()
    byTestId('btn-delete-selected-cancel').click()
    await flushPromises()

    expect(svc.deleteMultipleFiles).toHaveBeenCalledTimes(1)
    expect(svc.deleteMultipleFiles).toHaveBeenCalledWith([41])
    expect(document.querySelector('[data-testid="btn-delete-selected-confirm"]')).not.toBeNull()

    request.resolve([{ fileId: 41, success: true }])
    await flushPromises()

    expect(notify.success).toHaveBeenCalledTimes(1)
    expect(notify.error).not.toHaveBeenCalled()
  })
})
