import { describe, expect, it, vi, beforeEach } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'

import FilesGrid from '@/components/files/FilesGrid.vue'
import filesService from '@/services/filesService'
import { ApiError } from '@/services/api/httpClient'
import files from '@/i18n/locales/en/files.json'

vi.mock('@/services/filesService', () => ({
  default: {
    listFiles: vi.fn().mockResolvedValue({
      files: [],
      pagination: { page: 1, limit: 30, total: 0 },
    }),
    getFileGroups: vi.fn().mockResolvedValue([]),
    downloadFile: vi.fn(),
    deleteFile: vi.fn(),
    indexPromptFile: vi.fn(),
  },
}))

const runtime = vi.hoisted(() => ({ features: {} as Record<string, boolean> }))

vi.mock('@/services/api/httpClient', () => {
  class ApiError extends Error {
    constructor(
      public status: number,
      message: string,
      public code?: string,
      public details?: Record<string, unknown>
    ) {
      super(message)
    }
  }
  return { ApiError, getApiBaseUrl: () => 'http://api.test', getConfigSync: () => runtime }
})

const notify = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => notify,
}))

vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ userLevel: 'NEW' }) }))
vi.mock('@/stores/config', () => ({ useConfigStore: () => ({ billing: { enabled: true } }) }))
vi.mock('@/composables/usePartnerPlan', () => ({ canBuyPlan: () => true }))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm: vi.fn() }),
}))

vi.mock('@/composables/useCloudFolderTargets', () => ({
  useCloudFolderTargets: () => ({ targets: { value: [] }, reload: vi.fn() }),
}))

vi.mock('@/stores/chats', () => ({
  useChatsStore: () => ({ setActiveChat: vi.fn() }),
}))

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  useRoute: () => ({ query: {} }),
}))

const i18n = createI18n({
  legacy: false,
  locale: 'en',
  missingWarn: false,
  fallbackWarn: false,
  messages: {
    en: {
      files: {
        refusal: files.files.refusal,
        describeSortFailed: files.files.describeSortFailed,
        page: 'Page',
        previous: 'Previous',
        next: 'Next',
        empty: { generatedBody: 'Nothing generated yet.' },
        generated: {
          title: 'Generated',
          subtitle: 'Artefacts created in your chats and tasks.',
          download: 'Download',
          kinds: {
            all: 'All',
            image: 'Images',
            video: 'Videos',
            audio: 'Audio',
            document: 'Documents',
            calendar: 'Calendar',
          },
        },
      },
    },
  },
})

const mountGrid = () =>
  mount(FilesGrid, {
    global: {
      plugins: [i18n],
      stubs: {
        Icon: { template: '<i />' },
        MessageVideo: { template: '<div />' },
        MessageAudio: { template: '<div />' },
        FileVectorPill: { template: '<div />' },
        FilePushMenu: { template: '<div />' },
        FilePreview: { template: '<div />' },
      },
    },
  })

const listFiles = vi.mocked(filesService.listFiles)

describe('FilesGrid kind filter', () => {
  beforeEach(() => {
    listFiles.mockClear()
  })

  it('loads all generated files without a kind filter by default', async () => {
    mountGrid()
    await flushPromises()

    expect(listFiles).toHaveBeenCalledTimes(1)
    expect(listFiles).toHaveBeenCalledWith(
      expect.objectContaining({ source: 'generated,compute', originKind: undefined, page: 1 })
    )
  })

  it('reloads from page 1 with origin_kind when a kind chip is selected', async () => {
    const wrapper = mountGrid()
    await flushPromises()
    listFiles.mockClear()

    await wrapper.find('[data-testid="btn-kind-document"]').trigger('click')
    await flushPromises()

    expect(listFiles).toHaveBeenCalledTimes(1)
    expect(listFiles).toHaveBeenCalledWith(
      expect.objectContaining({ source: 'generated,compute', originKind: 'document', page: 1 })
    )
  })

  it('does not reload when the active chip is clicked again', async () => {
    const wrapper = mountGrid()
    await flushPromises()
    listFiles.mockClear()

    await wrapper.find('[data-testid="btn-kind-all"]').trigger('click')
    await flushPromises()

    expect(listFiles).not.toHaveBeenCalled()
  })
})

describe('FilesGrid office actions', () => {
  it.each([
    ['offer.docx', true],
    ['notes.txt', false],
  ])('offers the editor for %s without a conversion server: %s', async (filename, isOffered) => {
    runtime.features = { officeEditorEnabled: true, officeConvertEnabled: false }
    listFiles.mockResolvedValueOnce({
      files: [{ id: 5, filename, file_type: '', mime: '', source: 'generated' }],
      pagination: { page: 1, limit: 30, total: 1 },
    } as never)
    const wrapper = mountGrid()
    await flushPromises()
    runtime.features = {}

    expect(wrapper.find('[data-testid="file-office-actions"]').exists()).toBe(isOffered)
  })
})

describe('FilesGrid refusals', () => {
  it.each([
    [429, 'rate_limited', files.files.refusal.limit.plan, 10000],
    [500, undefined, files.files.describeSortFailed, undefined],
  ])('says why a file was not made searchable: %i %s', async (status, code, sentence, ms) => {
    notify.error.mockClear()
    listFiles.mockResolvedValueOnce({
      files: [
        { id: 5, filename: 'cat.png', file_type: 'png', mime: 'image/png', source: 'generated' },
      ],
      pagination: { page: 1, limit: 30, total: 1 },
    } as never)
    vi.mocked(filesService.indexPromptFile).mockRejectedValueOnce(
      new ApiError(status, 'Rate limit exceeded for FILE_ANALYSIS. Used: 10/10', code)
    )
    const wrapper = mountGrid()
    await flushPromises()
    await wrapper.get('[data-testid="btn-generated-index-5"]').trigger('click')
    await wrapper.get('[data-testid="btn-generated-index-auto-5"]').trigger('click')
    await flushPromises()

    expect(notify.error.mock.calls).toEqual([ms ? [sentence, ms] : [sentence]])
  })
})
