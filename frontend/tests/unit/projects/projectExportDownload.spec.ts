import { beforeEach, describe, expect, it, vi } from 'vitest'
import { downloadProjectExport, startProjectExportDownload } from '@/services/projectExportDownload'

const runtime = vi.hoisted(() => ({ app: false, platform: 'web' }))
const fresh = vi.hoisted(() => vi.fn())
const fs = vi.hoisted(() => ({
  rmdir: vi.fn(),
  stat: vi.fn(),
  deleteFile: vi.fn(),
  downloadFile: vi.fn(),
  getUri: vi.fn(),
  addListener: vi.fn(),
  writeFile: vi.fn(),
}))
const share = vi.hoisted(() => vi.fn())
const awake = vi.hoisted(() => ({ keepAwake: vi.fn(), allowSleep: vi.fn() }))

vi.mock('@/services/api/nativeRuntime', () => ({
  isNativeApp: () => runtime.app,
  getNativePlatform: () => runtime.platform,
}))
vi.mock('@/services/api/nativeAuth', () => ({ getNativeAccessToken: () => 'fake-token' }))
vi.mock('@/services/api/mediaAuth', () => ({ ensureFreshSessionToken: fresh }))
vi.mock('@capacitor/filesystem', () => ({
  Filesystem: fs,
  Directory: { Documents: 'DOCUMENTS', Cache: 'CACHE' },
}))
vi.mock('@capacitor/share', () => ({ Share: { share } }))
vi.mock('@capacitor-community/keep-awake', () => ({ KeepAwake: awake }))

const URL = 'https://api.example.com/api/v1/projects/p1/export?timezone=UTC'
let report: (event: { url: string; bytes: number; contentLength: number }) => void
const removed = vi.fn()

function on(platform: 'ios' | 'android'): void {
  runtime.app = true
  runtime.platform = platform
}

describe('downloading the export of a project', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    runtime.app = false
    runtime.platform = 'web'
    fs.rmdir.mockResolvedValue(undefined)
    fs.stat.mockRejectedValue(new Error('no such file'))
    fs.deleteFile.mockResolvedValue(undefined)
    fs.downloadFile.mockResolvedValue({ path: '/x' })
    fs.getUri.mockResolvedValue({ uri: 'file:///cache/project-export/Kitchen.zip' })
    fs.addListener.mockImplementation((_name: string, listener: typeof report) => {
      report = listener
      return Promise.resolve({ remove: removed })
    })
    share.mockResolvedValue({})
    awake.keepAwake.mockResolvedValue(undefined)
    awake.allowSleep.mockResolvedValue(undefined)
  })

  describe('on the web', () => {
    const frame = () => document.querySelector<HTMLIFrameElement>('iframe#project-export-frame')
    /** What the frame holds once the server has answered; null stands for another origin. */
    function answered(page: { href: string; text: string } | null): void {
      Object.defineProperty(frame(), 'contentDocument', {
        configurable: true,
        get: () =>
          page === null
            ? null
            : { location: { href: page.href }, body: { textContent: page.text } },
      })
      frame()?.dispatchEvent(new Event('load'))
    }

    beforeEach(() => {
      document.body.innerHTML = ''
    })

    it('leaves the download to the browser, in a frame nobody sees', () => {
      const refused = vi.fn()

      startProjectExportDownload(URL, refused)

      expect(frame()?.src).toBe(URL)
      expect(frame()?.hidden).toBe(true)
      expect(frame()?.getAttribute('aria-hidden')).toBe('true')
      expect(fs.downloadFile).not.toHaveBeenCalled()
      // A download leaves the frame empty, whether the browser says "loaded" or not.
      answered({ href: 'about:blank', text: '' })
      expect(refused).not.toHaveBeenCalled()
      expect(frame()).not.toBeNull()
    })

    it.each([
      [
        'the reason the server gives',
        '{"error":"Another export","code":"export_running"}',
        'export_running',
      ],
      [
        'that the server has no worker free',
        '{"error":"server_busy","retryAfter":5}',
        'server_busy',
      ],
      [
        'that other exports fill the server',
        '{"error":"Other exports are running right now.","code":"export_busy"}',
        'export_busy',
      ],
      ['no reason where the server gives none', '{"error":"Not authenticated"}', null],
      ['no reason for a page that is no answer of the API', 'Bad Gateway', null],
    ])('tells %s when the server sends no ZIP', (_what, text, code) => {
      const refused = vi.fn()
      startProjectExportDownload(URL, refused)

      answered({ href: URL, text })

      expect(refused).toHaveBeenCalledExactlyOnceWith(code)
      expect(frame()).toBeNull()
    })

    it('tells a refusal it cannot read, from an API on another origin', () => {
      const refused = vi.fn()
      startProjectExportDownload(URL, refused)

      answered(null)

      expect(refused).toHaveBeenCalledExactlyOnceWith(null)
    })

    it('keeps one frame, however often an export starts', () => {
      startProjectExportDownload(URL, vi.fn())
      startProjectExportDownload(`${URL}&group=Offers`, vi.fn())

      expect(document.querySelectorAll('iframe')).toHaveLength(1)
      expect(frame()?.src).toBe(`${URL}&group=Offers`)
    })
  })

  it('writes straight into Documents on Android, with the token as a header only', async () => {
    on('android')

    expect(await downloadProjectExport(URL, 'Küche: 1/2')).toEqual({
      place: 'documents',
      name: 'Küche- 1-2.zip',
    })

    expect(fresh).toHaveBeenCalledBefore(fs.downloadFile)
    expect(fs.downloadFile).toHaveBeenCalledOnce()
    expect(fs.downloadFile.mock.calls[0][0]).toMatchObject({
      url: URL,
      path: 'Küche- 1-2.zip',
      directory: 'DOCUMENTS',
      headers: { Authorization: 'Bearer fake-token' },
    })
    expect(fs.writeFile).not.toHaveBeenCalled()
    expect(share).not.toHaveBeenCalled()
  })

  it('does not write over an earlier export', async () => {
    on('android')
    fs.stat.mockImplementation(({ path }: { path: string }) =>
      path === 'Kitchen (3).zip' ? Promise.reject(new Error('free')) : Promise.resolve({})
    )

    expect(await downloadProjectExport(URL, 'Kitchen')).toMatchObject({ name: 'Kitchen (3).zip' })
  })

  it('hands the file on where Documents cannot be written', async () => {
    on('android')
    fs.downloadFile.mockRejectedValueOnce(new Error('EACCES'))

    expect(await downloadProjectExport(URL, 'Kitchen')).toEqual({ place: 'shared' })

    expect(fs.downloadFile.mock.calls[1][0]).toMatchObject({
      path: 'project-export/Kitchen.zip',
      directory: 'CACHE',
    })
    expect(share).toHaveBeenCalledOnce()
    // The app it was shared with may still be reading it.
    expect(fs.deleteFile).toHaveBeenCalledTimes(1)
    expect(fs.deleteFile).toHaveBeenCalledWith({ path: 'Kitchen.zip', directory: 'DOCUMENTS' })
  })

  it('removes the part of a download that broke off and does not start again', async () => {
    on('android')
    fs.downloadFile.mockImplementation(() => {
      report({ url: URL, bytes: 10, contentLength: 100 })
      return Promise.reject(new Error('connection lost'))
    })

    await expect(downloadProjectExport(URL, 'Kitchen')).rejects.toThrow('connection lost')

    expect(fs.downloadFile).toHaveBeenCalledOnce()
    expect(fs.deleteFile).toHaveBeenCalledWith({ path: 'Kitchen.zip', directory: 'DOCUMENTS' })
    expect(removed).toHaveBeenCalledOnce()
    expect(awake.allowSleep).toHaveBeenCalledOnce()
  })

  it('opens the share sheet on iOS and keeps no copy', async () => {
    on('ios')
    share.mockRejectedValue(new Error('Share canceled'))

    expect(await downloadProjectExport(URL, 'Kitchen')).toEqual({ place: 'shared' })

    expect(share).toHaveBeenCalledWith({
      title: 'Kitchen.zip',
      files: ['file:///cache/project-export/Kitchen.zip'],
    })
    expect(fs.deleteFile).toHaveBeenCalledWith({
      path: 'project-export/Kitchen.zip',
      directory: 'CACHE',
    })
    expect(awake.keepAwake).toHaveBeenCalledOnce()
  })

  it('does not cut an emoji in two', async () => {
    on('ios')

    await downloadProjectExport(URL, `a${'📐'.repeat(100)}`)

    expect(fs.downloadFile.mock.calls[0][0].path).toBe(`project-export/a${'📐'.repeat(79)}.zip`)
  })

  it('says that the file is there before the share sheet opens', async () => {
    on('ios')
    const arrived = vi.fn()

    await downloadProjectExport(URL, 'Kitchen', undefined, arrived)

    expect(arrived).toHaveBeenCalledOnce()
    expect(arrived.mock.invocationCallOrder[0]).toBeLessThan(share.mock.invocationCallOrder[0])
  })

  it('reports how far it is, and nothing where the size or the count cannot be trusted', async () => {
    on('ios')
    const seen: (number | null)[] = []
    fs.downloadFile.mockImplementation(() => {
      report({ url: URL, bytes: 50, contentLength: 200 })
      report({ url: URL, bytes: 50, contentLength: 0 })
      report({ url: URL, bytes: -5, contentLength: 200 })
      return Promise.resolve({})
    })

    await downloadProjectExport(URL, 'Kitchen', (percent) => seen.push(percent))

    expect(seen).toEqual([25, null, null])
  })
})
