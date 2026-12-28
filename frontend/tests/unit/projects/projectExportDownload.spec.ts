import { beforeEach, describe, expect, it, vi } from 'vitest'
import { downloadProjectExport } from '@/services/projectExportDownload'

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

  it('leaves the download to the browser on the web', async () => {
    const clicked: string[] = []
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (
      this: HTMLAnchorElement
    ) {
      clicked.push(this.href)
    })

    expect(await downloadProjectExport(URL, 'Kitchen')).toEqual({ place: 'browser' })

    expect(clicked).toEqual([URL])
    expect(document.querySelector('a')).toBeNull()
    expect(fs.downloadFile).not.toHaveBeenCalled()
    click.mockRestore()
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
