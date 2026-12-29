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
const start = vi.hoisted(() => vi.fn())
const runtime = vi.hoisted(() => ({ app: false }))

vi.mock('@/services/api/projectExportApi', () => ({
  projectExportApi: {
    plan,
    url: (id: string, group: string | null) => `/export/${id}/${group ?? 'all'}`,
  },
}))
vi.mock('@/services/projectExportDownload', async (original) => ({
  ...(await original<typeof import('@/services/projectExportDownload')>()),
  downloadProjectExport: download,
  startProjectExportDownload: start,
}))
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
  busy: false,
  groups: [],
}
const BUSY = "Other people's exports are running right now. Try again in a few minutes."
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
    document.body.innerHTML = '<div id="app"></div>'
  })

  it('has no button while the export is off', () => {
    useProjectExportStore().on = false
    const header = mount(ProjectHeader, { props: { project }, global: global() })

    expect(header.find('[data-testid="btn-project-export"]').exists()).toBe(false)
  })

  it('starts the download and says so', async () => {
    await clickExport()

    expect(start).toHaveBeenCalledExactlyOnceWith('/export/p1/all', expect.any(Function))
    expect(download).not.toHaveBeenCalled()
    expect(messages()).toEqual(['The export is being prepared. The download starts by itself.'])
    expect(useProjectExportStore().busy).toBe(false)
  })

  describe('when the server says no after the download was started', () => {
    const large = {
      ...small,
      tooLarge: true,
      groups: [{ group: 'Offers', files: 2, bytes: 2048, tooLarge: false }],
    }
    /** The answer the browser got instead of the ZIP. */
    async function refuse(code: string | null): Promise<void> {
      await clickExport()
      start.mock.calls[0][1](code)
      await flushPromises()
    }

    it('says that another export runs, instead of "is being prepared"', async () => {
      await refuse('export_running')

      expect(messages()).toEqual(['An export is still running. Wait until it is done.'])
      expect(plan).toHaveBeenCalledOnce()
    })

    it.each([
      ['export_busy', BUSY],
      ['server_busy', 'The server is busy right now. Try again in a few minutes.'],
    ])('says that the server is full (%s), not that it failed', async (code, message) => {
      await refuse(code)

      expect(messages()).toEqual([message])
      expect(plan).toHaveBeenCalledOnce()
    })

    it('offers the groups of a project that grew over the limit meanwhile', async () => {
      plan.mockResolvedValueOnce(small).mockResolvedValueOnce(large)
      await refuse('export_too_large')

      expect(messages()).toEqual([])
      expect(useProjectExportStore().choosing).toEqual({ project, groups: large.groups })
    })

    it('says that it failed for any other answer', async () => {
      await refuse('feature_not_configured')

      expect(messages()).toEqual(['The project could not be exported. Please try again.'])
    })

    it.each([
      [
        'another export runs',
        { ...small, running: true },
        'An export is still running. Wait until it is done.',
      ],
      ['other exports fill the server', { ...small, busy: true }, BUSY],
      ['nothing explains it', small, 'The project could not be exported. Please try again.'],
    ])('asks the plan for the reason it cannot read: %s', async (_what, second, message) => {
      plan.mockResolvedValueOnce(small).mockResolvedValueOnce(second)
      await refuse(null)

      expect(messages()).toEqual([message])
    })

    it('says that it failed when the plan does not answer either', async () => {
      plan.mockResolvedValueOnce(small).mockRejectedValueOnce(new Error('offline'))
      await refuse(null)

      expect(messages()).toEqual(['The project could not be exported. Please try again.'])
    })
  })

  it('gives the button back when the plan never comes', async () => {
    vi.useFakeTimers()
    try {
      plan.mockImplementation(
        (_id: string, signal: AbortSignal) =>
          new Promise((_resolve, reject) => {
            signal.addEventListener('abort', () => reject(new DOMException('gone', 'AbortError')))
          })
      )
      const header = mount(ProjectHeader, { props: { project }, global: global() })
      await header.get('[data-testid="btn-project-export"]').trigger('click')
      expect(useProjectExportStore().busy).toBe(true)

      await vi.advanceTimersByTimeAsync(30000)

      expect(useProjectExportStore().busy).toBe(false)
      expect(messages()).toEqual(['The project could not be exported. Please try again.'])
    } finally {
      vi.useRealTimers()
    }
  })

  it('says that the chats are left out', async () => {
    plan.mockResolvedValue({ ...small, chatsLeftOut: true })
    await clickExport()

    expect(messages()[0]).toContain('The chats are not in it')
    expect(start).toHaveBeenCalledOnce()
  })

  it('waits for the export that still runs', async () => {
    plan.mockResolvedValue({ ...small, running: true })
    await clickExport()

    expect(messages()).toEqual(['An export is still running. Wait until it is done.'])
    expect(start).not.toHaveBeenCalled()
  })

  it("starts nothing while other exports fill the server, and does not call it the person's own", async () => {
    plan.mockResolvedValue({ ...small, busy: true })
    await clickExport()

    expect(messages()).toEqual([BUSY])
    expect(start).not.toHaveBeenCalled()
    expect(useProjectExportStore().busy).toBe(false)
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

    expect(start).not.toHaveBeenCalled()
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
    expect(start).toHaveBeenLastCalledWith('/export/p1/', expect.any(Function))
    buttons[1].click()
    await flushPromises()
    expect(start).toHaveBeenLastCalledWith('/export/p1/Offers', expect.any(Function))

    // While one starts, the button keeps the focus and a second click starts nothing.
    let planned: (value: typeof small) => void = () => {}
    plan.mockReturnValueOnce(new Promise((resolve) => (planned = resolve)))
    buttons[0].focus()
    buttons[0].click()
    buttons[0].click()
    await flushPromises()
    expect(useProjectExportStore().busy).toBe(true)
    expect(document.activeElement).toBe(buttons[0])
    planned(small)
    await flushPromises()
    expect(start).toHaveBeenCalledTimes(3)
    expect(messages()).not.toContain('An export is still running. Wait until it is done.')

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
    expect(plan).toHaveBeenCalledTimes(2)
  })

  it('says in the app that other exports fill the server, where they took the last place meanwhile', async () => {
    runtime.app = true
    download.mockRejectedValue(new Error('503'))
    plan.mockResolvedValueOnce(small).mockResolvedValueOnce({ ...small, busy: true })
    await clickExport()

    expect(messages()).toEqual([BUSY])
    expect(useProjectExportStore().busy).toBe(false)
  })
})
