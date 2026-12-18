/**
 * The suite's own access to a test cloud, over WebDAV and CalDAV with fetch.
 * It plants the document a check asks about, finds what the installation
 * stored, and deletes both. It never goes through the installation: the point
 * is to see the result in the target system.
 */

export interface DavAccess {
  /** Collection address without a trailing slash. */
  url: string
  user: string
  password: string
}

export interface DavEntry {
  /** Name of the entry inside its folder, decoded. */
  name: string
  isFolder: boolean
  size: number
  modified: Date | null
}

/** A cloud that accepts the connection but says nothing counts as down. */
const ANSWER_WITHIN_MS = 15_000

function authorization(access: DavAccess): string {
  return `Basic ${Buffer.from(`${access.user}:${access.password}`).toString('base64')}`
}

function segments(path: string): string[] {
  return path.split('/').filter((segment) => segment !== '')
}

function join(access: DavAccess, path: string): string {
  const encoded = segments(path)
    .map((segment) => encodeURIComponent(segment))
    .join('/')
  return encoded === '' ? `${access.url}/` : `${access.url}/${encoded}`
}

async function send(
  access: DavAccess,
  method: string,
  url: string,
  headers: Record<string, string> = {},
  body?: string | Buffer
): Promise<Response> {
  return fetch(url, {
    method,
    headers: { Authorization: authorization(access), ...headers },
    body: typeof body === 'string' || body === undefined ? body : new Uint8Array(body),
    redirect: 'manual',
    signal: AbortSignal.timeout(ANSWER_WITHIN_MS),
  })
}

function tag(block: string, name: string): string | null {
  const match = new RegExp(`<(?:[\\w-]+:)?${name}[^>]*>([\\s\\S]*?)</(?:[\\w-]+:)?${name}>`).exec(
    block
  )
  return match ? match[1].trim() : null
}

function xmlText(raw: string): string {
  return raw
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&quot;/g, '"')
    .replace(/&apos;/g, "'")
    .replace(/&#13;/g, '\r')
    .replace(/&amp;/g, '&')
}

function responsesOf(xml: string): string[] {
  return xml.match(/<(?:[\w-]+:)?response[\s>][\s\S]*?<\/(?:[\w-]+:)?response>/g) ?? []
}

function decoded(segment: string): string {
  try {
    return decodeURIComponent(segment)
  } catch {
    // A server that sends a bare `%`: the name is what it sent.
    return segment
  }
}

/**
 * The path of a href, segment by segment. Each segment is cut off before it
 * is decoded, so an encoded slash stays part of a name.
 */
function pathOf(href: string): string[] {
  return segments(href.replace(/^[a-z]+:\/\/[^/]+/i, '')).map(decoded)
}

function hrefOf(block: string): string[] {
  return pathOf(xmlText(tag(block, 'href') ?? ''))
}

function entryOf(block: string): DavEntry {
  const modified = tag(block, 'getlastmodified')
  return {
    name: hrefOf(block).pop() ?? '',
    isFolder: /<(?:[\w-]+:)?collection\s*\/?>/.test(block),
    size: Number(tag(block, 'getcontentlength') ?? 0),
    modified: modified ? new Date(modified) : null,
  }
}

/**
 * What the server says to the suite's own credentials, whatever the
 * installation says: `ok`, `refused` (the app password no longer works) or
 * `down`.
 */
export async function probe(access: DavAccess): Promise<'ok' | 'refused' | 'down'> {
  try {
    const response = await send(access, 'PROPFIND', join(access, ''), { Depth: '0' })
    if (response.status === 207) return 'ok'
    return response.status === 401 || response.status === 403 ? 'refused' : 'down'
  } catch {
    return 'down'
  }
}

/** The direct children of a folder; an empty list when it does not exist. */
export async function list(access: DavAccess, folder: string): Promise<DavEntry[]> {
  const response = await send(access, 'PROPFIND', join(access, folder), { Depth: '1' })
  if (response.status === 404) return []
  if (response.status !== 207) throw new Error(`PROPFIND ${folder} answered ${response.status}`)
  // A Depth 1 listing also names the folder itself.
  const self = pathOf(new URL(join(access, folder)).pathname).join('/')
  return responsesOf(await response.text())
    .filter((block) => hrefOf(block).join('/') !== self)
    .map(entryOf)
}

/** The content of a file, as the cloud holds it. */
export async function read(access: DavAccess, path: string): Promise<Buffer> {
  const response = await send(access, 'GET', join(access, path))
  if (response.status !== 200) throw new Error(`GET ${path} answered ${response.status}`)
  return Buffer.from(await response.arrayBuffer())
}

export async function ensureFolder(access: DavAccess, folder: string): Promise<void> {
  const response = await send(access, 'MKCOL', join(access, folder))
  // 405: the folder is already there.
  if (response.status !== 201 && response.status !== 405) {
    throw new Error(`MKCOL ${folder} answered ${response.status}`)
  }
}

export async function put(
  access: DavAccess,
  path: string,
  body: Buffer,
  contentType: string
): Promise<void> {
  const response = await send(
    access,
    'PUT',
    join(access, path),
    { 'Content-Type': contentType },
    body
  )
  if (response.status !== 201 && response.status !== 204) {
    throw new Error(`PUT ${path} answered ${response.status}`)
  }
}

/** Delete a file, or a folder with what it holds. Never the collection itself. */
export async function remove(access: DavAccess, path: string): Promise<void> {
  if (segments(path).length === 0) throw new Error('refusing to delete the collection itself')
  const response = await send(access, 'DELETE', join(access, path))
  if (response.status !== 204 && response.status !== 404) {
    throw new Error(`DELETE ${path} answered ${response.status}`)
  }
}

export interface CalendarObject {
  /** Name of the event resource inside the calendar collection. */
  name: string
  ics: string
}

/** The events of a calendar collection that overlap the given span. */
export async function calendarObjects(
  calendar: DavAccess,
  from: Date,
  to: Date
): Promise<CalendarObject[]> {
  const stamp = (date: Date): string =>
    date
      .toISOString()
      .replace(/[-:]/g, '')
      .replace(/\.\d+Z$/, 'Z')
  const query =
    '<?xml version="1.0" encoding="utf-8"?>' +
    '<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">' +
    '<d:prop><d:getetag/><c:calendar-data/></d:prop>' +
    '<c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT">' +
    `<c:time-range start="${stamp(from)}" end="${stamp(to)}"/>` +
    '</c:comp-filter></c:comp-filter></c:filter></c:calendar-query>'
  const response = await send(
    calendar,
    'REPORT',
    join(calendar, ''),
    { Depth: '1', 'Content-Type': 'application/xml; charset=utf-8' },
    query
  )
  if (response.status !== 207) throw new Error(`calendar REPORT answered ${response.status}`)
  const objects: CalendarObject[] = []
  for (const block of responsesOf(await response.text())) {
    const data = tag(block, 'calendar-data')
    const name = hrefOf(block).pop() ?? ''
    if (!data || name === '') continue
    objects.push({ name, ics: xmlText(data) })
  }
  return objects
}
