/**
 * The suite's own access to the Dropbox the `connect` account connected, over
 * the Dropbox API with fetch. It finds what the installation stored there,
 * reads it and deletes it. It never goes through the installation: the point
 * is to see the result in the target system.
 *
 * The access is a small Dropbox app of its own ("Full Dropbox", so it also
 * sees the folder of an installation whose app has an app folder; permissions
 * files.metadata.read, files.content.read and files.content.write) and a
 * refresh token of that Dropbox, taken with PKCE: no app secret is needed.
 * Each test asks for a fresh access token. Neither token is ever part of an
 * error message.
 */
import type { DropboxTarget } from './env'
import { LiveStop } from './results'

export interface DropboxFile {
  /** Changes with every new revision, so a file stored again counts as new. */
  key: string
  name: string
  /** Lower case path from the root this access sees. */
  path: string
  /** The revision listed; a delete only goes through while it is still this one. */
  rev: string
  size: number
}

const TOKEN_URL = 'https://api.dropboxapi.com/oauth2/token'
const API_URL = 'https://api.dropboxapi.com/2'
const CONTENT_URL = 'https://content.dropboxapi.com/2'
/** Dropbox that accepts the connection but says nothing counts as down. */
const ANSWER_WITHIN_MS = 15_000
/** A test Dropbox nobody else works in never needs more pages than this. */
const MAX_PAGES = 20

interface ListPage {
  entries?: {
    '.tag'?: string
    id?: string
    rev?: string
    name?: string
    path_lower?: string
    size?: number
  }[]
  cursor?: string
  has_more?: boolean
}

/**
 * A fresh access token. Dropbox down blocks the check as `target_down`; a
 * refresh token Dropbox no longer takes skips it as `access_expired`: a person
 * has to take a new one on the runner's box, and the installation did nothing
 * wrong.
 */
export async function accessToken(target: DropboxTarget): Promise<string> {
  let response: Response
  try {
    response = await fetch(TOKEN_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({
        grant_type: 'refresh_token',
        refresh_token: target.refreshToken,
        client_id: target.appKey,
      }).toString(),
      redirect: 'manual',
      signal: AbortSignal.timeout(ANSWER_WITHIN_MS),
    })
  } catch {
    throw new LiveStop('blocked', 'target_down', 'Dropbox does not answer')
  }
  if (response.status === 400 || response.status === 401) {
    throw new LiveStop(
      'skipped',
      'access_expired',
      'Dropbox refuses the refresh token of the suite'
    )
  }
  if (!response.ok) {
    throw new LiveStop('blocked', 'target_down', `the Dropbox token answered ${response.status}`)
  }
  const token = ((await response.json()) as { access_token?: unknown }).access_token
  if (typeof token !== 'string' || token === '') {
    throw new LiveStop('blocked', 'target_down', 'the Dropbox token answer holds no token')
  }
  return token
}

/**
 * One API call. Whatever keeps the suite from seeing into the Dropbox is no
 * failure of the installation: Dropbox down, busy or slow blocks the check as
 * `target_down`; the suite's own access refused (revoked, a permission
 * missing) skips it as `access_expired`.
 */
async function call(token: string, route: string, body: object): Promise<Response> {
  let response: Response
  try {
    response = await fetch(`${API_URL}/${route}`, {
      method: 'POST',
      headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
      redirect: 'manual',
      signal: AbortSignal.timeout(ANSWER_WITHIN_MS),
    })
  } catch {
    throw new LiveStop('blocked', 'target_down', `Dropbox does not answer ${route}`)
  }
  if (response.status === 401 || response.status === 403) {
    throw new LiveStop(
      'skipped',
      'access_expired',
      `Dropbox refuses the suite's own access on ${route}${await summary(response)}`
    )
  }
  if (response.status === 429 || response.status >= 500) {
    throw new LiveStop('blocked', 'target_down', `Dropbox answered ${response.status} on ${route}`)
  }
  return response
}

/** Dropbox's own short error tag, e.g. `path_lookup/not_found/..`; never a token. */
function summaryOf(body: string): string {
  try {
    const parsed = JSON.parse(body) as { error_summary?: unknown }
    return typeof parsed.error_summary === 'string' ? ` (${parsed.error_summary})` : ''
  } catch {
    return ''
  }
}

async function summary(response: Response): Promise<string> {
  return summaryOf(await response.text().catch(() => ''))
}

/** Every file of the Dropbox this access sees, folders left out. */
export async function files(token: string): Promise<DropboxFile[]> {
  const found: DropboxFile[] = []
  let response = await call(token, 'files/list_folder', { path: '', recursive: true })
  for (let pages = 1; ; pages++) {
    if (!response.ok) {
      throw new Error(`Dropbox list_folder answered ${response.status}${await summary(response)}`)
    }
    const page = (await response.json()) as ListPage
    for (const entry of page.entries ?? []) {
      if (entry['.tag'] !== 'file' || !entry.path_lower || !entry.name) continue
      found.push({
        key: `${entry.id ?? entry.path_lower}@${entry.rev ?? ''}`,
        name: entry.name,
        path: entry.path_lower,
        rev: entry.rev ?? '',
        size: entry.size ?? 0,
      })
    }
    if (!page.has_more || !page.cursor) return found
    if (pages >= MAX_PAGES) throw new Error(`the Dropbox lists more than ${MAX_PAGES} pages`)
    response = await call(token, 'files/list_folder/continue', { cursor: page.cursor })
  }
}

/**
 * True when the file lies directly in one of the folders. A folder is named
 * as a connection names it, relative to the root of the installation's own
 * Dropbox app: the root of the Dropbox, or for an app folder `/Apps/<app>`
 * (two levels, whatever Dropbox calls the first in its language).
 */
export function inFolder(file: DropboxFile, folders: string[]): boolean {
  const parent = file.path.slice(0, file.path.lastIndexOf('/'))
  return folders.some((folder) => {
    const wanted = `/${folder.toLowerCase()}`
    if (!parent.endsWith(wanted)) return false
    const root = parent.slice(0, parent.length - wanted.length)
    return root === '' || /^\/[^/]+\/[^/]+$/.test(root)
  })
}

/**
 * The content of one file, in the revision listed. It needs the permission
 * `files.content.read`. Dropbox refuses a check app without it (400, "does not
 * have the required scope") and a refresh token taken before the app had it
 * (401, `missing_scope`); both skip the check as `access_expired` until a
 * person ticks the permission and takes a new token with
 * `runner/dropbox-token.sh`.
 */
export async function download(token: string, file: DropboxFile): Promise<Buffer> {
  // A revision is plain ASCII, as the argument header requires; a name may not be.
  if (!file.rev) throw new Error('the listed file has no revision to download')
  let response: Response
  try {
    response = await fetch(`${CONTENT_URL}/files/download`, {
      method: 'POST',
      headers: {
        Authorization: `Bearer ${token}`,
        'Dropbox-API-Arg': JSON.stringify({ path: `rev:${file.rev}` }),
      },
      redirect: 'manual',
      signal: AbortSignal.timeout(ANSWER_WITHIN_MS),
    })
  } catch {
    throw new LiveStop('blocked', 'target_down', 'Dropbox does not answer files/download')
  }
  if (response.status === 401 || response.status === 403) {
    throw new LiveStop(
      'skipped',
      'access_expired',
      `Dropbox refuses the suite's own access on files/download${await summary(response)}`
    )
  }
  if (response.status === 429 || response.status >= 500) {
    throw new LiveStop('blocked', 'target_down', `Dropbox answered ${response.status} on download`)
  }
  if (!response.ok) {
    // Dropbox answers 400 in plain text, other refusals as JSON.
    const body = await response.text()
    if (response.status === 400 && /required scope/i.test(body)) {
      throw new LiveStop(
        'skipped',
        'access_expired',
        "the suite's own Dropbox app lacks the permission files.content.read"
      )
    }
    throw new Error(`Dropbox download answered ${response.status}${summaryOf(body)}`)
  }
  return Buffer.from(await response.arrayBuffer())
}

/**
 * Delete one file as it was listed; one that is already gone is fine. A file
 * that got a newer revision since is not the listed one: Dropbox refuses, and
 * the cleanup says so.
 */
export async function remove(token: string, file: DropboxFile): Promise<void> {
  if (!/^\/.+[^/]$/.test(file.path)) throw new Error('refusing to delete a folder or the root')
  const response = await call(token, 'files/delete_v2', {
    path: file.path,
    ...(file.rev ? { parent_rev: file.rev } : {}),
  })
  if (response.ok) return
  const why = await summary(response)
  if (response.status === 409 && why.includes('not_found')) return
  throw new Error(`Dropbox delete answered ${response.status}${why}`)
}
