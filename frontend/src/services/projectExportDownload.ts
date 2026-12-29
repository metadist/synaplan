/**
 * Fetches the ZIP of a project without ever holding it in memory: a project
 * can be gigabytes.
 *
 * On the web the browser downloads the address itself, in a frame nobody
 * sees: a ZIP is saved and the frame stays empty, and a refusal of the
 * server (another export runs, the project is too large, the server is
 * busy) loads into the frame instead of replacing the app, so it can be
 * told. The app cannot do that (its requests carry a token, and a `blob:`
 * would have to fit into the WebView), so the system writes the answer
 * straight to a file:
 *
 *  - Android: into Documents, where the Files app shows it. Where Documents
 *    cannot be written (Android 10), into the app's cache and on to the
 *    share sheet.
 *  - iOS: into the app's cache, then the share sheet with "Save to Files".
 *
 * The token travels as a header, never in the address.
 */
import type { Directory as Folder } from '@capacitor/filesystem'
import { isServerBusyBody } from '@/services/api/busyRetry'
import { getNativeAccessToken } from '@/services/api/nativeAuth'
import { getNativePlatform } from '@/services/api/nativeRuntime'
import { ensureFreshSessionToken } from '@/services/api/mediaAuth'

/** Where the export went in the app: it lies in Documents, or the person was handed it. */
export type ExportOutcome = { place: 'documents'; name: string } | { place: 'shared' }

const CACHE_FOLDER = 'project-export'
const FRAME_ID = 'project-export-frame'

/** `percent` is null while the size is not known. */
type OnProgress = (percent: number | null) => void

/** The web server had no worker free and answered before the application started. */
export const SERVER_BUSY = 'server_busy'

/**
 * What the server said instead of sending the ZIP: its `code`, `SERVER_BUSY`,
 * or null when it gave none or the answer cannot be read (it came from
 * another origin).
 */
type OnRefused = (code: string | null) => void

/**
 * On the web: the browser downloads the address and names the file as the
 * server says. `onRefused` is called, maybe much later, when the server
 * answers with something else than the ZIP.
 */
export function startProjectExportDownload(url: string, onRefused: OnRefused): void {
  // One frame at a time. A download the browser has taken over goes on without its frame.
  document.getElementById(FRAME_ID)?.remove()
  const frame = document.createElement('iframe')
  frame.id = FRAME_ID
  frame.hidden = true
  frame.tabIndex = -1
  frame.setAttribute('aria-hidden', 'true')
  frame.addEventListener('load', () => {
    const refused = refusalIn(frame)
    if (refused === undefined) return
    frame.remove()
    onRefused(refused)
  })
  frame.src = url
  document.body.appendChild(frame)
}

/** Undefined while the frame is empty: nothing has loaded yet, or a download started. */
function refusalIn(frame: HTMLIFrameElement): string | null | undefined {
  let page: Document | null = null
  try {
    page = frame.contentDocument
  } catch {
    // An answer from another origin: it loaded, so it was no download.
  }
  if (!page) return null
  if (page.location.href === 'about:blank') return undefined
  const text = page.body?.textContent ?? ''
  try {
    const answer: unknown = JSON.parse(text)
    const code = (answer as { code?: unknown } | null)?.code
    if (typeof code === 'string') return code
  } catch {
    return null
  }
  return isServerBusyBody(text) ? SERVER_BUSY : null
}

/**
 * In the app.
 *
 * @param onArrived the app has the file; the share sheet may still be open for long
 */
export async function downloadProjectExport(
  url: string,
  name: string,
  onProgress: OnProgress = () => {},
  onArrived: () => void = () => {}
): Promise<ExportOutcome> {
  const release = await keepScreenOn()
  try {
    return await downloadInApp(url, `${safeName(name)}.zip`, onProgress, onArrived)
  } finally {
    release()
  }
}

async function downloadInApp(
  url: string,
  filename: string,
  onProgress: OnProgress,
  onArrived: () => void
): Promise<ExportOutcome> {
  const { Filesystem, Directory } = await import('@capacitor/filesystem')
  // What an earlier export left behind; Android reads a shared file after the sheet has closed.
  await Filesystem.rmdir({
    path: CACHE_FOLDER,
    directory: Directory.Cache,
    recursive: true,
  }).catch(() => {})

  let received = false
  const listener = await Filesystem.addListener('progress', ({ bytes, contentLength }) => {
    received = true
    const known = contentLength > 0 && bytes >= 0 && bytes <= contentLength
    onProgress(known ? Math.floor((bytes / contentLength) * 100) : null)
  })
  const fetchTo = async (path: string, directory: Folder): Promise<void> => {
    await ensureFreshSessionToken()
    try {
      await Filesystem.downloadFile({
        url,
        path,
        directory,
        recursive: true,
        progress: true,
        headers: { Authorization: `Bearer ${getNativeAccessToken() ?? ''}` },
      })
    } catch (error) {
      // Android leaves the part it had written.
      await Filesystem.deleteFile({ path, directory }).catch(() => {})
      throw error
    }
  }

  try {
    if (getNativePlatform() === 'android') {
      const name = await freeName(filename, (path) =>
        Filesystem.stat({ path, directory: Directory.Documents })
      )
      try {
        await fetchTo(name, Directory.Documents)
        return { place: 'documents', name }
      } catch (error) {
        // Once bytes came in, the folder was not the problem.
        if (received) throw error
      }
    }
    const path = `${CACHE_FOLDER}/${filename}`
    await fetchTo(path, Directory.Cache)
    onArrived()
    const { uri } = await Filesystem.getUri({ path, directory: Directory.Cache })
    const { Share } = await import('@capacitor/share')
    // Closing the sheet without choosing is not a failure.
    await Share.share({ title: filename, files: [uri] }).catch(() => {})
    if (getNativePlatform() === 'ios') {
      await Filesystem.deleteFile({ path, directory: Directory.Cache }).catch(() => {})
    }
    return { place: 'shared' }
  } finally {
    await listener.remove()
  }
}

/** `stat` resolving means the name is taken. */
async function freeName(
  filename: string,
  stat: (path: string) => Promise<unknown>
): Promise<string> {
  const stem = filename.slice(0, -'.zip'.length)
  for (let n = 1; ; n += 1) {
    const name = n === 1 ? filename : `${stem} (${n}).zip`
    const taken = await stat(name).then(
      () => true,
      () => false
    )
    if (!taken) return name
  }
}

function safeName(name: string): string {
  const signs = name.normalize('NFC').replace(/[\p{Cc}\p{Cf}/\\:*?"<>|]/gu, '-')
  // By signs, not by halves of them: an emoji that is cut in two is no name.
  const cleaned = Array.from(signs)
    .slice(0, 80)
    .join('')
    .replace(/^[\s.]+|[\s.]+$/g, '')
  return cleaned === '' ? 'project' : cleaned
}

/** The download stops with the app, so the phone must not lock itself meanwhile. */
async function keepScreenOn(): Promise<() => void> {
  try {
    const { KeepAwake } = await import('@capacitor-community/keep-awake')
    await KeepAwake.keepAwake()
    return () => void KeepAwake.allowSleep().catch(() => {})
  } catch {
    return () => {}
  }
}
