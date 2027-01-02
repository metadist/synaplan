import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter, RouterView, type Router } from 'vue-router'
import { createI18n } from 'vue-i18n'
import files from '@/i18n/locales/en/files.json'

const ORIGIN = 'https://office.example.test'

const { openEditSession, downloadFile, exportFile, confirm, showError } = vi.hoisted(() => ({
  openEditSession: vi.fn(),
  downloadFile: vi.fn(),
  exportFile: vi.fn(),
  confirm: vi.fn(),
  showError: vi.fn(),
}))

vi.mock('@/services/filesService', () => ({ openEditSession, downloadFile, exportFile }))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm }) }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => ({ error: showError }) }))
vi.mock('@/composables/useOfficeConvertFeature', () => ({ isOfficeConvertEnabled: () => true }))
vi.mock('@/services/api/httpClient', () => ({
  ApiError: class extends Error {
    constructor(
      public readonly status: number,
      message: string
    ) {
      super(message)
    }
  },
}))

import DocumentEditView from '@/views/DocumentEditView.vue'
import { ApiError } from '@/services/api/httpClient'

// Gives the empty frame a window of its own, as in a browser.
;(
  window as unknown as { happyDOM: { settings: Record<string, unknown> } }
).happyDOM.settings.enableIframePageLoading = true

describe('DocumentEditView', () => {
  const submitted = vi.fn()
  let router: Router
  let page: VueWrapper

  beforeEach(() => {
    vi.useFakeTimers()
    vi.resetAllMocks()
    vi.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(submitted)
    openEditSession.mockResolvedValue({
      editorUrl: `${ORIGIN}/browser/abc/cool.html?WOPISrc=https%3A%2F%2Fapi.test%2Ffiles%2F7`,
      accessToken: 'for-file-7',
      accessTokenTtl: Date.now() + 3_600_000,
      wopiSrc: 'https://api.test/files/7',
      fileName: 'offer.docx',
      canWrite: true,
    })
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.useRealTimers()
  })

  const openPage = async (): Promise<void> => {
    router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/files', name: 'files', component: { template: '<p>the list</p>' } },
        { path: '/files/:id/edit', name: 'file-edit', component: DocumentEditView },
      ],
    })
    await router.push('/files')
    await router.push('/files/7/edit')
    page = mount(RouterView, {
      attachTo: document.body,
      global: {
        plugins: [
          router,
          createI18n({
            legacy: false,
            locale: 'en',
            missingWarn: false,
            fallbackWarn: false,
            messages: { en: files },
          }),
        ],
        stubs: { Icon: true },
      },
    })
    await flushPromises()
    const frame = page.find<HTMLIFrameElement>('[data-testid="frame-editor"]')
    if (frame.exists()) {
      vi.spyOn(frame.element.contentWindow!, 'postMessage').mockImplementation(() => undefined)
    }
  }

  const says = async (id: string, values: Record<string, unknown> = {}): Promise<void> => {
    const frame = page.get('[data-testid="frame-editor"]').element as HTMLIFrameElement
    window.dispatchEvent(
      new MessageEvent('message', {
        data: JSON.stringify({ MessageId: id, Values: values }),
        origin: ORIGIN,
        source: frame.contentWindow,
      })
    )
    await flushPromises()
  }

  const openChanged = async (): Promise<void> => {
    await openPage()
    await says('App_LoadingStatus', { Status: 'Document_Loaded' })
    await says('Doc_ModifiedStatus', { Modified: true })
  }

  const savesIt = async (): Promise<void> => {
    await says('Action_Save_Resp', { success: true })
    await says('Doc_ModifiedStatus', { Modified: false })
    await says('Doc_LastModifiedTime')
  }

  const click = async (testid: string): Promise<void> => {
    await page.get(`[data-testid="${testid}"]`).trigger('click')
    await flushPromises()
  }

  const problem = (): string =>
    page.get('[data-testid="section-editor-problem"] [role=alert]').text()

  it('sends the access as a form into the frame, and never in the address', async () => {
    await openPage()

    expect(openEditSession).toHaveBeenCalledWith(7)
    expect(submitted).toHaveBeenCalledOnce()
    const form = page.get('form')
    const frame = page.get('[data-testid="frame-editor"]')
    expect(form.attributes('target')).toBe(frame.attributes('name'))
    expect(form.attributes('action')).toContain('lang=en')
    expect(form.attributes('action')).not.toContain('for-file-7')
    expect((form.get('[name=access_token]').element as HTMLInputElement).value).toBe('for-file-7')
    expect(page.text()).toContain('offer.docx')
  })

  it('covers the frame until the editor answers, and then leaves it all the time it needs', async () => {
    await openPage()
    expect(page.find('[data-testid="section-editor-loading"]').exists()).toBe(true)

    // It may ask for the password of the document now.
    await says('App_LoadingStatus', { Status: 'Frame_Ready' })
    expect(page.find('[data-testid="section-editor-loading"]').exists()).toBe(false)
    vi.advanceTimersByTime(600_000)
    await flushPromises()
    expect(page.find('[data-testid="section-editor-problem"]').exists()).toBe(false)
  })

  it.each([
    [403, files.files.editor.notYours, false],
    [404, files.files.editor.notFound, false],
    [409, files.files.editor.followsCloud, false],
    [422, files.files.editor.unsupported, false],
    [503, files.files.editor.unreachable, true],
    [500, files.files.editor.failed, true],
  ])('explains an answer with %i', async (status, text, canRetry) => {
    openEditSession.mockRejectedValue(new ApiError(status, 'no'))
    await openPage()

    expect(problem()).toBe(text)
    expect(page.find('[data-testid="btn-editor-retry"]').exists()).toBe(canRetry)
  })

  it('gives up on an editor the browser cannot reach, and tries again on request', async () => {
    await openPage()
    vi.advanceTimersByTime(60_000)
    await flushPromises()
    expect(problem()).toBe(files.files.editor.unreachable)

    await click('btn-editor-retry')
    await says('App_LoadingStatus', { Status: 'Document_Loaded' })
    vi.advanceTimersByTime(60_000)
    await flushPromises()

    expect(openEditSession).toHaveBeenCalledTimes(2)
    expect(page.find('[data-testid="section-editor-problem"]').exists()).toBe(false)
  })

  it('saves before it goes back', async () => {
    await openChanged()
    await click('btn-editor-close')
    expect(router.currentRoute.value.name).toBe('file-edit')

    await savesIt()
    expect(router.currentRoute.value.name).toBe('files')
    expect(confirm).not.toHaveBeenCalled()
  })

  it.each([
    [false, 'file-edit'],
    [true, 'files'],
  ])('asks when the changes could not be saved (%s)', async (answer, where) => {
    confirm.mockResolvedValue(answer)
    await openChanged()
    await click('btn-editor-close')
    await says('Action_Save_Resp', { success: false })

    expect(confirm).toHaveBeenCalledOnce()
    expect(router.currentRoute.value.name).toBe(where)
  })

  it('saves before it goes back when the editor is closed with its own button', async () => {
    await openChanged()
    await says('UI_Close', { EverModified: true })
    await click('btn-editor-close')
    expect(router.currentRoute.value.name).toBe('file-edit')

    await savesIt()
    expect(router.currentRoute.value.name).toBe('files')
  })

  it('asks before it drops what the editor did not save when it ended the session', async () => {
    confirm.mockResolvedValue(false)
    await openChanged()
    await says('Session_Closed', { Reason: 'idle' })
    await click('btn-editor-back')

    expect(confirm).toHaveBeenCalledOnce()
    expect(router.currentRoute.value.name).toBe('file-edit')
  })

  it('asks as well before it opens the document again without the changes', async () => {
    confirm.mockResolvedValue(false)
    await openChanged()
    await says('Session_Closed', { Reason: 'idle' })
    await click('btn-editor-retry')
    expect(confirm).toHaveBeenCalledOnce()
    expect(openEditSession).toHaveBeenCalledOnce()

    confirm.mockResolvedValue(true)
    await click('btn-editor-retry')
    expect(openEditSession).toHaveBeenCalledTimes(2)
    await says('App_LoadingStatus', { Status: 'Document_Loaded' })
    await click('btn-editor-close')
    expect(confirm).toHaveBeenCalledTimes(2)
    expect(router.currentRoute.value.name).toBe('files')
  })

  it('opens nothing when the person went back before the answer came', async () => {
    let answer: (session: unknown) => void = () => undefined
    openEditSession.mockReturnValue(new Promise((resolve) => (answer = resolve)))
    await openPage()
    router.back()
    await flushPromises()
    answer({
      editorUrl: `${ORIGIN}/cool.html`,
      accessToken: 'late',
      accessTokenTtl: 0,
      fileName: '',
    })
    await flushPromises()
    vi.advanceTimersByTime(3_600_000)

    expect(router.currentRoute.value.name).toBe('files')
    expect(submitted).not.toHaveBeenCalled()
    expect(openEditSession).toHaveBeenCalledOnce()
  })

  it('saves as well when the browser goes back', async () => {
    await openChanged()
    router.back()
    await flushPromises()
    expect(router.currentRoute.value.name).toBe('file-edit')

    await savesIt()
    expect(router.currentRoute.value.name).toBe('files')
  })

  it('opens the other file when the address changes to it, after the changes of this one are saved', async () => {
    await openChanged()
    void router.push('/files/8/edit')
    await flushPromises()
    expect(router.currentRoute.value.params.id).toBe('7')
    expect(openEditSession).toHaveBeenCalledOnce()

    openEditSession.mockResolvedValue({
      editorUrl: `${ORIGIN}/browser/abc/cool.html?WOPISrc=https%3A%2F%2Fapi.test%2Ffiles%2F8`,
      accessToken: 'for-file-8',
      accessTokenTtl: Date.now() + 3_600_000,
      fileName: 'prices.xlsx',
    })
    await savesIt()

    expect(router.currentRoute.value.params.id).toBe('8')
    expect(openEditSession).toHaveBeenLastCalledWith(8)
    expect(submitted).toHaveBeenCalledTimes(2)
    expect((page.get('[name=access_token]').element as HTMLInputElement).value).toBe('for-file-8')
    await click('btn-editor-download')
    expect(downloadFile).toHaveBeenCalledWith(8, 'prices.xlsx')
  })

  it('stays with the file when its changes could not be saved and the person wants to keep them', async () => {
    confirm.mockResolvedValue(false)
    await openChanged()
    void router.push('/files/8/edit')
    await flushPromises()
    await says('Action_Save_Resp', { success: false })

    expect(confirm).toHaveBeenCalledOnce()
    expect(router.currentRoute.value.params.id).toBe('7')
    expect(openEditSession).toHaveBeenCalledOnce()
  })

  it('has the browser ask before the tab closes on changes that are not saved', async () => {
    const closesTab = (): boolean => {
      const event = new Event('beforeunload', { cancelable: true })
      window.dispatchEvent(event)
      return !event.defaultPrevented
    }
    await openChanged()
    expect(closesTab()).toBe(false)

    await says('Doc_ModifiedStatus', { Modified: false })
    expect(closesTab()).toBe(false)
    await savesIt()
    expect(closesTab()).toBe(true)

    await says('Doc_ModifiedStatus', { Modified: true })
    confirm.mockResolvedValue(true)
    await click('btn-editor-close')
    await says('Action_Save_Resp', { success: false })
    expect(router.currentRoute.value.name).toBe('files')
    expect(closesTab()).toBe(true)
  })

  it('downloads what is on the screen, not what was saved last', async () => {
    await openChanged()
    await click('btn-editor-download')
    expect(downloadFile).not.toHaveBeenCalled()

    await savesIt()
    expect(downloadFile).toHaveBeenCalledWith(7, 'offer.docx')

    await click('btn-editor-pdf')
    expect(exportFile).toHaveBeenCalledWith(7, 'pdf', 'offer.pdf')
  })

  it('downloads nothing when the changes could not be saved', async () => {
    await openChanged()
    await click('btn-editor-download')
    await says('Action_Save_Resp', { success: false })

    expect(downloadFile).not.toHaveBeenCalled()
    expect(showError).toHaveBeenCalledWith(files.files.editor.saveFailed)
  })

  it('says so when the editor ended the session', async () => {
    await openChanged()
    await says('Session_Closed', { Reason: 'idle' })
    expect(problem()).toBe(files.files.editor.ended)
  })
})
