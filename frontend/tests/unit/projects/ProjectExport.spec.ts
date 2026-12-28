import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import ProjectExportDialog from '@/components/projects/ProjectExportDialog.vue'
import ProjectHeader from '@/components/projects/ProjectHeader.vue'
import { useNotification } from '@/composables/useNotification'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'
import type { ProjectItem } from '@/services/api/projectsApi'
import { useProjectExportStore } from '@/stores/projectExport'

const plan = vi.hoisted(() => vi.fn())
const download = vi.hoisted(() => vi.fn())
const runtime = vi.hoisted(() => ({ app: false }))

vi.mock('@/services/api/projectExportApi', () => ({
  projectExportApi: {
    plan,
    url: (id: string, group: string | null) => `/export/${id}/${group ?? 'all'}`,
  },
}))
vi.mock('@/services/projectExportDownload', () => ({ downloadProjectExport: download }))
vi.mock('@/services/api/nativeRuntime', async (original) => ({
  ...(await original<typeof import('@/services/api/nativeRuntime')>()),
  isNativeApp: () => runtime.app,
}))
vi.mock('vue-router', async (original) => ({
  ...(await original<typeof import('vue-router')>()),
  useRouter: () => ({ currentRoute: { value: { params: {} } }, push: vi.fn() }),
}))

const project = { id: 'p1', name: 'House' } as ProjectItem
const small = {
  success: true,
  files: 1,
  bytes: 10,
  tooLarge: false,
  chatsLeftOut: false,
  running: false,
  groups: [],
}
const messages = () => useNotification().notifications.value.map((n) => n.message)
const global = () => ({
  plugins: [
    createI18n({
      legacy: false,
      locale: 'en',
      messages: asI18nSchema({ en: loadAllMessages('en') }),
    }),
  ],
})

async function clickExport(): Promise<void> {
  const header = mount(ProjectHeader, { props: { project }, global: global() })
  await header.get('[data-testid="btn-project-export"]').trigger('click')
  await flushPromises()
}

describe('exporting a project', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.resetAllMocks()
    runtime.app = false
    useNotification().notifications.value = []
    useProjectExportStore().on = true
    plan.mockResolvedValue(small)
    download.mockResolvedValue({ place: 'browser' })
    document.body.innerHTML = '<div id="app"></div>'
  })

  it('has no button while the export is off', () => {
    useProjectExportStore().on = false
    const header = mount(ProjectHeader, { props: { project }, global: global() })

    expect(header.find('[data-testid="btn-project-export"]').exists()).toBe(false)
  })

  it('starts the download and says so', async () => {
    await clickExport()

    expect(download).toHaveBeenCalledWith('/export/p1/all', 'House')
    expect(messages()).toEqual(['The export is being prepared. The download starts by itself.'])
    expect(useProjectExportStore().busy).toBe(false)
  })

  it('says that the chats are left out', async () => {
    plan.mockResolvedValue({ ...small, chatsLeftOut: true })
    await clickExport()

    expect(messages()[0]).toContain('The chats are not in it')
    expect(download).toHaveBeenCalledOnce()
  })

  it('waits for the export that still runs', async () => {
    plan.mockResolvedValue({ ...small, running: true })
    await clickExport()

    expect(messages()).toEqual(['An export is still running. Wait until it is done.'])
    expect(download).not.toHaveBeenCalled()
  })

  it('says when it failed', async () => {
    plan.mockRejectedValue(new Error('500'))
    await clickExport()

    expect(messages()).toEqual(['The project could not be exported. Please try again.'])
    expect(useProjectExportStore().busy).toBe(false)
  })

  it('offers the groups of a project that is too large, one by one', async () => {
    plan.mockResolvedValue({
      ...small,
      tooLarge: true,
      groups: [
        { group: '', files: 1, bytes: 1024, tooLarge: false },
        { group: 'Offers', files: 2, bytes: 2 * 1024 * 1024, tooLarge: false },
        { group: 'Films', files: 9, bytes: 9 * 1024 ** 3, tooLarge: true },
      ],
    })
    mount(ProjectExportDialog, { global: global(), attachTo: document.body })
    await clickExport()

    expect(download).not.toHaveBeenCalled()
    const rows = [...document.querySelectorAll('[data-testid="row-project-export-group"]')]
    expect(rows.map((row) => row.textContent?.replace(/\s+/g, ' ').trim())).toEqual([
      'Other1.0 KB Export',
      'Offers2.0 MB Export',
      'Films9.0 GB · too large to exportExport',
    ])
    const buttons = [
      ...document.querySelectorAll<HTMLButtonElement>('[data-testid="btn-project-export-group"]'),
    ]
    expect(buttons.map((button) => button.disabled)).toEqual([false, false, true])

    buttons[0].click()
    await flushPromises()
    expect(download).toHaveBeenLastCalledWith('/export/p1/', 'House')
    buttons[1].click()
    await flushPromises()
    expect(download).toHaveBeenLastCalledWith('/export/p1/Offers', 'House - Offers')

    document.querySelector<HTMLElement>('[data-testid="btn-project-export-close"]')?.click()
    await flushPromises()
    expect(document.querySelector('[data-testid="modal-project-export"]')).toBeNull()
  })

  it('shows in the app how far it is and where the file lies', async () => {
    runtime.app = true
    let during: string[] = []
    download.mockImplementation((_url, _name, onProgress: (percent: number | null) => void) => {
      onProgress(42)
      onProgress(null)
      during = messages()
      return Promise.resolve({ place: 'documents', name: 'House.zip' })
    })
    await clickExport()

    expect(during).toEqual(['The export is being downloaded. Keep the app open. 42%'])
    expect(messages()).toEqual(['Saved in the documents folder: House.zip'])
  })

  it('takes the line away when the download in the app fails', async () => {
    runtime.app = true
    download.mockRejectedValue(new Error('connection lost'))
    await clickExport()

    expect(messages()).toEqual(['The project could not be exported. Please try again.'])
  })
})
